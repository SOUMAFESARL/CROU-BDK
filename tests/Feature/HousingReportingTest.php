<?php

namespace Tests\Feature;

use App\Services\HousingReportingService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class HousingReportingTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(new \App\Models\User(['role_id' => 1]), 'admin');
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');
        $this->travelTo(now()->setDate(2026, 9, 25)->startOfDay());
        Schema::create('cite', function (Blueprint $t) {
            $t->string('id_cite'); $t->string('name'); $t->string('statut')->default('actif');
            $t->string('type_cite_id')->default('mixte'); $t->softDeletes();
        });
        Schema::create('batiment', function (Blueprint $t) {
            $t->string('id_batiment'); $t->string('cite_id'); $t->string('name');
            $t->string('statut')->default('actif'); $t->string('type_occupation_id')->default('mixte'); $t->softDeletes();
        });
        Schema::create('chambre', function (Blueprint $t) {
            $t->string('id_chambre'); $t->string('cite_id'); $t->string('numero_chambre')->nullable(); $t->string('type_chambre_id')->nullable();
            $t->integer('capacite_max'); $t->string('etat'); $t->string('statut')->default('actif');
            $t->string('batiment_id')->default('b1'); $t->string('type_occupation_id')->default('mixte');
            $t->boolean('pmr')->default(false); $t->softDeletes();
        });
        Schema::create('assignation_chambres', function (Blueprint $t) {
            $t->string('id_assignation'); $t->string('chambre_id'); $t->string('etudiant_id'); $t->string('statut');
            $t->dateTime('date_assignation'); $t->dateTime('date_fin')->nullable();
        });
        Schema::create('type_cite', function (Blueprint $t) {
            $t->string('id_type_cite'); $t->string('name');
        });
        Schema::create('type_chambre', function (Blueprint $t) {
            $t->string('id_type_chambre'); $t->string('name');
        });
        Schema::create('etudiants', function (Blueprint $t) {
            $t->string('id_etudiant'); $t->unsignedBigInteger('genre_id')->nullable(); $t->softDeletes();
        });
        Schema::create('genre', function (Blueprint $t) {
            $t->id(); $t->string('name');
        });
        DB::table('type_cite')->insert(['id_type_cite' => 'mixte', 'name' => 'Mixte']);
        DB::table('type_chambre')->insert(['id_type_chambre' => 't', 'name' => 'Double']);
        DB::table('cite')->insert([['id_cite' => 'A', 'name' => 'Cité A'], ['id_cite' => 'B', 'name' => 'Cité B']]);
        DB::table('batiment')->insert(['id_batiment' => 'b1', 'cite_id' => 'A', 'name' => 'Bâtiment A']);
        DB::table('chambre')->insert([
            ['id_chambre' => 'r1', 'cite_id' => 'A', 'numero_chambre' => '101', 'type_chambre_id' => 't', 'capacite_max' => 4, 'etat' => 'disponible'],
            ['id_chambre' => 'r2', 'cite_id' => 'A', 'numero_chambre' => '102', 'type_chambre_id' => 't', 'capacite_max' => 2, 'etat' => 'maintenance'],
            ['id_chambre' => 'r3', 'cite_id' => 'B', 'numero_chambre' => '201', 'type_chambre_id' => 't', 'capacite_max' => 20, 'etat' => 'disponible'],
            // Chambre non configurée (sans numéro ni type) : absente de la page Parc immobilier, donc du reporting.
            ['id_chambre' => 'r4', 'cite_id' => 'A', 'numero_chambre' => null, 'type_chambre_id' => null, 'capacite_max' => 8, 'etat' => 'disponible'],
        ]);
    }

    private function report(string $module): array
    {
        return (new HousingReportingService)->reports($module, now()->startOfMonth(), now()->endOfDay(), 'A')[$module]['sections'];
    }

    public function test_only_the_selected_module_is_loaded(): void
    {
        $reports = (new HousingReportingService)->reports('parc-immobilier', now()->startOfMonth(), now()->endOfDay(), 'A');

        $this->assertSame(['parc-immobilier'], array_keys($reports));
        $this->assertFalse($reports['parc-immobilier']['sections'][0]['unavailable']);
    }

    public function test_tables_declare_their_chart_kind_for_the_react_page(): void
    {
        $tables = $this->report('parc-immobilier')[0]['tables'];

        $this->assertSame(['distribution', 'comparison', 'distribution', 'comparison'], array_column($tables, 'kind'));
        $this->assertFileExists(resource_path('js/pages/Admin/Hebergement/Reporting/Index.tsx'));
    }

    private function assignment(string $id, string $status = 'confirmee', string $date = '2026-09-01', string $room = 'r1'): void
    {
        DB::table('assignation_chambres')->insert(['id_assignation' => $id, 'chambre_id' => $room, 'etudiant_id' => $id, 'statut' => $status, 'date_assignation' => $date]);
    }

    public function test_capacity_excludes_reserved_and_unusable_places_without_counting_other_cities(): void
    {
        $this->assignment('resident');
        $this->assignment('reservation', 'en_attente');
        $this->assignment('future', 'confirmee', '2026-10-01');
        $this->assignment('cancelled', 'annulee');
        $this->assignment('other', 'confirmee', '2026-09-01', 'r3');
        $metrics = $this->report('parc-immobilier')[0]['metrics'];
        $this->assertSame(6, $metrics['Capacité totale']);
        $this->assertSame(1, $metrics['Places occupées']);
        $this->assertSame(2, $metrics['Places réservées']);
        $this->assertSame(1, $metrics['Places libres utilisables']);
    }

    public function test_available_places_follow_the_gender_of_existing_occupants(): void
    {
        DB::table('genre')->insert(['id' => 1, 'name' => 'Femmes']);
        DB::table('etudiants')->insert(['id_etudiant' => 'resident', 'genre_id' => 1]);
        DB::table('chambre')->where('id_chambre', 'r1')->update(['pmr' => true]);
        $this->assignment('resident');

        $availability = collect($this->report('parc-immobilier'))->firstWhere('tab', 'availability');

        $this->assertSame([['Cité A', 'Double · PMR', 'Femmes', 3]], $availability['tables'][0]['rows']);
    }

    public function test_park_shows_open_work_orders_and_upcoming_preventive_controls(): void
    {
        Schema::create('ordres_travail', function (Blueprint $table) {
            $table->string('id_ordres_travail'); $table->string('numero_ot'); $table->string('cite_id');
            $table->string('batiment_id')->nullable(); $table->string('chambre_id')->nullable();
            $table->string('type_intervention'); $table->string('statut'); $table->string('titre');
            $table->string('cause')->nullable(); $table->date('date_echeance')->nullable();
            $table->dateTime('date_debut_intervention')->nullable(); $table->dateTime('date_resolution')->nullable();
            $table->string('categorie')->nullable(); $table->string('equipement_id')->nullable();
            $table->decimal('cout_reel')->nullable(); $table->timestamps(); $table->softDeletes();
        });

        $order = [
            'cite_id' => 'A', 'batiment_id' => 'b1', 'chambre_id' => 'r2', 'statut' => 'en_cours',
            'titre' => 'Réparation', 'type_intervention' => 'corrective', 'created_at' => '2026-09-20',
            'cause' => 'Fuite', 'date_echeance' => null, 'deleted_at' => null,
            'date_resolution' => null, 'categorie' => 'plomberie',
        ];
        DB::table('ordres_travail')->insert([
            ['id_ordres_travail' => 'a', 'numero_ot' => 'OT-1'] + $order,
            ['id_ordres_travail' => 'b', 'numero_ot' => 'OT-2', 'type_intervention' => 'preventive', 'date_echeance' => '2026-10-01'] + $order,
            ['id_ordres_travail' => 'c', 'numero_ot' => 'OT-3', 'type_intervention' => 'preventive', 'date_echeance' => '2026-10-02', 'deleted_at' => now()] + $order,
            ['id_ordres_travail' => 'd', 'numero_ot' => 'OT-4', 'statut' => 'termine', 'date_resolution' => '2026-09-22'] + $order,
        ]);

        $sections = collect($this->report('parc-immobilier'))->keyBy('tab');

        $this->assertSame([['Cité A', 'Bâtiment A', '102', 'OT-1', 'Fuite', 5]], $sections['maintenance']['tables'][0]['rows']);
        $this->assertSame(['OT-2'], array_column($sections['preventive']['tables'][0]['rows'], 4));

        $maintenance = $this->report('maintenance')[0]['metrics'];
        $this->assertSame(3, $maintenance['Interventions']);
        $this->assertSame(33.3, $maintenance['Taux d’OT résolus (%)']);
        $this->assertSame(2.0, $maintenance['Délai moyen de résolution (j)']);
    }

    public function test_park_counts_only_configured_rooms_like_the_park_page(): void
    {
        $this->assignment('ghost', 'confirmee', '2026-09-01', 'r4');
        $metrics = $this->report('parc-immobilier')[0]['metrics'];

        $this->assertSame(1, $metrics['Cités']);
        $this->assertSame(2, $metrics['Chambres']);
        $this->assertSame(6, $metrics['Capacité totale']);
        $this->assertSame(0, $metrics['Places occupées']);
    }

    public function test_finance_uses_validated_payments_and_non_cancelled_rents_in_the_selected_period(): void
    {
        Schema::create('loyers', function (Blueprint $t) {
            $t->string('id_loyer'); $t->string('cite_id'); $t->string('statut'); $t->date('date_limit_paiement');
            $t->decimal('montant_total'); $t->decimal('solde_restant'); $t->decimal('total_penalites')->default(0); $t->softDeletes();
        });
        Schema::create('paiements', function (Blueprint $t) {
            $t->string('cite_id'); $t->string('statut_paiement'); $t->string('type_paiement'); $t->date('date_paiement');
            $t->decimal('montant'); $t->softDeletes();
        });
        foreach ([['A', 'en_attente', 1000], ['A', 'annule', 5000], ['B', 'en_attente', 9000]] as [$cite, $status, $amount]) {
            DB::table('loyers')->insert(['id_loyer' => $status.$cite, 'cite_id' => $cite, 'statut' => $status, 'date_limit_paiement' => '2026-09-20', 'montant_total' => $amount, 'solde_restant' => $amount / 2]);
        }
        foreach ([['A', 'valide', 'loyer', 100], ['A', 'valide', 'caution', 50], ['A', 'en_attente', 'loyer', 300], ['A', 'rembourse', 'loyer', 20], ['B', 'valide', 'loyer', 999]] as [$cite, $status, $type, $amount]) {
            DB::table('paiements')->insert(['cite_id' => $cite, 'statut_paiement' => $status, 'type_paiement' => $type, 'date_paiement' => '2026-09-25', 'montant' => $amount]);
        }
        DB::table('paiements')->insert(['cite_id' => 'A', 'statut_paiement' => 'valide', 'type_paiement' => 'loyer', 'date_paiement' => '2026-08-31', 'montant' => 888]);
        $metrics = $this->report('finances')[0]['metrics'];
        $this->assertSame(1000.0, $metrics['Loyers facturés (F CFA)']);
        $this->assertSame(500.0, $metrics['Reste à recouvrer (F CFA)']);
        $this->assertSame(150.0, $metrics['Encaissements validés (F CFA)']);
        $this->assertSame(100.0, $metrics['Dont loyers (F CFA)']);
        $this->assertSame(20.0, $metrics['Paiements remboursés (F CFA)']);
    }

    public function test_stock_reporting_neither_writes_nor_double_counts_initial_stock(): void
    {
        Schema::create('equipement', function (Blueprint $t) {
            $t->string('equipement_id'); $t->integer('stock_initial'); $t->integer('stock_actuel')->nullable(); $t->integer('threshold'); $t->softDeletes();
        });
        Schema::create('equipement_mouvement', function (Blueprint $t) {
            $t->string('equipement_id'); $t->string('type'); $t->integer('quantity'); $t->timestamps();
        });
        DB::table('equipement')->insert(['equipement_id' => 'e1', 'stock_initial' => 10, 'threshold' => 8]);
        DB::table('equipement_mouvement')->insert([
            ['equipement_id' => 'e1', 'type' => 'entry', 'quantity' => 10, 'created_at' => '2026-08-01'],
            ['equipement_id' => 'e1', 'type' => 'exit', 'quantity' => 3, 'created_at' => '2026-09-02'],
        ]);
        DB::enableQueryLog();
        $metrics = $this->report('equipements')[0]['metrics'];
        $queries = DB::getQueryLog();
        $this->assertEquals(7, $metrics['Unités en stock']);
        $this->assertSame(1, $metrics['Références au seuil d’alerte']);
        $this->assertSame(3.0, $metrics['Unités sorties']);
        $this->assertNull(DB::table('equipement')->value('stock_actuel'));
        foreach ($queries as $query) $this->assertDoesNotMatchRegularExpression('/^\s*(insert|update|delete)\b/i', $query['query']);
    }

    public function test_admissions_only_count_assignments_linked_to_the_selected_cohort(): void
    {
        Schema::create('demande', function (Blueprint $t) {
            $t->string('assignation_id')->nullable(); $t->dateTime('date_demande')->nullable(); $t->timestamps();
            $t->string('id_demande')->nullable(); $t->string('etat_dossier'); $t->string('campagne_id');
            $t->string('niveau_etude_actuel_code'); $t->string('filiere_code')->nullable();
            $t->string('type_hebergement_souhaite')->nullable(); $t->boolean('boursier');
        });
        Schema::create('campagne', function (Blueprint $table) {
            $table->string('id_campagne'); $table->string('libelle');
            $table->boolean('admission'); $table->boolean('readmission'); $table->softDeletes();
        });
        DB::table('campagne')->insert(['id_campagne' => 'camp', 'libelle' => 'Campagne test', 'admission' => true, 'readmission' => false]);
        $this->assignment('matching'); $this->assignment('unrelated');
        $this->assignment('pending', 'en_attente');
        $this->assignment('other', 'confirmee', '2026-09-01', 'r3');
        foreach (['matching', 'pending', 'other', null] as $assignment) {
            DB::table('demande')->insert(['assignation_id' => $assignment, 'date_demande' => '2026-09-01', 'etat_dossier' => $assignment === 'matching' ? 'attribue_definitif' : 'soumis', 'campagne_id' => 'camp', 'niveau_etude_actuel_code' => 'L1', 'boursier' => false]);
        }
        $report = $this->report('campagnes');
        $this->assertSame(2, $report[0]['metrics']['Dossiers déposés']);
        $this->assertSame(1, $report[1]['metrics']['Dossiers avec attribution confirmée']);
        $this->assertSame(100.0, $report[1]['metrics']['Taux d’attribution (%)']);
    }

    public function test_missing_module_tables_are_reported_as_unavailable_not_zero(): void
    {
        $sections = $this->report('departs');
        $this->assertTrue($sections[0]['unavailable']);
        $this->assertSame([], $sections[0]['metrics']);
    }
}
