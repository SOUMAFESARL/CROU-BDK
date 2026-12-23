<?php

namespace Tests\Feature;

use App\Services\HousingReportingService;
use App\Services\ResidentReportingService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** Reporting « Résidents et contrats » : uniquement les étudiants résidents de la campagne affichée. */
class ResidentsReportingTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(new \App\Models\User(['role_id' => 1]), 'admin');
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');
        $this->travelTo(now()->setDate(2026, 9, 25)->startOfDay());

        Schema::create('cite', function (Blueprint $t) {
            $t->string('id_cite'); $t->string('name'); $t->string('statut')->default('actif'); $t->softDeletes();
        });
        Schema::create('batiment', function (Blueprint $t) {
            $t->string('id_batiment'); $t->string('cite_id'); $t->string('name'); $t->softDeletes();
        });
        Schema::create('type_chambre', function (Blueprint $t) {
            $t->string('id_type_chambre'); $t->string('name');
        });
        Schema::create('chambre', function (Blueprint $t) {
            $t->string('id_chambre'); $t->string('cite_id'); $t->string('batiment_id'); $t->string('numero_chambre');
            $t->string('type_chambre_id'); $t->integer('capacite_max')->default(2); $t->string('etat')->default('occupee'); $t->softDeletes();
        });
        Schema::create('lits', function (Blueprint $t) {
            $t->id(); $t->string('chambre_id'); $t->unsignedInteger('numero'); $t->timestamps();
        });
        Schema::create('assignation_chambres', function (Blueprint $t) {
            $t->string('id_assignation'); $t->string('chambre_id'); $t->string('etudiant_id'); $t->string('statut');
            $t->unsignedBigInteger('lit_id')->nullable(); $t->dateTime('date_assignation'); $t->dateTime('date_fin')->nullable();
            $t->string('campagne_id')->nullable(); $t->timestamps();
        });
        Schema::create('genre', function (Blueprint $t) {
            $t->id(); $t->string('name');
        });
        Schema::create('etudiants', function (Blueprint $t) {
            $t->string('id_etudiant'); $t->string('name'); $t->string('matricule')->nullable(); $t->string('telephone1')->nullable();
            $t->unsignedBigInteger('genre_id')->nullable(); $t->string('statut_inscription'); $t->timestamps(); $t->softDeletes();
        });
        Schema::create('campagne', function (Blueprint $t) {
            $t->string('id_campagne'); $t->string('libelle'); $t->string('annee_campagne')->nullable(); $t->string('statut')->default('active');
            $t->boolean('admission'); $t->boolean('readmission'); $t->timestamps(); $t->softDeletes();
        });
        Schema::create('demande', function (Blueprint $t) {
            $t->string('id_demande'); $t->string('etudiant_id'); $t->string('campagne_id'); $t->string('etat_dossier');
            $t->string('niveau_etude_actuel_code')->nullable(); $t->string('filiere_code')->nullable(); $t->boolean('boursier')->nullable(); $t->timestamps();
        });
        Schema::create('niveau_etude', function (Blueprint $t) {
            $t->string('id_niveau_etude'); $t->string('name'); $t->integer('ordre')->default(0);
        });
        Schema::create('filiere', function (Blueprint $t) {
            $t->increments('id_filiere'); $t->string('name');
        });
        Schema::create('student_contract_approvals', function (Blueprint $t) {
            $t->string('id'); $t->string('assignment_id'); $t->string('student_id'); $t->timestamp('approved_at')->nullable(); $t->timestamps();
        });

        DB::table('cite')->insert([['id_cite' => 'A', 'name' => 'Cité A'], ['id_cite' => 'B', 'name' => 'Cité B']]);
        DB::table('batiment')->insert([['id_batiment' => 'b1', 'cite_id' => 'A', 'name' => 'Bâtiment A'], ['id_batiment' => 'b2', 'cite_id' => 'B', 'name' => 'Bâtiment B']]);
        DB::table('type_chambre')->insert([['id_type_chambre' => 'd', 'name' => 'Double'], ['id_type_chambre' => 's', 'name' => 'Simple']]);
        DB::table('chambre')->insert([
            ['id_chambre' => 'r1', 'cite_id' => 'A', 'batiment_id' => 'b1', 'numero_chambre' => '101', 'type_chambre_id' => 'd'],
            ['id_chambre' => 'r2', 'cite_id' => 'A', 'batiment_id' => 'b1', 'numero_chambre' => '102', 'type_chambre_id' => 'd'],
            ['id_chambre' => 'r3', 'cite_id' => 'B', 'batiment_id' => 'b2', 'numero_chambre' => '201', 'type_chambre_id' => 's'],
        ]);
        DB::table('lits')->insert(['id' => 1, 'chambre_id' => 'r1', 'numero' => 2]);
        DB::table('genre')->insert([['id' => 1, 'name' => 'Masculin'], ['id' => 2, 'name' => 'Féminin']]);
        DB::table('campagne')->insert([
            ['id_campagne' => 'c26', 'libelle' => 'Campagne 2026', 'statut' => 'active', 'admission' => true, 'readmission' => true, 'created_at' => '2026-01-01'],
            ['id_campagne' => 'c25', 'libelle' => 'Campagne 2025', 'statut' => 'cloturee', 'admission' => true, 'readmission' => false, 'created_at' => '2025-01-01'],
        ]);
        DB::table('niveau_etude')->insert([['id_niveau_etude' => 'L1', 'name' => 'Licence 1', 'ordre' => 1], ['id_niveau_etude' => 'M1', 'name' => 'Master 1', 'ordre' => 4]]);
        DB::table('filiere')->insert([['id_filiere' => 1, 'name' => 'Informatique'], ['id_filiere' => 2, 'name' => 'Droit']]);
        DB::table('etudiants')->insert([
            ['id_etudiant' => 'h1', 'name' => 'KOUAME Yao', 'matricule' => 'M-001', 'genre_id' => 1, 'statut_inscription' => 'residents'],
            ['id_etudiant' => 'f1', 'name' => 'KONE Awa', 'matricule' => 'M-002', 'genre_id' => 2, 'statut_inscription' => 'residents'],
            // Résident sans demande (admission directe) ni genre renseigné.
            ['id_etudiant' => 'x1', 'name' => 'BAMBA Ali', 'matricule' => 'M-003', 'genre_id' => null, 'statut_inscription' => 'residents'],
            // Admis à loger : pas encore résident, jamais compté.
            ['id_etudiant' => 'n1', 'name' => 'TRAORE Ibrahim', 'matricule' => 'M-004', 'genre_id' => 1, 'statut_inscription' => 'en_verification'],
            // Résident d'une autre campagne.
            ['id_etudiant' => 'o1', 'name' => 'YAO Marie', 'matricule' => 'M-005', 'genre_id' => 2, 'statut_inscription' => 'residents'],
        ]);
        DB::table('demande')->insert([
            ['id_demande' => 'd1', 'etudiant_id' => 'h1', 'campagne_id' => 'c26', 'etat_dossier' => 'attribue_definitif', 'niveau_etude_actuel_code' => 'L1', 'filiere_code' => '1', 'boursier' => true, 'created_at' => '2026-08-01'],
            ['id_demande' => 'd2', 'etudiant_id' => 'f1', 'campagne_id' => 'c26', 'etat_dossier' => 'attribue_definitif', 'niveau_etude_actuel_code' => 'M1', 'filiere_code' => '2', 'boursier' => null, 'created_at' => '2026-08-02'],
            ['id_demande' => 'd4', 'etudiant_id' => 'n1', 'campagne_id' => 'c26', 'etat_dossier' => 'confirme', 'niveau_etude_actuel_code' => 'L1', 'filiere_code' => '1', 'boursier' => false, 'created_at' => '2026-08-03'],
            ['id_demande' => 'd5', 'etudiant_id' => 'o1', 'campagne_id' => 'c25', 'etat_dossier' => 'attribue_definitif', 'niveau_etude_actuel_code' => 'L1', 'filiere_code' => '1', 'boursier' => false, 'created_at' => '2025-08-01'],
        ]);
        DB::table('assignation_chambres')->insert([
            // f1 a déjà logé en 2025 : réadmission dans la campagne mixte.
            ['id_assignation' => 'ancien', 'chambre_id' => 'r2', 'etudiant_id' => 'f1', 'statut' => 'confirmee', 'lit_id' => null, 'date_assignation' => '2025-09-01', 'date_fin' => '2026-06-30', 'campagne_id' => 'c25'],
            ['id_assignation' => 'a1', 'chambre_id' => 'r1', 'etudiant_id' => 'h1', 'statut' => 'confirmee', 'lit_id' => 1, 'date_assignation' => '2026-09-10', 'date_fin' => null, 'campagne_id' => 'c26'],
            ['id_assignation' => 'a2', 'chambre_id' => 'r3', 'etudiant_id' => 'f1', 'statut' => 'confirmee', 'lit_id' => null, 'date_assignation' => '2026-09-20', 'date_fin' => null, 'campagne_id' => 'c26'],
            ['id_assignation' => 'a3', 'chambre_id' => 'r1', 'etudiant_id' => 'x1', 'statut' => 'confirmee', 'lit_id' => null, 'date_assignation' => '2026-09-15', 'date_fin' => null, 'campagne_id' => 'c26'],
            ['id_assignation' => 'a5', 'chambre_id' => 'r2', 'etudiant_id' => 'o1', 'statut' => 'confirmee', 'lit_id' => null, 'date_assignation' => '2025-09-05', 'date_fin' => null, 'campagne_id' => 'c25'],
        ]);
        DB::table('student_contract_approvals')->insert([
            ['id' => 'k1', 'assignment_id' => 'a1', 'student_id' => 'h1', 'approved_at' => '2026-09-12 10:00:00'],
            // Contrat consulté mais pas encore approuvé.
            ['id' => 'k3', 'assignment_id' => 'a3', 'student_id' => 'x1', 'approved_at' => null],
        ]);
    }

    private function sections(string $campagne = 'c26'): array
    {
        return (new HousingReportingService)->reports('residents', now()->startOfMonth(), now()->endOfDay(), null, null, $campagne)['residents']['sections'];
    }

    public function test_overview_counts_only_residents_of_the_selected_campaign(): void
    {
        [$vue, $detail] = $this->sections();
        $m = $vue['metrics'];

        $this->assertSame(['overview', 'residents'], [$vue['tab'], $detail['tab']]);
        $this->assertSame([3, 2, 1, 2], [$m['Résidents'], $m['Nouveaux résidents'], $m['Résidents réadmis'], $m['Chambres occupées']]);
        $this->assertSame([1, 1, 1], [$m['Résidents · Hommes'], $m['Résidents · Femmes'], $m['Résidents · Non renseigné']]);
        $this->assertSame([1, 0, 1], [$m['Nouveaux résidents · Hommes'], $m['Nouveaux résidents · Femmes'], $m['Nouveaux résidents · Non renseigné']]);
        $this->assertSame([0, 1], [$m['Résidents réadmis · Hommes'], $m['Résidents réadmis · Femmes']]);
        $this->assertArrayNotHasKey('Résidents réadmis · Non renseigné', $m);
        $this->assertSame([1, 1], [$m['Résidents boursiers'], $m['Résidents boursiers · Hommes']]);
        // Contrat de l'affectation en cours : approuvé (h1, 2 jours après l'entrée) ou à approuver (x1 consulté, f1 jamais ouvert).
        $this->assertSame([1, 33.3, 2, 66.7, 2.0], [$m['Contrats approuvés'], $m['Contrats approuvés (%)'], $m['Contrats à approuver'], $m['Contrats à approuver (%)'], $m['Délai moyen d’approbation (j)']]);

        $tables = collect($vue['tables'])->keyBy('title');
        // « Entrées par jour / semaine / mois » retiré à la demande du CROU.
        $this->assertSame(['stacked', 'stacked', 'breakdown'], array_column($vue['tables'], 'kind'));
        $this->assertSame([['Cité A', 1, 0, 1], ['Cité B', 0, 1, 0]], $tables['Résidents par cité']['rows']);
        $this->assertSame([['Licence 1', 1, 0, 0], ['Master 1', 0, 1, 0], ['Non renseigné', 0, 0, 1]], $tables['Niveaux d’étude']['rows']);
        $this->assertSame([['Double', 2], ['Simple', 1]], $tables['Résidents par type de chambre']['rows']);
    }

    public function test_all_campaigns_add_residents_of_other_campaigns_but_never_admitted_students(): void
    {
        $m = $this->sections(HousingReportingService::TOUTES_CAMPAGNES)[0]['metrics'];

        // o1 (femme) entre ; n1, admis à loger, n'est jamais compté.
        $this->assertSame([4, 1, 2], [$m['Résidents'], $m['Résidents · Hommes'], $m['Résidents · Femmes']]);
        $this->assertSame(3, $m['Nouveaux résidents']);
        $this->assertSame(0, $this->sections('c25')[0]['metrics']['Contrats approuvés']);
        $this->assertSame(1, $this->sections('c25')[0]['metrics']['Résidents']);
    }

    public function test_resident_pmr_and_blood_group_filters_combine_and_apply_to_exports(): void
    {
        Schema::table('etudiants', function (Blueprint $t) {
            $t->boolean('pmr_confirme')->default(false);
            $t->integer('groupe_sanguin_id')->nullable();
        });
        Schema::create('groupe_sanguins', function (Blueprint $t) {
            $t->integer('id'); $t->string('name');
        });
        DB::table('groupe_sanguins')->insert([['id' => 1, 'name' => 'A+'], ['id' => 2, 'name' => 'O-']]);
        DB::table('etudiants')->whereIn('id_etudiant', ['h1', 'f1'])->update(['groupe_sanguin_id' => 1]);
        DB::table('etudiants')->where('id_etudiant', 'h1')->update(['pmr_confirme' => true]);
        $service = app(ResidentReportingService::class);
        $filtrer = fn ($data) => $service->filtresEtOptions($data, 'c26')['filtres'];
        $this->assertSame(['A+', 'Non renseigné'], $service->filtresEtOptions([], 'c26')['options']['groupes_sanguins']->pluck('name')->all());
        $this->assertSame('', $filtrer(['groupe_sanguin' => '2'])['groupe_sanguin']);
        foreach (['oui' => 'h1', 'non' => 'f1'] as $pmr => $id) {
            $filtres = $filtrer(['pmr' => $pmr, 'groupe_sanguin' => '1']);
            $this->assertSame([$id], $service->filtrer('c26', $filtres)->pluck('id')->all());
            $this->assertCount(1, $service->export('c26', $filtres)['lignes']);
        }
        $this->assertSame(['x1'], $service->filtrer('c26', $filtrer(['groupe_sanguin' => 'inconnu']))->pluck('id')->all());
    }

    public function test_residents_list_filters_and_options(): void
    {
        $service = app(ResidentReportingService::class);
        $ids = fn (array $entree, string $campagne = 'c26') => $service->filtrer($campagne, $service->filtresEtOptions($entree, $campagne)['filtres'])->pluck('id')->all();

        // Les plus récemment entrés d'abord.
        $this->assertSame(['f1', 'x1', 'h1'], $ids([]));
        $this->assertSame(['h1'], $ids(['genre' => 'hommes']));
        $this->assertSame(['x1'], $ids(['genre' => 'non_renseigne']));
        $this->assertSame(['f1'], $ids(['volet' => 'readmission']));
        $this->assertSame(['f1'], $ids(['residence' => 'B']));
        $this->assertSame(['x1', 'h1'], $ids(['residence' => 'A', 'batiment' => 'b1', 'type' => 'd']));
        $this->assertSame(['h1'], $ids(['contrat' => 'approuve']));
        $this->assertSame(['f1', 'x1'], $ids(['contrat' => 'a_approuver']));
        $this->assertSame(['h1'], $ids(['boursier' => 'oui']));
        $this->assertSame(['f1', 'x1'], $ids(['boursier' => 'non']));
        $this->assertSame(['f1'], $ids(['niveau' => 'M1']));
        $this->assertSame(['h1'], $ids(['filiere' => '1']));
        $this->assertSame(['f1'], $ids(['recherche' => '201']));
        $this->assertSame(['f1'], $ids(['recherche' => 'koné awa']));
        // Filtre de date d'entrée retiré : un ancien paramètre `entree` est ignoré.
        $this->assertSame(['f1', 'x1', 'h1'], $ids(['entree' => 'week', 'entree_repere' => '2026-09-14']));
        $this->assertArrayNotHasKey('entree', $service->filtresEtOptions(['entree' => 'week'], 'c26')['filtres']);
        // Valeurs inconnues ou plus proposées : ignorées (le bâtiment b1 n'est pas dans la cité B).
        $this->assertSame(['f1'], $ids(['residence' => 'B', 'batiment' => 'b1', 'genre' => 'autre']));

        ['filtres' => $filtres, 'options' => $options] = $service->filtresEtOptions([], 'c26');
        $this->assertSame(['Cité A', 'Cité B'], $options['cites']->pluck('name')->all());
        $this->assertSame([], $options['batiments']->all());
        $this->assertSame(['Licence 1', 'Master 1'], $options['niveaux']->pluck('name')->all());
        $this->assertSame('', $filtres['batiment']);
        $this->assertSame(['Bâtiment A'], $service->filtresEtOptions(['residence' => 'A'], 'c26')['options']['batiments']->pluck('name')->all());
        $this->assertSame(['Double'], $service->filtresEtOptions(['residence' => 'A'], 'c26')['options']['types']->pluck('name')->all());

        $ligne = $service->liste('c26', $service->filtresEtOptions(['genre' => 'hommes'], 'c26')['filtres'])->items()[0];
        $this->assertSame(['KOUAME Yao', 'Homme', 'Admission', 'Licence 1', 'Chambre 101 · lit 2', 'Bâtiment A', 'Cité A', 'Double', '10/09/2026', 'approuve', 'Approuvé le 12/09/2026'],
            [$ligne['etudiant'], $ligne['genre'], $ligne['volet'], $ligne['niveau'], $ligne['logement'], $ligne['batiment'], $ligne['cite'], $ligne['type'], $ligne['entree'], $ligne['contrat'], $ligne['contrat_label']]);
    }

    public function test_residents_tab_reloads_only_the_list_and_exports_the_same_residents(): void
    {
        $request = \Illuminate\Http\Request::create('/admin/gestion-hebergement/reporting/residents', 'GET', ['campagne' => 'c26', 'contrat' => 'a_approuver', 'onglet' => 'residents']);
        $request->headers->set('X-Inertia', 'true');
        $request->headers->set('X-Inertia-Partial-Component', 'Admin/Hebergement/Reporting/Index');
        $request->headers->set('X-Inertia-Partial-Data', 'residents');
        $request->setUserResolver(fn ($guard = null) => auth('admin')->user());
        $this->app->instance('request', $request);

        $props = app()->call([app(\App\Http\Controllers\admin\immobilier\ReportingHebergementController::class), 'index'], ['request' => $request, 'module' => 'residents'])->getData(true)['props'];

        $this->assertArrayNotHasKey('reports', $props);
        $this->assertSame(['f1', 'x1'], array_column($props['residents']['liste']['data'], 'id'));
        $this->assertFalse($props['residents']['toutes']);
        $this->assertStringContainsString('onglet=residents', $props['residents']['liste']['first_page_url']);
        $this->assertStringContainsString('campagne=c26', $props['residents']['exports']['excel']);

        $excel = $this->get($props['residents']['exports']['excel'])->assertOk();
        $lignes = \App\Support\SimpleXlsx::read(new \Illuminate\Http\UploadedFile($excel->baseResponse->getFile()->getPathname(), 'residents.xlsx', null, null, true));
        $this->assertSame(['KONE Awa', 'BAMBA Ali'], array_column($lignes, 'Étudiant'));
        $this->assertSame(['À approuver', 'À approuver'], array_column($lignes, 'Contrat'));
        $pdf = $this->get($props['residents']['exports']['pdf'])->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF-', $pdf->getContent());
    }

    public function test_campaign_choice_defaults_to_the_active_campaign(): void
    {
        $request = \Illuminate\Http\Request::create('/admin/gestion-hebergement/reporting/residents', 'GET');
        $request->headers->set('X-Inertia', 'true');
        $request->headers->set('X-Inertia-Partial-Component', 'Admin/Hebergement/Reporting/Index');
        $request->headers->set('X-Inertia-Partial-Data', 'filters,campagnes,reports');
        $request->setUserResolver(fn ($guard = null) => auth('admin')->user());
        $this->app->instance('request', $request);
        $props = app()->call([app(\App\Http\Controllers\admin\immobilier\ReportingHebergementController::class), 'index'], ['request' => $request, 'module' => 'residents'])->getData(true)['props'];

        // Campagne active par défaut (c26), même si une autre est plus récente.
        $this->assertSame(['c26', 'c25'], array_column($props['campagnes'], 'id'));
        $this->assertSame('c26', $props['filters']['campagne']);
        $this->assertSame(3, $props['reports'][0]['sections'][0]['metrics']['Résidents']);
    }
}
