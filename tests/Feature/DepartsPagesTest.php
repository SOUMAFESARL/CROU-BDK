<?php

namespace Tests\Feature;

use App\Http\Controllers\admin\immobilier\depart_etat_des_lieux\DepartEtatDesLieuxController;
use App\Http\Controllers\admin\immobilier\depart_etat_des_lieux\DepartureSettingController;
use App\Models\DepartureRequest;
use App\Models\MotifCloture;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** Pages Inertia des départs : demandes de sortie, états des lieux, paramètres de clôture et actions associées. */
class DepartsPagesTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');

        Schema::create('cite', function (Blueprint $t) {
            $t->string('id_cite')->primary();
            $t->string('name');
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('batiment', function (Blueprint $t) {
            $t->string('id_batiment')->primary();
            $t->string('cite_id');
            $t->string('name');
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('chambre', function (Blueprint $t) {
            $t->string('id_chambre')->primary();
            $t->string('cite_id');
            $t->string('batiment_id');
            $t->string('numero_chambre');
            $t->string('niveau_aile_code')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('niveau_aile_batiment', function (Blueprint $t) {
            $t->increments('id_niveau_aile');
            $t->string('niveau_aile_code');
            $t->integer('niveau_numero');
            $t->timestamps();
        });
        Schema::create('etudiants', function (Blueprint $t) {
            $t->string('nom')->nullable();
            $t->string('prenoms')->nullable();
            $t->string('id_etudiant')->primary();
            $t->string('name');
            $t->string('matricule')->nullable();
            $t->string('email1')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('assignation_chambres', function (Blueprint $t) {
            $t->string('id_assignation')->primary();
            $t->string('etudiant_id');
            $t->string('chambre_id');
            $t->string('statut');
            $t->timestamp('date_assignation')->nullable();
            $t->timestamp('date_fin')->nullable();
            $t->timestamps();
        });
        Schema::create('etat_des_lieux', function (Blueprint $t) {
            $t->string('etat_des_lieux_id')->primary();
            foreach (['id_cite', 'id_batiment', 'id_chambre', 'id_etudiant', 'type_etat', 'observation_generale', 'signature_crou', 'signature_etudiant', 'created_by', 'updated_by'] as $colonne) {
                $t->string($colonne)->nullable();
            }
            $t->dateTime('date_etat')->nullable();
            $t->integer('nbre_cle_recus')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('edl_piece', function (Blueprint $t) {
            $t->string('edl_piece_id')->primary();
            $t->string('id_etat_des_lieux');
            $t->string('name_piece');
            $t->integer('ordre')->default(1);
            $t->string('created_by')->nullable();
            $t->string('updated_by')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('edl_element', function (Blueprint $t) {
            $t->string('edl_element_id')->primary();
            $t->string('id_edl_piece');
            $t->string('name_element');
            $t->string('etat')->nullable();
            $t->text('observation')->nullable();
            $t->string('photo')->nullable();
            $t->integer('ordre')->default(1);
            $t->string('created_by')->nullable();
            $t->string('updated_by')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('edl_image', function (Blueprint $t) {
            $t->string('edl_image_id')->primary();
            $t->string('id_edl_piece');
            $t->string('chemin_fichier');
            $t->string('created_by')->nullable();
            $t->string('updated_by')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        (require database_path('migrations/2026_08_10_000001_create_sanctions_tables.php'))->up();
        (require database_path('migrations/2026_08_10_000004_create_departure_settings_table.php'))->up();
        (require database_path('migrations/2026_08_10_000005_create_departure_requests_and_settlements.php'))->up();
        (require database_path('migrations/2026_08_31_000010_complete_departure_workflow.php'))->up();
        (require database_path('migrations/2026_12_14_000003_supprimer_penalite_preavis.php'))->up();
        (require database_path('migrations/2026_12_14_000001_create_remboursements_caution_table.php'))->up();
        (require database_path('migrations/2026_12_18_000004_create_motifs_cloture_table.php'))->up();
        (require database_path('migrations/2026_12_18_000005_add_suppression_to_motifs_cloture.php'))->up();
        Schema::table('departure_requests', fn (Blueprint $t) => $t->string('sanction_id', 150)->nullable());
        (require database_path('migrations/2026_12_30_000002_add_campagne_cloturee_to_departure_requests.php'))->up();

        DB::table('cite')->insert(['id_cite' => 'c1', 'name' => 'Cité Bondoukou']);
        DB::table('cite')->insert(['id_cite' => 'c2', 'name' => 'Cité Est']);
        DB::table('batiment')->insert([
            ['id_batiment' => 'b1', 'cite_id' => 'c1', 'name' => 'Bâtiment A'],
            ['id_batiment' => 'b2', 'cite_id' => 'c2', 'name' => 'Bâtiment B'],
        ]);
        DB::table('niveau_aile_batiment')->insert([
            ['niveau_aile_code' => 'n0', 'niveau_numero' => 0],
            ['niveau_aile_code' => 'n1', 'niveau_numero' => 1],
        ]);
        DB::table('chambre')->insert([
            ['id_chambre' => 'ch1', 'cite_id' => 'c1', 'batiment_id' => 'b1', 'numero_chambre' => 'A-12', 'niveau_aile_code' => 'n0'],
            ['id_chambre' => 'ch2', 'cite_id' => 'c1', 'batiment_id' => 'b1', 'numero_chambre' => 'A-14', 'niveau_aile_code' => 'n1'],
            ['id_chambre' => 'ch3', 'cite_id' => 'c2', 'batiment_id' => 'b2', 'numero_chambre' => 'B-01', 'niveau_aile_code' => null],
        ]);
        DB::table('etudiants')->insert([
            ['id_etudiant' => 'e1', 'name' => 'Awa Koné', 'matricule' => 'M001', 'email1' => 'awa@example.ci'],
            ['id_etudiant' => 'e2', 'name' => 'Yao Kouassi', 'matricule' => 'M002', 'email1' => null],
            ['id_etudiant' => 'e3', 'name' => 'Ama Brou', 'matricule' => 'M003', 'email1' => null],
        ]);
        DB::table('assignation_chambres')->insert([
            ['id_assignation' => 'a1', 'etudiant_id' => 'e1', 'chambre_id' => 'ch1', 'statut' => 'confirmee', 'date_assignation' => now()->subMonth()],
            ['id_assignation' => 'a2', 'etudiant_id' => 'e2', 'chambre_id' => 'ch2', 'statut' => 'confirmee', 'date_assignation' => now()->subMonth()],
        ]);
        DB::table('departure_settings')->insert(['notice_days' => 30, 'unpaid_blocking_threshold' => 0, 'damage_retention_grid' => json_encode([['label' => 'Serrure', 'amount' => 7500]])]);

        $demande = fn (string $id, string $etudiant, string $chambre, string $statut, string $decision) => [
            'id_demande_sortie' => $id, 'etudiant_id' => $etudiant, 'assignation_id' => 'a-'.$etudiant, 'chambre_id' => $chambre,
            'date_demande' => '2026-10-01', 'date_sortie_prevue' => '2026-11-15', 'motif' => 'fin_etudes', 'statut' => $statut, 'decision' => $decision,
        ];
        DB::table('departure_requests')->insert([
            $demande('r1', 'e1', 'ch1', 'en_attente', 'en_attente'),
            $demande('r2', 'e2', 'ch2', 'en_attente', 'approuvee'),
            $demande('r3', 'e3', 'ch1', 'cloturee', 'approuvee'),
            $demande('r4', 'e3', 'ch1', 'annulee', 'refusee'),
        ]);
        DB::table('departure_settlements')->insert([
            'id_decompte' => 's3', 'demande_sortie_id' => 'r3', 'etat_des_lieux_id' => 'edl-s', 'etudiant_id' => 'e3', 'chambre_id' => 'ch1',
            'preavis_requis_jours' => 30, 'preavis_effectif_jours' => 10, 'total_retenues' => 5000,
            'impute_caution' => 5000, 'caution_disponible' => 20000, 'caution_a_restituer' => 15000,
        ]);
        DB::table('etat_des_lieux')->insert([
            'etat_des_lieux_id' => 'edl-e', 'id_cite' => 'c1', 'id_batiment' => 'b1', 'id_chambre' => 'ch1', 'id_etudiant' => 'e1',
            'type_etat' => 'entree', 'date_etat' => '2026-09-02 00:00:00', 'nbre_cle_recus' => 2, 'signature_etudiant' => 'signatures/e1.png',
        ]);
        DB::table('edl_piece')->insert(['edl_piece_id' => 'p1', 'id_etat_des_lieux' => 'edl-e', 'name_piece' => 'Chambre']);
        DB::table('edl_element')->insert(['edl_element_id' => 'el1', 'id_edl_piece' => 'p1', 'name_element' => 'Serrure', 'etat' => 'bon']);

        $this->actingAs(new User(['id_user' => 'admin', 'name' => 'Admin', 'role_id' => 1]), 'admin');
    }

    private function page(string $controleur, string $action, string $composant, array $query = []): array
    {
        $request = Request::create('/admin/gestion-hebergement/depart-etat-des-lieux', 'GET', $query);
        $request->headers->set('X-Inertia', 'true');
        $request->setUserResolver(fn () => auth('admin')->user());
        $this->app->instance('request', $request);

        $page = app()->call([app($controleur), $action], ['request' => $request])->toResponse($request)->getData(true);
        $this->assertSame($composant, $page['component']);

        return $page['props'];
    }

    private function action(string $methode, array $donnees, array $parametres = []): mixed
    {
        $request = Request::create('/admin/gestion-hebergement/depart-etat-des-lieux', 'POST', $donnees);
        $request->setUserResolver(fn () => auth('admin')->user());
        $this->app->instance('request', $request);

        return app()->call([app(DepartEtatDesLieuxController::class), $methode], ['request' => $request, ...$parametres]);
    }

    public function test_page_des_departs_avec_statuts_actions_et_decompte(): void
    {
        $props = $this->page(DepartEtatDesLieuxController::class, 'depart', 'Admin/Hebergement/Departs/Index');
        $demandes = collect($props['demandes'])->keyBy('id');

        $this->assertSame(['en_attente', 'approuvee', 'cloturee', 'refusee'], [$demandes['r1']['statut'], $demandes['r2']['statut'], $demandes['r3']['statut'], $demandes['r4']['statut']]);
        $this->assertSame('Fin d’études', $demandes['r1']['motif']);
        $this->assertSame('Cité Bondoukou', $demandes['r1']['cite']);
        // Décision seulement pour une demande à traiter ; état des lieux seulement pour une demande approuvée.
        $this->assertNotNull($demandes['r1']['urls']['decision']);
        $this->assertNull($demandes['r2']['urls']['decision']);
        $this->assertStringContainsString('etudiant=e2', $demandes['r2']['urls']['etat_des_lieux']);
        $this->assertNull($demandes['r1']['urls']['etat_des_lieux']);
        // Décompte et restitution de la caution d'un séjour clôturé.
        $this->assertSame(15000.0, (float) $demandes['r3']['decompte']['caution_a_restituer']);
        // Pas de restitution avant la signature de l'état des lieux de sortie par l'étudiant.
        $this->assertTrue($demandes['r3']['decompte']['signature_attendue']);
        $this->assertNull($demandes['r3']['urls']['restitution']);
        $this->assertNotNull($demandes['r3']['urls']['pdf']);
        // Résidents en séjour pour une nouvelle demande, préavis déjà déposé signalé.
        $residents = collect($props['residents'])->keyBy('id');
        $this->assertTrue($residents['e1']['preavis']);
        $this->assertSame('A-14', $residents['e2']['chambre']);
        // Logement complet pour viser une chambre, un étage, un bâtiment ou une cité.
        $this->assertSame(['ch2', 'b1', 'Bâtiment A', 1, 'c1', 'Cité Bondoukou'], [
            $residents['e2']['chambre_id'], $residents['e2']['batiment_id'], $residents['e2']['batiment'], $residents['e2']['niveau'], $residents['e2']['cite_id'], $residents['e2']['cite'],
        ]);
        $this->assertSame(0, $residents['e1']['niveau']);
        $this->assertSame('entree', $props['inspections'][0]['type']);
        $this->assertStringEndsWith('/etat-des-lieux/edl-e/pdf', $props['inspections'][0]['pdf']);
        $this->assertNotNull($props['urls']['store']);
        $this->assertArrayNotHasKey('modesRestitution', $props);
        // Liste des états des lieux affichée en premier onglet de la page.
        $edl = collect($props['etatsDesLieux']['residents'])->keyBy('id');
        $this->assertSame('r2', $edl['e2']['demande']['id']);
        $this->assertNotNull($edl['e1']['entree']);
        $this->assertSame(30, $props['etatsDesLieux']['preavisJours']);
        $this->assertNotNull($props['etatsDesLieux']['urls']['store']);
        $this->assertSame('e2', $demandes['r2']['etudiant_id']);

        DB::table('etat_des_lieux')->insert([
            'etat_des_lieux_id' => 'edl-s', 'id_cite' => 'c1', 'id_batiment' => 'b1', 'id_chambre' => 'ch1', 'id_etudiant' => 'e3',
            'type_etat' => 'sortie', 'date_etat' => '2026-11-15 00:00:00', 'signature_etudiant' => 'signatures/e3.png',
        ]);
        $signee = collect($this->page(DepartEtatDesLieuxController::class, 'depart', 'Admin/Hebergement/Departs/Index')['demandes'])->keyBy('id')['r3'];
        $this->assertFalse($signee['decompte']['signature_attendue']);
        $this->assertStringEndsWith('/decompte/s3/restitution-caution', $signee['urls']['restitution']);
    }

    public function test_page_des_etats_des_lieux_signature_et_sortie_a_realiser(): void
    {
        $props = $this->page(DepartEtatDesLieuxController::class, 'etatDesLieux', 'Admin/Hebergement/Departs/EtatsDesLieux');
        $residents = collect($props['residents'])->keyBy('id');

        $entree = $residents['e1']['entree'];
        $this->assertSame('2026-09-02', $entree['date']);
        $this->assertSame(['nom' => 'Serrure', 'etat' => 'bon', 'observation' => null, 'photo' => null], $entree['pieces'][0]['elements'][0]);
        $this->assertStringEndsWith('/etat-des-lieux/entree/edl-e', $entree['urls']['signer']);
        $this->assertNull($residents['e1']['demande']);
        // Demande approuvée sans état des lieux : sortie à réaliser.
        $this->assertSame('r2', $residents['e2']['demande']['id']);
        $this->assertNull($residents['e2']['entree']);
        $this->assertSame('A-14', $residents['e2']['chambre']);
        $this->assertEquals([['label' => 'Serrure', 'amount' => 7500]], $props['grille']);
        $this->assertSame(30, $props['preavisJours']);
    }

    /** Type de chambre de ch2 (résident e2, sortie approuvée) : serrure et chaise. */
    private function equiperChambre(): void
    {
        Schema::create('type_chambre', function (Blueprint $t) {
            $t->string('id_type_chambre')->primary();
            $t->text('equipement')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::table('chambre', fn (Blueprint $t) => $t->string('type_chambre_id')->nullable());
        DB::table('type_chambre')->insert(['id_type_chambre' => 't1', 'equipement' => json_encode(['Serrure' => 'Serrure', 'Chaise' => 'Chaise'])]);
        DB::table('chambre')->where('id_chambre', 'ch2')->update(['type_chambre_id' => 't1']);
    }

    public function test_equipements_de_la_chambre_fournis_pour_la_sortie_a_realiser(): void
    {
        $this->equiperChambre();

        $props = $this->page(DepartEtatDesLieuxController::class, 'etatDesLieux', 'Admin/Hebergement/Departs/EtatsDesLieux');
        $residents = collect($props['residents'])->keyBy('id');

        $this->assertSame([['libelle' => 'Chaise', 'categorie' => null], ['libelle' => 'Serrure', 'categorie' => null]], $residents['e2']['equipements']);
        // Aucune sortie à réaliser : rien à structurer.
        $this->assertSame([], $residents['e1']['equipements']);
    }

    public function test_sortie_sans_un_equipement_de_la_chambre_est_refusee(): void
    {
        $this->equiperChambre();

        try {
            $this->action('storeEdl', [
                'type_etat' => 'sortie', 'id_cite' => 'c1', 'id_batiment' => 'b1', 'id_chambre' => 'ch2', 'id_etudiant' => 'e2',
                'etat_chambre_sortie' => 'disponible', 'signature_crou' => 'data:image/png;base64,AAAA',
                'pieces_json' => json_encode([['name_piece' => 'Équipements', 'elements' => [['name_element' => 'serrure', 'etat' => 'bon']]]]),
            ]);
            $this->fail('La sortie devait être refusée.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('« Chaise »', $e->errors()['pieces_json'][0]);
        }
        $this->assertSame(0, DB::table('etat_des_lieux')->where('type_etat', 'sortie')->count());
    }

    public function test_entree_deja_signee_par_le_crou_n_est_plus_a_signer(): void
    {
        DB::table('etat_des_lieux')->update(['signature_crou' => 'signatures/crou.png']);

        $props = $this->page(DepartEtatDesLieuxController::class, 'etatDesLieux', 'Admin/Hebergement/Departs/EtatsDesLieux');

        $this->assertNull($props['residents'][0]['entree']['urls']['signer']);
        $this->assertStringEndsWith('/signatures/crou.png', $props['residents'][0]['entree']['signature_crou']);
    }

    public function test_page_des_parametres_de_cloture(): void
    {
        $props = $this->page(DepartureSettingController::class, 'edit', 'Admin/Hebergement/Departs/Parametres');

        $this->assertSame(30, $props['settings']['notice_days']);
        $this->assertArrayNotHasKey('late_notice_penalty', $props['settings']);
        $this->assertEquals([['label' => 'Serrure', 'amount' => 7500]], $props['settings']['damage_retention_grid']);
        $this->assertNotNull($props['urls']['update']);
    }

    public function test_nouvelle_demande_de_sortie_redirige_avec_message(): void
    {
        $reponse = $this->action('storeDepartureRequest', ['etudiant_id' => 'e2', 'date_sortie_prevue' => now()->addDays(40)->toDateString(), 'motif' => 'stage']);

        $this->assertInstanceOf(RedirectResponse::class, $reponse);
        $this->assertSame("Libération de chambre enregistrée. L'état des lieux de sortie peut être réalisé.", session('success'));
        // La demande en attente de l'étudiant est remplacée (une seule demande ouverte).
        $this->assertSame(1, DepartureRequest::where('etudiant_id', 'e2')->where('statut', 'en_attente')->count());
        $this->assertSame('stage', DepartureRequest::where('etudiant_id', 'e2')->value('motif'));
        // Libération saisie par l'administration : approuvée d'office, aucune décision attendue.
        $liberation = DepartureRequest::where('etudiant_id', 'e2')->where('statut', 'en_attente')->first();
        $this->assertSame('approuvee', $liberation->decision);
        $this->assertNotNull($liberation->date_decision);
    }

    public function test_migration_approuve_les_anciennes_liberations_saisies_par_l_administration(): void
    {
        Schema::create('users', fn (Blueprint $t) => $t->string('id_user')->primary());
        DB::table('users')->insert(['id_user' => 'admin-1']);
        // r1 : saisie par un administrateur ; r5 : demande de l'étudiant lui-même ; r6 : auteur inconnu.
        DB::table('departure_requests')->where('id_demande_sortie', 'r1')->update(['created_by' => 'admin-1']);
        DB::table('departure_requests')->insert([
            ['id_demande_sortie' => 'r5', 'etudiant_id' => 'e3', 'assignation_id' => 'a-e3', 'chambre_id' => 'ch1', 'date_demande' => '2026-10-01',
                'date_sortie_prevue' => '2026-11-15', 'motif' => 'stage', 'statut' => 'en_attente', 'decision' => 'en_attente', 'created_by' => 'e3'],
            ['id_demande_sortie' => 'r6', 'etudiant_id' => 'e4', 'assignation_id' => 'a-e4', 'chambre_id' => 'ch1', 'date_demande' => '2026-10-01',
                'date_sortie_prevue' => '2026-11-15', 'motif' => 'stage', 'statut' => 'en_attente', 'decision' => 'en_attente', 'created_by' => null],
        ]);

        (require database_path('migrations/2026_12_14_000004_approuver_liberations_chambre_admin.php'))->up();

        $r1 = DB::table('departure_requests')->where('id_demande_sortie', 'r1')->first();
        $this->assertSame('approuvee', $r1->decision);
        $this->assertSame('admin-1', $r1->traite_par);
        $this->assertNotNull($r1->date_decision);
        $this->assertSame('en_attente', DB::table('departure_requests')->where('id_demande_sortie', 'r5')->value('decision'));
        $this->assertSame('en_attente', DB::table('departure_requests')->where('id_demande_sortie', 'r6')->value('decision'));
    }

    /** Ajoute un résident en séjour (e4) dans la chambre ch1 : deux occupants. */
    private function ajouterColocataire(): void
    {
        DB::table('etudiants')->insert(['id_etudiant' => 'e4', 'name' => 'Koffi Yao', 'matricule' => 'M004']);
        DB::table('assignation_chambres')->insert(['id_assignation' => 'a4', 'etudiant_id' => 'e4', 'chambre_id' => 'ch1', 'statut' => 'confirmee', 'date_assignation' => now()->subMonth()]);
    }

    private function demandesEnAttente(): array
    {
        return DepartureRequest::where('statut', 'en_attente')->orderBy('etudiant_id')->pluck('date_sortie_prevue', 'etudiant_id')
            ->map(fn ($date) => $date->toDateString())->all();
    }

    public function test_demande_pour_une_chambre_vise_tous_ses_occupants(): void
    {
        $this->ajouterColocataire();
        $date = now()->addDays(30)->toDateString();

        $this->action('storeDepartureRequest', ['portee' => 'chambre', 'chambre_id' => 'ch1', 'date_sortie_prevue' => $date, 'motif' => 'autre']);

        $this->assertSame("2 libérations de chambre enregistrées. L'état des lieux de sortie peut être réalisé.", session('success'));
        // e1 avait déjà une demande en attente : elle est remplacée ; e2 (autre chambre) n'est pas concerné.
        $this->assertSame($date, $this->demandesEnAttente()['e1']);
        $this->assertSame($date, $this->demandesEnAttente()['e4']);
        $this->assertSame(1, DepartureRequest::where('etudiant_id', 'e1')->where('statut', 'en_attente')->count());
        $this->assertSame('ch1', DepartureRequest::where('etudiant_id', 'e4')->value('chambre_id'));
        $this->assertSame('2026-11-15', $this->demandesEnAttente()['e2']);
    }

    public function test_demande_pour_un_etage_d_un_batiment(): void
    {
        $this->ajouterColocataire();
        $date = now()->addDays(20)->toDateString();

        $this->action('storeDepartureRequest', ['portee' => 'etage', 'batiment_id' => 'b1', 'niveau' => '1', 'date_sortie_prevue' => $date, 'motif' => 'autre']);

        $this->assertSame("Libération de chambre enregistrée. L'état des lieux de sortie peut être réalisé.", session('success'));
        $this->assertSame($date, $this->demandesEnAttente()['e2']);
        $this->assertSame('2026-11-15', $this->demandesEnAttente()['e1']);
        $this->assertArrayNotHasKey('e4', $this->demandesEnAttente());
    }

    public function test_demande_pour_un_batiment_ou_une_cite(): void
    {
        $this->ajouterColocataire();
        $date = now()->addDays(15)->toDateString();

        $this->action('storeDepartureRequest', ['portee' => 'batiment', 'batiment_id' => 'b1', 'date_sortie_prevue' => $date, 'motif' => 'fin_etudes']);
        $this->assertSame("3 libérations de chambre enregistrées. L'état des lieux de sortie peut être réalisé.", session('success'));
        $this->assertSame(['e1' => $date, 'e2' => $date, 'e4' => $date], $this->demandesEnAttente());

        DB::table('etudiants')->insert(['id_etudiant' => 'e5', 'name' => 'Aya N’Guessan']);
        DB::table('assignation_chambres')->insert(['id_assignation' => 'a5', 'etudiant_id' => 'e5', 'chambre_id' => 'ch3', 'statut' => 'confirmee', 'date_assignation' => now()->subMonth()]);
        $this->action('storeDepartureRequest', ['portee' => 'cite', 'cite_id' => 'c2', 'date_sortie_prevue' => $date, 'motif' => 'autre']);
        $this->assertSame("Libération de chambre enregistrée. L'état des lieux de sortie peut être réalisé.", session('success'));
        $this->assertSame('ch3', DepartureRequest::where('etudiant_id', 'e5')->value('chambre_id'));
    }

    public function test_portee_sans_resident_ou_sans_cible_est_refusee(): void
    {
        $date = now()->addDays(10)->toDateString();
        $cas = [
            [['portee' => 'chambre', 'chambre_id' => 'inconnue'], 'chambre_id', 'Aucun résident en séjour dans cette chambre.'],
            [['portee' => 'etage', 'batiment_id' => 'b1', 'niveau' => '5'], 'niveau', 'Aucun résident en séjour à cet étage.'],
            [['portee' => 'cite', 'cite_id' => 'c2'], 'cite_id', 'Aucun résident en séjour dans cette cité.'],
            [['portee' => 'etage', 'batiment_id' => 'b1'], 'niveau', 'Choisissez l’étage.'],
            [['portee' => 'batiment'], 'batiment_id', 'Choisissez le bâtiment.'],
        ];
        foreach ($cas as [$donnees, $champ, $message]) {
            try {
                $this->action('storeDepartureRequest', [...$donnees, 'date_sortie_prevue' => $date, 'motif' => 'autre']);
                $this->fail("La demande doit être refusée : {$message}");
            } catch (ValidationException $e) {
                $this->assertSame([$message], $e->errors()[$champ]);
            }
        }
        $this->assertSame(2, DepartureRequest::where('statut', 'en_attente')->count());
    }

    public function test_motif_propose_ou_saisi_librement(): void
    {
        $date = now()->addDays(30)->toDateString();

        // Un libellé proposé (casse et apostrophe indifférentes) est ramené à son code.
        $this->action('storeDepartureRequest', ['etudiant_id' => 'e2', 'date_sortie_prevue' => $date, 'motif' => "  fin d'études "]);
        $this->assertSame('fin_etudes', DepartureRequest::where('etudiant_id', 'e2')->where('statut', 'en_attente')->value('motif'));

        // Un motif libre est conservé tel quel et affiché sur la page.
        $this->action('storeDepartureRequest', ['etudiant_id' => 'e2', 'date_sortie_prevue' => $date, 'motif' => 'Travaux de rénovation du bâtiment']);
        $this->assertSame('Travaux de rénovation du bâtiment', DepartureRequest::where('etudiant_id', 'e2')->where('statut', 'en_attente')->value('motif'));
        $props = $this->page(DepartEtatDesLieuxController::class, 'depart', 'Admin/Hebergement/Departs/Index');
        $this->assertSame('Travaux de rénovation du bâtiment', collect($props['demandes'])->firstWhere('etudiant_id', 'e2')['motif']);

        try {
            $this->action('storeDepartureRequest', ['etudiant_id' => 'e2', 'date_sortie_prevue' => $date, 'motif' => str_repeat('a', 101)]);
            $this->fail('Un motif de plus de 100 caractères doit être refusé.');
        } catch (ValidationException $e) {
            $this->assertSame(['Le motif ne doit pas dépasser 100 caractères.'], $e->errors()['motif']);
        }
    }

    public function test_motifs_de_cloture_proposes_et_motif_saisi_ajoute(): void
    {
        $props = $this->page(DepartEtatDesLieuxController::class, 'depart', 'Admin/Hebergement/Departs/Index');
        $this->assertContains('Stage professionnel', array_column($props['motifs'], 'label'));

        $date = now()->addDays(30)->toDateString();
        $this->action('storeDepartureRequest', ['etudiant_id' => 'e2', 'date_sortie_prevue' => $date, 'motif' => '  Travaux   de rénovation ']);
        $this->assertSame('Travaux de rénovation', MotifCloture::where('cle', MotifCloture::cle('travaux de renovation'))->value('libelle'));

        // Pas de doublon (casse, accents) ; un code historique ne crée pas de motif « stage ».
        $total = MotifCloture::count();
        $this->action('storeDepartureRequest', ['etudiant_id' => 'e2', 'date_sortie_prevue' => $date, 'motif' => 'TRAVAUX DE RENOVATION']);
        $this->action('storeDepartureRequest', ['etudiant_id' => 'e2', 'date_sortie_prevue' => $date, 'motif' => 'stage']);
        $this->assertSame($total, MotifCloture::count());

        $props = $this->page(DepartureSettingController::class, 'edit', 'Admin/Hebergement/Departs/Parametres', ['onglet' => 'motifs']);
        $this->assertSame('motifs', $props['onglet']);
        $motifs = collect($props['motifs'])->keyBy('libelle');
        // r1, r3 et r4 portent le code « fin_etudes » (r2, en attente pour e2, a été remplacée par les saisies ci-dessus).
        $this->assertSame(3, $motifs['Fin d’études']['utilisations']);
        $this->assertSame(1, $motifs['Stage professionnel']['utilisations']);
        $this->assertNotNull($props['urls']['motif_store']);
    }

    public function test_ajout_modification_et_suppression_d_un_motif_de_cloture(): void
    {
        $controleur = app(DepartureSettingController::class);
        $requete = fn (array $donnees) => Request::create('/', 'POST', $donnees);

        $controleur->storeMotif($requete(['libelle' => ' Exclusion   définitive ']));
        $motif = MotifCloture::where('libelle', 'Exclusion définitive')->firstOrFail();

        try {
            $controleur->storeMotif($requete(['libelle' => 'exclusion definitive']));
            $this->fail('Un motif en double doit être refusé.');
        } catch (ValidationException $e) {
            $this->assertSame(['Ce motif existe déjà.'], $e->errors()['libelle']);
        }

        $controleur->updateMotif($requete(['libelle' => 'Exclusion temporaire']), $motif->id_motif);
        $this->assertSame('Exclusion temporaire', $motif->fresh()->libelle);

        // La suppression exige un motif.
        try {
            $controleur->destroyMotif($requete(['motif_suppression' => '   ']), $motif->id_motif);
            $this->fail('Le motif de la suppression est obligatoire.');
        } catch (ValidationException $e) {
            $this->assertSame(['Indiquez le motif de la suppression.'], $e->errors()['motif_suppression']);
        }
        $this->assertNotNull(MotifCloture::find($motif->id_motif));

        $controleur->destroyMotif($requete(['motif_suppression' => ' Saisi par erreur ']), $motif->id_motif);
        $this->assertNull(MotifCloture::find($motif->id_motif));
        $supprime = MotifCloture::withTrashed()->find($motif->id_motif);
        $this->assertSame('Saisi par erreur', $supprime->motif_suppression);
        $this->assertNull($supprime->cle);

        // Un motif supprimé peut être recréé avec le même libellé.
        $controleur->storeMotif($requete(['libelle' => 'Exclusion temporaire']));
        $this->assertSame(1, MotifCloture::where('cle', MotifCloture::cle('Exclusion temporaire'))->count());
    }

    public function test_caution_conservee_apres_la_cloture_d_une_campagne(): void
    {
        DB::table('departure_requests')->whereIn('id_demande_sortie', ['r2', 'r3'])->update(['campagne_cloturee_id' => 'k1']);
        $decompte = fn () => collect($this->page(DepartEtatDesLieuxController::class, 'depart', 'Admin/Hebergement/Departs/Index')['demandes'])->keyBy('id')['r3'];

        $this->assertSame('Remboursement non demandé', $decompte()['decompte']['conservation']);
        $this->assertFalse($decompte()['decompte']['signature_attendue']);
        $this->assertNull($decompte()['urls']['restitution']);

        // Demande de l'étudiant : la restitution redevient possible.
        \App\Models\RemboursementCaution::create(['etudiant_id' => 'e3', 'demande_sortie_id' => 'r3', 'decompte_id' => 's3', 'statut' => 'a_verifier']);
        $this->assertNull($decompte()['decompte']['conservation']);
        $this->assertNotNull($decompte()['urls']['restitution']);

        // « Libérer chambre » sur un résident dont la campagne est clôturée : l'administration a demandé sa sortie.
        $this->action('storeDepartureRequest', ['etudiant_id' => 'e2', 'date_sortie_prevue' => now()->addDays(5)->toDateString(), 'motif' => 'Exclusion']);
        $this->assertNull(DepartureRequest::find('r2')->campagne_cloturee_id);
    }

    public function test_demande_refusee_sans_sejour_en_cours(): void
    {
        try {
            $this->action('storeDepartureRequest', ['etudiant_id' => 'e3', 'date_sortie_prevue' => now()->addDays(5)->toDateString(), 'motif' => 'autre']);
            $this->fail('Une demande sans séjour en cours doit être refusée.');
        } catch (ValidationException $e) {
            $this->assertSame(["Ce résident n'a pas de séjour en cours."], $e->errors()['etudiant_id']);
        }
    }

    public function test_refus_exige_un_motif_et_approbation_enregistree(): void
    {
        try {
            $this->action('decide', ['decision' => 'refusee'], ['id' => 'r1']);
            $this->fail('Le motif du refus est obligatoire.');
        } catch (ValidationException $e) {
            $this->assertSame(['Indiquez le motif du refus.'], $e->errors()['motif_decision']);
        }

        $this->action('decide', ['decision' => 'approuvee'], ['id' => 'r1']);
        $this->assertSame('approuvee', DepartureRequest::find('r1')->decision);
    }

    public function test_sortie_sans_signature_du_crou_est_refusee(): void
    {
        try {
            $this->action('storeEdl', [
                'type_etat' => 'sortie', 'id_cite' => 'c1', 'id_batiment' => 'b1', 'id_chambre' => 'ch2', 'id_etudiant' => 'e2',
                'etat_chambre_sortie' => 'disponible', 'pieces_json' => '[]',
            ]);
            $this->fail('La signature du CROU est obligatoire.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('signature_crou', $e->errors());
        }
        $this->assertSame('en_attente', DepartureRequest::find('r2')->statut);
    }

    public function test_routes_du_module_enregistrees_dans_les_permissions(): void
    {
        $routes = config('admin_permissions.routes');
        $this->assertSame('hebergement.departs.view', $routes['admin.hebergement.depart_etat_des_lieux.edl.pdf']);
        $this->assertSame('hebergement.departs.close', $routes['admin.hebergement.depart_etat_des_lieux.departure_request.decision']);
        $this->assertSame('hebergement.parametrage.configure', $routes['admin.hebergement.depart_etat_des_lieux.settings.update']);
        foreach (['store', 'update', 'destroy'] as $action) {
            $this->assertSame('hebergement.parametrage.configure', $routes["admin.hebergement.depart_etat_des_lieux.settings.motifs.{$action}"]);
        }
    }
}
