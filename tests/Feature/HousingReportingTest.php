<?php

namespace Tests\Feature;

use App\Services\HousingReportingService;
use App\Services\ParkReportingService;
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

        $this->assertSame(['breakdown', 'comparison', 'comparison', 'breakdown'], array_column($tables, 'kind'));
        $this->assertFileExists(resource_path('js/pages/Admin/Hebergement/Reporting/Index.tsx'));
    }

    public function test_rooms_are_broken_down_by_admitted_gender(): void
    {
        DB::table('type_cite')->insert([['id_type_cite' => 'h', 'name' => 'Garçons'], ['id_type_cite' => 'x', 'name' => 'Inconnu']]);
        DB::table('chambre')->where('id_chambre', 'r1')->update(['type_occupation_id' => 'h']);
        $table = collect($this->report('parc-immobilier')[0]['tables'])->firstWhere('title', 'Chambres par genre');

        $this->assertSame([['Hommes', 1], ['Femmes', 0], ['Mixte', 1]], $table['rows']);

        // « À vérifier » n'apparaît que s'il y a une chambre au paramétrage incomplet ou incohérent.
        DB::table('chambre')->where('id_chambre', 'r2')->update(['type_occupation_id' => 'x']);
        $table = collect($this->report('parc-immobilier')[0]['tables'])->firstWhere('title', 'Chambres par genre');
        $this->assertSame([['Hommes', 1], ['Femmes', 0], ['Mixte', 0], ['À vérifier', 1]], $table['rows']);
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

        $this->assertSame(3, $this->report('parc-immobilier')[0]['metrics']['Places libres utilisables']);
        $this->assertSame(['Double · PMR', 1, 3], array_values(array_intersect_key($this->ligne('r1'), array_flip(['type', 'occupants', 'libres']))));
    }

    /** Ligne d'une chambre dans la liste de l'onglet « Chambres » (sans filtre). */
    private function ligne(string $chambre): array
    {
        return collect($this->chambres())->firstWhere('id', $chambre);
    }

    private function chambres(array $filtres = []): array
    {
        $service = app(ParkReportingService::class);
        $user = auth('admin')->user();

        return $service->lignesChambres($service->requeteChambres($user, $service->filtresChambres($filtres))->get(), $user);
    }

    public function test_rooms_tab_replaces_availability_and_out_of_order_tabs(): void
    {
        $tabs = array_column($this->report('parc-immobilier'), 'tab');

        $this->assertContains('chambres', $tabs);
        $this->assertEmpty(array_intersect(['availability', 'maintenance', 'hors_service'], $tabs));
    }

    public function test_rooms_list_shows_every_configured_room_with_its_state(): void
    {
        $this->assignment('resident');
        $this->assignment('reservation', 'en_attente');

        $lignes = $this->chambres();

        // Les deux cités, rangées par cité puis numéro ; la chambre non configurée est absente.
        $this->assertSame(['r1', 'r2', 'r3'], array_column($lignes, 'id'));
        $this->assertSame(['Cité A', 'Bâtiment A', '101', 'Mixte', 4, 1, 2, 'Disponible'], [
            $lignes[0]['cite'], $lignes[0]['batiment'], $lignes[0]['numero'], $lignes[0]['genre'],
            $lignes[0]['capacite'], $lignes[0]['occupants'], $lignes[0]['libres'], $lignes[0]['etat_label'],
        ]);
        // Chambre en maintenance : pas de places libres annoncées.
        $this->assertNull($lignes[1]['libres']);
        $this->assertSame('En maintenance', $lignes[1]['etat_label']);
    }

    public function test_rooms_list_filters_ignore_unknown_values(): void
    {
        $this->assertSame(['r2'], array_column($this->chambres(['etat' => 'maintenance']), 'id'));
        $this->assertSame(['r3'], array_column($this->chambres(['residence' => 'B']), 'id'));
        $this->assertSame(['r2'], array_column($this->chambres(['recherche' => '102']), 'id'));
        $this->assertSame([], array_column($this->chambres(['type' => 'inconnu']), 'id'));
        // État inconnu ou recherche « % » : pas d'effet de filtre ni de joker SQL.
        $this->assertCount(3, $this->chambres(['etat' => 'n_importe_quoi']));
        $this->assertSame([], $this->chambres(['recherche' => '%']));
    }

    public function test_rooms_list_filters_by_pmr_and_admitted_gender(): void
    {
        DB::table('type_cite')->insert([
            ['id_type_cite' => 'h', 'name' => 'Uniquement Homme'],
            ['id_type_cite' => 'f', 'name' => 'Uniquement Femme'],
        ]);
        DB::table('batiment')->insert(['id_batiment' => 'b2', 'cite_id' => 'B', 'name' => 'Bâtiment B']);
        DB::table('chambre')->where('id_chambre', 'r1')->update(['pmr' => true]);
        // r1 : pour hommes (chambre) ; r2 : conflit (chambre pour femmes dans un bâtiment pour hommes)…
        DB::table('chambre')->where('id_chambre', 'r1')->update(['type_occupation_id' => 'h']);
        DB::table('chambre')->where('id_chambre', 'r2')->update(['type_occupation_id' => 'f', 'batiment_id' => 'b2']);
        DB::table('batiment')->where('id_batiment', 'b2')->update(['type_occupation_id' => 'h']);
        // … r3 : pour femmes par sa cité ; r5 : type d'occupation inconnu du référentiel.
        DB::table('cite')->where('id_cite', 'B')->update(['type_cite_id' => 'f']);
        DB::table('chambre')->insert(['id_chambre' => 'r5', 'cite_id' => 'A', 'numero_chambre' => '103', 'type_chambre_id' => 't', 'capacite_max' => 1, 'etat' => 'disponible', 'type_occupation_id' => 'inconnu']);

        $this->assertSame(['r1'], array_column($this->chambres(['pmr' => 'oui']), 'id'));
        $this->assertSame(['r5', 'r2', 'r3'], array_column($this->chambres(['pmr' => 'non']), 'id'));
        $this->assertSame(['r1'], array_column($this->chambres(['genre' => 'hommes']), 'id'));
        $this->assertSame(['r3'], array_column($this->chambres(['genre' => 'femmes']), 'id'));
        $this->assertSame([], array_column($this->chambres(['genre' => 'mixte']), 'id'));
        $this->assertSame(['r5', 'r2'], array_column($this->chambres(['genre' => 'a_verifier']), 'id'));
        // Le filtre suit la colonne « Genre admis » ; une valeur inconnue est ignorée.
        $this->assertSame(['À vérifier', 'À vérifier'], array_column($this->chambres(['genre' => 'a_verifier']), 'genre'));
        $this->assertCount(4, $this->chambres(['genre' => 'autre', 'pmr' => 'peut-etre']));

        DB::table('chambre')->where('id_chambre', 'r5')->update(['type_occupation_id' => 'mixte']);
        $this->assertSame(['r5'], array_column($this->chambres(['genre' => 'mixte']), 'id'));
    }

    public function test_room_filters_cascade_from_city_to_building_and_present_values(): void
    {
        $service = app(ParkReportingService::class);
        $user = auth('admin')->user();
        $ids = fn (array $options, string $liste) => array_column($options[$liste]->all(), 'id');

        // Deux cités et aucune choisie : pas de choix de bâtiment (un bâtiment passé dans l'URL est abandonné).
        ['filtres' => $filtres, 'options' => $options] = $service->filtresEtOptions($user, ['batiment' => 'b1']);
        $this->assertSame(['A', 'B'], $ids($options, 'cites'));
        $this->assertSame([], $ids($options, 'batiments'));
        $this->assertSame('', $filtres['batiment']);
        // Seules les valeurs présentes sont proposées : toutes les chambres sont mixtes et non PMR.
        $this->assertSame(['disponible', 'maintenance'], $ids($options, 'etats'));
        $this->assertSame(['mixte'], $ids($options, 'genres'));
        $this->assertSame(['non'], $ids($options, 'pmr'));

        // Cité A choisie : ses bâtiments ; un état absent de la cité B est abandonné quand on passe à B.
        ['options' => $options] = $service->filtresEtOptions($user, ['residence' => 'A']);
        $this->assertSame(['b1'], $ids($options, 'batiments'));
        ['filtres' => $filtres, 'options' => $options] = $service->filtresEtOptions($user, ['residence' => 'B', 'etat' => 'maintenance', 'genre' => 'mixte']);
        $this->assertSame(['disponible'], $ids($options, 'etats'));
        $this->assertSame(['', 'mixte'], [$filtres['etat'], $filtres['genre']]);
        // Cité inconnue ou inaccessible : ignorée.
        $this->assertSame('', $service->filtresEtOptions($user, ['residence' => 'Z'])['filtres']['residence']);
    }

    public function test_rooms_tab_reloads_only_the_list_and_links_exports_with_the_same_filters(): void
    {
        $request = \Illuminate\Http\Request::create('/admin/gestion-hebergement/reporting/parc-immobilier', 'GET', ['etat' => 'disponible', 'onglet' => 'chambres']);
        $request->headers->set('X-Inertia', 'true');
        // Rechargement partiel (`router.get(..., { only: ['chambres'] })`) : le rapport n'est pas recalculé.
        $request->headers->set('X-Inertia-Partial-Component', 'Admin/Hebergement/Reporting/Index');
        $request->headers->set('X-Inertia-Partial-Data', 'chambres');
        $request->setUserResolver(fn ($guard = null) => auth('admin')->user());
        $this->app->instance('request', $request);

        $props = app()->call([app(\App\Http\Controllers\admin\immobilier\ReportingHebergementController::class), 'index'], ['request' => $request, 'module' => 'parc-immobilier'])->getData(true)['props'];

        $this->assertArrayNotHasKey('reports', $props);
        $this->assertSame(['r1', 'r3'], array_column($props['chambres']['liste']['data'], 'id'));
        $this->assertStringContainsString('onglet=chambres', $props['chambres']['liste']['first_page_url']);
        $this->assertStringContainsString('/reporting/parc-immobilier/chambres/pdf?etat=disponible', $props['chambres']['exports']['pdf']);

        $pdf = $this->get($props['chambres']['exports']['pdf'])->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF-', $pdf->getContent());
        $excel = $this->get($props['chambres']['exports']['excel'])->assertOk();
        $this->assertStringEndsWith('.xlsx', (string) $excel->headers->get('Content-Disposition'));
        $lignes = \App\Support\SimpleXlsx::read(new \Illuminate\Http\UploadedFile($excel->baseResponse->getFile()->getPathname(), 'chambres.xlsx', null, null, true));
        $this->assertSame(['101', '201'], array_column($lignes, 'Chambre'));
    }

    public function test_rooms_export_has_one_row_per_filtered_room(): void
    {
        $service = app(ParkReportingService::class);
        $export = $service->exportChambres(auth('admin')->user(), $service->filtresChambres(['residence' => 'A']));

        $this->assertSame(['Cité', 'Bâtiment', 'Chambre', 'Type', 'Genre admis', 'Nombre de lits', 'Occupants', 'Places libres', 'État'], $export['entetes']);
        $this->assertSame([
            ['Cité A', 'Bâtiment A', '101', 'Double', 'Mixte', 4, 0, 4, 'Disponible'],
            ['Cité A', 'Bâtiment A', '102', 'Double', 'Mixte', 2, 0, '—', 'En maintenance'],
        ], $export['lignes']);
    }

    public function test_park_rooms_show_open_work_orders_without_equipment_or_preventive_tabs(): void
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

        $tabs = array_column($this->report('parc-immobilier'), 'tab');

        // OT correctif ouvert d'une chambre en maintenance : dans sa ligne de la liste des chambres.
        $this->assertSame('OT-1 · Fuite · depuis 5 j', $this->ligne('r2')['intervention']);
        $this->assertNull($this->ligne('r1')['intervention']);
        // L'intervention s'affiche à l'écran, pas dans les exports.
        $service = app(ParkReportingService::class);
        $export = $service->exportChambres(auth('admin')->user(), $service->filtresChambres([]));
        $this->assertNotContains('Intervention en cours', $export['entetes']);
        $this->assertCount(9, $export['lignes'][0]);
        // Onglets « État des équipements » et « Contrôles préventifs » retirés du parc à la demande du CROU.
        $this->assertSame(['overview', 'chambres'], $tabs);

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

    public function test_park_counts_rooms_for_every_state(): void
    {
        $metrics = $this->report('parc-immobilier')[0]['metrics'];

        $expected = ['Chambres disponibles' => 1, 'Chambres occupées' => 0, 'Chambres réservées' => 0,
            'Chambres en maintenance' => 1, 'Chambres hors service' => 0, 'Chambres fermées' => 0];
        foreach ($expected as $label => $count) {
            $this->assertSame($count, $metrics[$label], $label);
            $this->assertSame($count * 50.0, $metrics[$label.' (%)'], $label);
        }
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
