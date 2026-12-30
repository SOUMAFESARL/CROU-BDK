<?php

namespace Tests\Feature;

use App\Http\Controllers\admin\immobilier\vie_residentielle\VieEtudianteController;
use App\Http\Services\Eligibilite\ResultatsAdmission;
use App\Models\User;
use App\Services\AdminAccess;
use App\Services\DossierEtudiant;
use App\Services\DossierEtudiantPdf;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** Vie résidentielle › Vie étudiante : liste des étudiants et dossier complet, bloc par bloc selon les droits. */
class VieEtudianteTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');

        foreach ([
            'etudiants' => ['id_etudiant', 'name', 'nom', 'prenoms', 'matricule', 'telephone1', 'statut_inscription', 'statut', 'updated_by'],
            'demande' => ['id_demande', 'etudiant_id', 'campagne_id', 'assignation_id', 'numero_demande', 'num_table_bac', 'etat_dossier', 'annee_academique_actuel', 'filiere_code',
                'moyenne', 'type_bac', 'credit_valider', 'boursier', 'commentaires', 'niveau_etude_precedent_code', 'niveau_etude_actuel_code'],
            'campagne' => ['id_campagne', 'annee_campagne', 'type_campagne', 'date_debut', 'date_fin'],
            'niveau_etude' => ['id_niveau_etude', 'name', 'abreviation'],
            'admission_derogations' => ['id', 'demande_id', 'status', 'reason', 'decider_name', 'decided_at'],
            ResultatsAdmission::TABLE => ['id', 'demande_id', 'volet', 'resultat', 'publie_at'],
            'dossier_transitions' => ['id', 'demande_id', 'ancien_etat', 'nouvel_etat', 'acteur_type', 'motif', 'details'],
            'cite' => ['id_cite', 'name'],
            'batiment' => ['id_batiment', 'cite_id', 'name'],
            'chambre' => ['id_chambre', 'cite_id', 'batiment_id', 'numero_chambre', 'type_chambre_id'],
            'type_chambre' => ['id_type_chambre', 'name'],
            'assignation_chambres' => ['id_assignation', 'etudiant_id', 'chambre_id', 'campagne_id', 'lit_id', 'statut', 'type_assignation', 'date_assignation', 'date_fin'],
            'student_contract_approvals' => ['id', 'assignment_id', 'student_id', 'approved_at'],
            'housing_entry_appointments' => ['id', 'assignment_id', 'student_id', 'status', 'starts_at', 'ends_at', 'location'],
        ] as $table => $colonnes) {
            Schema::create($table, function (Blueprint $t) use ($colonnes) {
                $t->string(array_shift($colonnes))->primary();
                foreach ($colonnes as $colonne) {
                    $t->string($colonne)->nullable();
                }
                $t->timestamps();
                $t->softDeletes();
            });
        }
        foreach ([
            '2026_08_10_000001_create_sanctions_tables.php',
            '2026_08_10_000002_add_scope_to_sanctions_table.php',
            '2026_08_10_000003_create_disciplinary_reports_tables.php',
            '2026_08_17_000001_add_student_declaration_fields_to_disciplinary_reports.php',
            '2026_08_10_000005_create_departure_requests_and_settlements.php',
            '2026_08_31_000010_complete_departure_workflow.php',
            '2026_11_13_000001_create_parametrage_sanctions_tables.php',
            '2026_12_10_000001_create_reaffectations_tables.php',
        ] as $migration) {
            (require database_path('migrations/'.$migration))->up();
        }

        DB::table('cite')->insert(['id_cite' => 'c1', 'name' => 'Cité Bondoukou']);
        DB::table('batiment')->insert(['id_batiment' => 'b1', 'cite_id' => 'c1', 'name' => 'Bâtiment A']);
        DB::table('chambre')->insert(['id_chambre' => 'ch1', 'cite_id' => 'c1', 'batiment_id' => 'b1', 'numero_chambre' => 'A-12']);
        DB::table('campagne')->insert([['id_campagne' => 'k1', 'annee_campagne' => '2025-2026'], ['id_campagne' => 'k2', 'annee_campagne' => '2026-2027']]);
        DB::table('etudiants')->insert([
            ['id_etudiant' => 'resident', 'name' => 'KONE Awa', 'nom' => 'KONE', 'prenoms' => 'Awa', 'matricule' => 'M001', 'telephone1' => '0700000001', 'statut_inscription' => 'residents'],
            ['id_etudiant' => 'ancien', 'name' => 'YAO Paul', 'nom' => 'YAO', 'prenoms' => 'Paul', 'matricule' => 'M002', 'telephone1' => null, 'statut_inscription' => 'archivee'],
            ['id_etudiant' => 'refuse', 'name' => 'TRAORE Issa', 'nom' => 'TRAORE', 'prenoms' => 'Issa', 'matricule' => null, 'telephone1' => null, 'statut_inscription' => 'demande'],
        ]);
        DB::table('demande')->insert([
            ['id_demande' => 'd1', 'etudiant_id' => 'resident', 'campagne_id' => 'k1', 'numero_demande' => 'N-1', 'num_table_bac' => null, 'etat_dossier' => 'refuse', 'created_at' => '2025-09-01 08:00:00'],
            ['id_demande' => 'd2', 'etudiant_id' => 'resident', 'campagne_id' => 'k2', 'numero_demande' => 'N-2', 'num_table_bac' => null, 'etat_dossier' => 'attribue_definitif', 'created_at' => '2026-09-01 08:00:00'],
            ['id_demande' => 'd3', 'etudiant_id' => 'refuse', 'campagne_id' => 'k2', 'numero_demande' => 'N-3', 'num_table_bac' => 'T-77', 'etat_dossier' => 'soumis', 'created_at' => '2026-09-02 08:00:00'],
        ]);
        DB::table(ResultatsAdmission::TABLE)->insert([
            ['id' => 'r1', 'demande_id' => 'd1', 'volet' => 'admission', 'resultat' => ResultatsAdmission::NON_RECEVABLE, 'publie_at' => '2025-10-01 10:00:00'],
            ['id' => 'r2', 'demande_id' => 'd2', 'volet' => 'admission', 'resultat' => ResultatsAdmission::ADMIS, 'publie_at' => '2026-10-01 10:00:00'],
            ['id' => 'r3', 'demande_id' => 'd3', 'volet' => 'admission', 'resultat' => ResultatsAdmission::NON_RECEVABLE, 'publie_at' => '2026-10-01 10:00:00'],
        ]);
        DB::table('dossier_transitions')->insert([
            ['id' => '1', 'demande_id' => 'd1', 'nouvel_etat' => 'refuse', 'acteur_type' => 'systeme', 'motif' => 'Moyenne insuffisante.', 'created_at' => '2025-10-01 10:00:00'],
        ]);
        DB::table('assignation_chambres')->insert([
            ['id_assignation' => 'a1', 'etudiant_id' => 'resident', 'chambre_id' => 'ch1', 'campagne_id' => 'k2', 'statut' => 'confirmee', 'date_assignation' => '2026-10-05 08:00:00', 'date_fin' => null],
            ['id_assignation' => 'a2', 'etudiant_id' => 'ancien', 'chambre_id' => 'ch1', 'campagne_id' => 'k1', 'statut' => 'annulee', 'date_assignation' => '2025-10-05 08:00:00', 'date_fin' => '2026-07-01 08:00:00'],
        ]);
    }

    /** Agent (rôle 2) ayant exactement ces permissions. */
    private function agent(array $permissions): User
    {
        $agent = new class($permissions) extends User
        {
            public function __construct(private array $accordees = [])
            {
                parent::__construct(['id_user' => 'agent', 'role_id' => 2]);
            }

            public function hasPermission(string $permission): bool
            {
                return in_array($permission, $this->accordees, true);
            }
        };
        $this->actingAs($agent, 'admin');

        return $agent;
    }

    /** Props Inertia de la liste (`$id` null) ou du dossier d'un étudiant. */
    private function page(User $agent, ?string $id = null, array $query = []): array
    {
        $request = Request::create('/admin/gestion-hebergement/vie-residentielle/vie-etudiante', 'GET', $query);
        $request->headers->set('X-Inertia', 'true');
        $request->setUserResolver(fn () => $agent);
        $this->app->instance('request', $request);
        $controller = app(VieEtudianteController::class);
        $reponse = $id === null ? $controller->index($request) : $controller->show($request, $id, app(DossierEtudiant::class));
        $page = $reponse->toResponse($request)->getData(true);
        $this->assertSame('Admin/Hebergement/VieEtudiante/'.($id === null ? 'Index' : 'Show'), $page['component']);

        return $page['props'];
    }

    public function test_access_requires_residents_or_admission_history(): void
    {
        $access = app(AdminAccess::class);
        foreach (['index' => [], 'export' => ['hebergement.vie-residentielle.export'], 'show' => [], 'pdf' => ['hebergement.vie-residentielle.export']] as $action => $exporter) {
            $route = 'admin.hebergement.vie_residentielle.etudiants.'.$action;
            $this->assertTrue($access->allows($this->agent(['hebergement.residents.view', ...$exporter]), $route));
            $this->assertTrue($access->allows($this->agent(['hebergement.admissions.history', ...$exporter]), $route));
            if ($exporter) {
                $this->assertFalse($access->allows($this->agent(['hebergement.residents.view', 'hebergement.admissions.history']), $route));
                $this->assertFalse($access->allows($this->agent($exporter), $route));
            }
            $this->assertFalse($access->allows($this->agent(['hebergement.paiements.view', 'hebergement.vie-residentielle.view']), $route));
        }
    }

    public function test_list_contains_every_student_and_filters_by_situation(): void
    {
        $agent = $this->agent(['hebergement.admissions.history']);

        $props = $this->page($agent);
        $this->assertSame(['' => 3, 'resident' => 1, 'ancien' => 1, 'jamais_loge' => 1], $props['compteurs']);
        $this->assertEqualsCanonicalizing(['resident', 'ancien', 'refuse'], array_column($props['etudiants']['data'], 'id'));
        foreach (['resident', 'ancien'] as $situation) {
            $this->assertSame([$situation], array_column($this->page($agent, null, ['situation' => $situation])['etudiants']['data'], 'id'));
        }

        // Étudiant jamais logé : identifié par son numéro de table au bac, retrouvé par ce numéro.
        $ligne = $this->page($agent, null, ['situation' => 'jamais_loge', 'recherche' => 'T-77'])['etudiants']['data'][0];
        $this->assertSame(['refuse', 'T-77', 1, 1], [$ligne['id'], $ligne['identifiant'], $ligne['nombre_demandes'], $ligne['numero']]);
        $this->assertSame('Irrecevable', $ligne['derniere_demande']['statut']['libelle']);
    }

    public function test_list_filters_by_status_of_the_last_request(): void
    {
        // Demande récente sans résultat ; étudiant sans aucune demande : « ancien ».
        DB::table('etudiants')->insert(['id_etudiant' => 'recent', 'name' => 'BAMBA Ali', 'nom' => 'BAMBA', 'prenoms' => 'Ali', 'statut_inscription' => 'demande']);
        DB::table('demande')->insert(['id_demande' => 'd9', 'etudiant_id' => 'recent', 'campagne_id' => 'k2', 'etat_dossier' => 'soumis', 'created_at' => '2026-09-03 08:00:00']);
        $agent = $this->agent(['hebergement.admissions.history']);
        $ids = fn (array $query) => array_column($this->page($agent, null, $query)['etudiants']['data'], 'id');

        $this->assertSame(['recevable', 'irrecevable', 'refusee'], array_column($this->page($agent)['statuts'], 'value'));
        foreach (['recevable' => ['resident'], 'irrecevable' => ['refuse'], 'refusee' => []] as $statut => $attendus) {
            $this->assertSame($attendus, $ids(['statut' => $statut]), $statut);
        }
        $props = $this->page($agent, null, ['statut' => 'irrecevable', 'situation' => 'jamais_loge']);
        $this->assertSame(['' => 1, 'resident' => 0, 'ancien' => 0, 'jamais_loge' => 1], $props['compteurs']);
        $this->assertNull($props['exports']);
        $props = $this->page($this->agent(['hebergement.admissions.history', 'hebergement.vie-residentielle.export']), null, ['statut' => 'irrecevable', 'situation' => 'jamais_loge']);
        $this->assertStringContainsString('/export/pdf?situation=jamais_loge&statut=irrecevable', $props['exports']['pdf']);
        $this->assertNull($this->page($agent, null, ['statut' => 'refusee'])['exports']);

        DB::table(ResultatsAdmission::TABLE)->insert(['id' => 'r9', 'demande_id' => 'd9', 'resultat' => ResultatsAdmission::RECEVABLE_NON_ADMIS]);
        $this->assertSame(['recent', 'resident'], collect($ids(['statut' => 'recevable']))->sort()->values()->all());

        // Refus : « Refusée » s'il vient d'un agent, même après publication ; « Irrecevable » s'il est automatique.
        DB::table('demande')->whereIn('id_demande', ['d3', 'd9'])->update(['etat_dossier' => 'refuse']);
        DB::table('dossier_transitions')->insert([
            ['id' => '2', 'demande_id' => 'd3', 'nouvel_etat' => 'refuse', 'acteur_type' => 'admin'],
            ['id' => '3', 'demande_id' => 'd9', 'nouvel_etat' => 'refuse', 'acteur_type' => 'admin'],
            ['id' => '4', 'demande_id' => 'd9', 'nouvel_etat' => 'soumis', 'acteur_type' => 'admin'],
            ['id' => '5', 'demande_id' => 'd9', 'nouvel_etat' => 'refuse', 'acteur_type' => 'systeme'],
        ]);
        $this->assertSame([['refuse'], ['recent']], [$ids(['statut' => 'refusee']), $ids(['statut' => 'irrecevable'])]);
        $this->assertSame('Refusée', $this->page($agent, null, ['statut' => 'refusee'])['etudiants']['data'][0]['derniere_demande']['statut']['libelle']);

        // Sans l'historique des admissions : ni liste des statuts, ni filtre.
        $props = $this->page($this->agent(['hebergement.residents.view']), null, ['statut' => 'irrecevable']);
        $this->assertSame([[], '', 4], [$props['statuts'], $props['filters']['statut'], $props['etudiants']['total']]);
    }

    public function test_export_follows_the_filters_and_the_rights_of_the_list(): void
    {
        $exporter = function (User $agent, string $format, array $query = []) {
            $request = Request::create('/', 'GET', $query);
            $request->setUserResolver(fn () => $agent);

            return app(VieEtudianteController::class)->export($request, $format);
        };
        $lire = fn ($reponse) => \App\Support\SimpleXlsx::read(new \Illuminate\Http\UploadedFile($reponse->getFile()->getPathname(), 'liste.xlsx', null, null, true));
        $agent = $this->agent(['hebergement.admissions.history']);

        $lignes = $lire($exporter($agent, 'excel'));
        $this->assertSame(['KONE', 'TRAORE', 'YAO'], array_column($lignes, 'Nom'));
        $this->assertSame(['Recevable', 'Irrecevable', 'Aucune demande'], array_column($lignes, 'Statut de la dernière demande'));
        $this->assertSame(['Résident', 'Jamais logé', 'Ancien résident'], array_column($lignes, 'Situation'));
        $this->assertSame(['TRAORE'], array_column($lire($exporter($agent, 'excel', ['statut' => 'irrecevable'])), 'Nom'));

        $pdf = $exporter($agent, 'pdf', ['situation' => 'resident']);
        $this->assertStringStartsWith('%PDF', $pdf->getContent());

        $vide = $exporter($agent, 'pdf', ['statut' => 'refusee']);
        $this->assertStringContainsString('statut=refusee', $vide->getTargetUrl());

        $lignes = $lire($exporter($this->agent(['hebergement.residents.view']), 'excel'));
        $this->assertSame(['N°', 'Nom', 'Prénoms', 'Matricule', 'Situation'], array_keys($lignes[0]));

        // « export » n'est pas pris pour un identifiant d'étudiant.
        $route = app('router')->getRoutes()->match(Request::create(route('admin.hebergement.vie_residentielle.etudiants.export', 'pdf')));
        $this->assertSame('admin.hebergement.vie_residentielle.etudiants.export', $route->getName());
    }

    public function test_rows_are_numbered_across_pages(): void
    {
        foreach (range(1, 9) as $i) {
            DB::table('etudiants')->insert(['id_etudiant' => 'e'.$i, 'name' => 'ETU '.$i, 'created_at' => '2020-01-0'.$i.' 08:00:00']);
        }
        $agent = $this->agent(['hebergement.residents.view']);

        $this->assertSame(range(1, 10), array_column($this->page($agent)['etudiants']['data'], 'numero'));
        $this->assertSame([11, 12], array_column($this->page($agent, null, ['page' => 2])['etudiants']['data'], 'numero'));
    }

    public function test_conduct_column_requires_the_discipline_right(): void
    {
        DB::table('sanctions')->insert([
            ['id_sanction' => 's1', 'numero_sanction' => 'SAN-1', 'scope_type' => 'etudiant', 'etudiant_id' => 'resident', 'type' => 'avertissement', 'points_retires' => 4, 'statut' => 'active', 'motif' => 'Bruit', 'date_decision' => '2026-11-01'],
            ['id_sanction' => 's2', 'numero_sanction' => 'SAN-2', 'scope_type' => 'etudiant', 'etudiant_id' => 'resident', 'type' => 'avertissement', 'points_retires' => 3, 'statut' => 'annulee', 'motif' => 'Erreur', 'date_decision' => '2026-11-02'],
        ]);
        $initiale = app(\App\Http\Services\CatalogueSanctions::class)->noteInitiale();

        $props = $this->page($this->agent(['hebergement.residents.view']));
        $this->assertFalse($props['conduite']);
        $this->assertSame([null, null, null], array_column($props['etudiants']['data'], 'conduite'));

        $props = $this->page($this->agent(['hebergement.residents.view', 'hebergement.discipline.view']), null, ['situation' => 'resident']);
        $this->assertTrue($props['conduite']);
        // Une sanction annulée restitue ses points.
        $this->assertSame(\App\Http\Services\CatalogueSanctions::formatPoints($initiale - 4).'/'.\App\Http\Services\CatalogueSanctions::formatPoints($initiale),
            $props['etudiants']['data'][0]['conduite']['libelle']);
        $this->assertSame(app(\App\Http\Services\NoteConduite::class)->note('resident'), app(\App\Http\Services\NoteConduite::class)->notes(['resident'])['resident']);
    }

    public function test_account_suspension_blocks_the_student_login(): void
    {
        DB::table('etudiants')->update(['statut' => 1]);
        $access = app(AdminAccess::class);
        $route = 'admin.hebergement.vie_residentielle.etudiants.compte';
        $this->assertFalse($access->allows($this->agent(['hebergement.residents.view', 'hebergement.residents.update']), $route));
        $this->assertNull($this->page($this->agent(['hebergement.residents.view']))['etudiants']['data'][0]['compte_url']);

        $agent = $this->agent(['hebergement.residents.view', 'hebergement.vie-residentielle.suspendre']);
        $this->assertTrue($access->allows($agent, $route));
        $basculer = function (bool $suspendu) use ($agent) {
            $request = Request::create('/', 'PATCH', ['suspendu' => $suspendu]);
            $request->setUserResolver(fn () => $agent);
            $this->app->instance('request', $request);

            return app(VieEtudianteController::class)->compte($request, 'resident');
        };

        $basculer(true);
        $this->assertSame('0', (string) DB::table('etudiants')->where('id_etudiant', 'resident')->value('statut'));
        $ligne = collect($this->page($agent)['etudiants']['data'])->firstWhere('id', 'resident');
        $this->assertTrue($ligne['compte_suspendu']);
        $this->assertStringEndsWith('/vie-etudiante/resident/compte', $ligne['compte_url']);
        $this->assertSame('Le compte de KONE Awa est déjà suspendu.', $basculer(true)->getSession()?->get('error') ?? session('error'));

        // Session ouverte : fermée à la requête suivante de l'espace étudiant.
        $etudiant = \App\Models\Etudiant::findOrFail('resident');
        $this->actingAs($etudiant, 'etudiant');
        $reponse = (new \App\Http\Middleware\RedirectIfNotEtudiant)->handle(tap(Request::create('/etudiant/dashboard'))->setLaravelSession(app('session.store')), fn () => response('ok'));
        $this->assertSame(302, $reponse->getStatusCode());
        $this->assertFalse(\Illuminate\Support\Facades\Auth::guard('etudiant')->check());

        $this->assertNull($ligne['motif_suspension']);

        // Suspension automatique : motif affiché, effacé quand un agent réactive le compte.
        (require database_path('migrations/2026_12_30_000001_add_motif_suspension_to_etudiants.php'))->up();
        DB::table('etudiants')->where('id_etudiant', 'resident')->update(['motif_suspension' => 'caution_remboursee']);
        $this->assertSame('Caution remboursée', collect($this->page($agent)['etudiants']['data'])->firstWhere('id', 'resident')['motif_suspension']);

        $basculer(false);
        $this->assertSame('1', (string) DB::table('etudiants')->where('id_etudiant', 'resident')->value('statut'));
        $this->assertNull(DB::table('etudiants')->where('id_etudiant', 'resident')->value('motif_suspension'));
        $this->actingAs(\App\Models\Etudiant::findOrFail('resident'), 'etudiant');
        $reponse = (new \App\Http\Middleware\RedirectIfNotEtudiant)->handle(tap(Request::create('/etudiant/dashboard'))->setLaravelSession(app('session.store')), fn () => response('ok'));
        $this->assertSame('ok', $reponse->getContent());
    }

    public function test_search_ignores_fields_the_agent_cannot_consult(): void
    {
        $residents = $this->agent(['hebergement.residents.view']);
        $this->assertSame(['resident'], array_column($this->page($residents, null, ['recherche' => 'awa kone'])['etudiants']['data'], 'id'));
        $this->assertSame([], $this->page($residents, null, ['recherche' => '0700000001'])['etudiants']['data']);
        $this->assertSame([], $this->page($residents, null, ['recherche' => 'N-2'])['etudiants']['data']);
        $this->assertNull($this->page($residents, null, ['recherche' => 'awa'])['etudiants']['data'][0]['derniere_demande']);
    }

    public function test_file_keeps_every_request_since_the_first_one(): void
    {
        $props = $this->page($this->agent(['hebergement.admissions.history']), 'resident');

        [$derniere, $premiere] = $props['blocs']['demandes'];
        $this->assertSame(['N-2', 'Recevable', '2026-2027'], [$derniere['numero'], $derniere['statut']['libelle'], $derniere['campagne']]);
        $this->assertSame(['N-1', 'Irrecevable', '2025-2026'], [$premiere['numero'], $premiere['statut']['libelle'], $premiere['campagne']]);
        // La fiche contient l'identité et les pièces : l'historique seul ne suffit pas.
        $this->assertNull($derniere['fiche']);
    }

    public function test_request_status_shows_derogation_and_links_the_sheet(): void
    {
        DB::table('admission_derogations')->insert(['id' => 'x1', 'demande_id' => 'd3', 'status' => 'approved']);
        DB::table('demande')->insert(['id_demande' => 'd4', 'etudiant_id' => 'refuse', 'campagne_id' => 'k1', 'numero_demande' => 'N-4', 'etat_dossier' => 'annule', 'created_at' => '2025-09-02 08:00:00']);
        $this->actingAs($agent = new User(['id_user' => 'agent', 'role_id' => 1]), 'admin');

        $demandes = app(DossierEtudiant::class);
        $lignes = (fn () => $this->demandes(\App\Models\Etudiant::findOrFail('refuse'), $agent, fn (string $route, $parametres) => route($route, $parametres)))->call($demandes);

        $this->assertSame([['N-3', 'Dérogée'], ['N-4', null]], array_map(fn ($ligne) => [$ligne['numero'], $ligne['statut']['libelle'] ?? null], $lignes));
        $this->assertStringEndsWith('/demandes/d3/fiche', $lignes[0]['fiche']);
    }

    /** Les tables des blocs refusés (paiements, absences…) n'existent pas ici : les lire ferait échouer la page. */
    public function test_each_block_requires_its_own_permission(): void
    {
        $props = $this->page($this->agent(['hebergement.residents.view']), 'resident');

        $this->assertSame(['sejours'], array_keys(array_filter($props['blocs'], fn ($bloc) => $bloc !== null)));
        $this->assertFalse($props['sanction_active']);
        $this->assertSame(['En cours', 'A-12'], [$props['blocs']['sejours'][0]['statut']['libelle'], $props['blocs']['sejours'][0]['logement']['chambre']]);
    }

    /** Le PDF reprend les blocs consultables de la page, et seulement ceux-là. */
    public function test_pdf_prints_only_the_blocks_the_agent_can_consult(): void
    {
        $etudiant = \App\Models\Etudiant::findOrFail('resident');
        $donnees = app(DossierEtudiantPdf::class)->donnees($etudiant, $this->agent(['hebergement.residents.view']));
        $this->assertSame(['sejours'], array_keys($donnees['sections']));
        $this->assertSame(['Séjours' => 1], $donnees['indicateurs']);

        $agent = $this->agent(['hebergement.residents.view', 'hebergement.admissions.history', 'hebergement.discipline.view']);
        $donnees = app(DossierEtudiantPdf::class)->donnees($etudiant, $agent);
        $this->assertSame(['demandes', 'sejours', 'discipline'], array_keys($donnees['sections']));
        $html = view('pdf.dossier-etudiant', $donnees)->render();
        foreach (['KONE Awa', 'Matricule M001', 'N-1', 'Irrecevable', 'Cité Bondoukou &gt; Bâtiment A &gt; Chambre A-12', 'Aucune sanction.'] as $attendu) {
            $this->assertStringContainsString($attendu, $html);
        }

        $request = Request::create('/');
        $request->setUserResolver(fn () => $agent);
        $reponse = app(VieEtudianteController::class)->pdf($request, 'resident', app(DossierEtudiantPdf::class));
        $this->assertStringStartsWith('%PDF', $reponse->getContent());
        $this->assertStringContainsString('dossier-etudiant-m001.pdf', $reponse->headers->get('Content-Disposition'));
    }

    /** Séjour terminé : loyers facturés et mois payés d'avance restent au dossier, sans double compte. */
    public function test_rents_of_a_former_stay_include_billed_and_prepaid_months(): void
    {
        foreach ([
            'loyers' => ['id_loyer', 'etudiant_id', 'assignation_id', 'annee_universitaire', 'statut', 'date_dernier_paiement'],
            'paiements' => ['id_paiement', 'resident_id', 'contrat_id', 'loyer_id', 'type_paiement', 'statut_paiement', 'mois', 'date_paiement'],
        ] as $table => $colonnes) {
            Schema::create($table, function (Blueprint $t) use ($colonnes) {
                $t->string(array_shift($colonnes))->primary();
                foreach ($colonnes as $colonne) {
                    $t->string($colonne)->nullable();
                }
                foreach (['mois_facturation', 'annee_facturation'] as $colonne) {
                    $t->integer($colonne)->nullable();
                }
                foreach (['montant', 'montant_total', 'total_paye', 'solde_restant'] as $colonne) {
                    $t->decimal($colonne, 12, 2)->default(0);
                }
                $t->date('date_limit_paiement')->nullable();
                $t->timestamps();
                $t->softDeletes();
            });
        }
        $loyer = ['etudiant_id' => 'ancien', 'assignation_id' => 'a2', 'annee_facturation' => 2025, 'montant_total' => 8000, 'statut' => 'en_retard', 'created_at' => now()];
        DB::table('loyers')->insert([
            $loyer + ['id_loyer' => 'l11', 'mois_facturation' => 11, 'solde_restant' => 8000, 'date_limit_paiement' => '2025-11-10'],
            $loyer + ['id_loyer' => 'l12', 'mois_facturation' => 12, 'solde_restant' => 3000, 'date_limit_paiement' => '2025-12-10'],
        ]);
        DB::table('paiements')->insert(['id_paiement' => 'p1', 'resident_id' => 'ancien', 'contrat_id' => 'a2', 'type_paiement' => 'avance', 'statut_paiement' => 'valide',
            'mois' => json_encode(['10-2025', '11-2025']), 'montant' => 16000, 'date_paiement' => '2025-10-05 08:00:00', 'created_at' => now()]);

        // Avance versée avant l'attribution, sans contrat ni loyer : campagne de la demande déposée avant le paiement.
        DB::table('demande')->insert([
            ['id_demande' => 'd5', 'etudiant_id' => 'ancien', 'campagne_id' => 'k1', 'created_at' => '2025-09-01 08:00:00'],
            ['id_demande' => 'd6', 'etudiant_id' => 'ancien', 'campagne_id' => 'k2', 'created_at' => '2026-09-01 08:00:00'],
        ]);
        DB::table('paiements')->insert(['id_paiement' => 'p0', 'resident_id' => 'ancien', 'type_paiement' => 'avance', 'statut_paiement' => 'valide',
            'mois' => json_encode(['09-2025']), 'montant' => 8000, 'date_paiement' => '2025-09-10 08:00:00', 'created_at' => '2025-09-10 08:00:00']);

        $mois = app(\App\Services\EtudiantPaiements::class)->loyersDuDossier('ancien');

        $this->assertSame([
            ['Décembre 2025', 3000.0, false, true], ['Novembre 2025', 0.0, true, false], ['Octobre 2025', 0.0, true, false],
            ['Septembre 2025', 0.0, true, false],
        ], array_map(fn ($m) => [$m['periode'], $m['reste'], $m['avance'], $m['en_retard']], $mois));
        $this->assertSame(['2025-2026', 8000.0], [$mois[2]['campagne'], $mois[2]['montant']]);
        $this->assertSame('2025-2026', $mois[3]['campagne']);

        // Une seule liste : reste dû du mois impayé, puis paiements encaissés et loyer soldé sans paiement ; l'échec n'y est pas.
        DB::table('loyers')->insert(['id_loyer' => 'l08', 'mois_facturation' => 8, 'solde_restant' => 0, 'statut' => 'paye', 'date_dernier_paiement' => '2025-08-05'] + $loyer);
        DB::table('paiements')->insert(['id_paiement' => 'p2', 'resident_id' => 'ancien', 'loyer_id' => 'l12', 'type_paiement' => 'loyer', 'statut_paiement' => 'echoue',
            'montant' => 3000, 'date_paiement' => '2025-12-05 08:00:00', 'created_at' => now()]);
        $loyers = (fn () => $this->loyers('ancien', fn () => null))->call(app(DossierEtudiant::class));
        $this->assertSame([
            ['mois-l12', false, '2025-12-10', 3000.0], ['p1', true, '2025-10-05', 16000.0], ['p0', true, '2025-09-10', 8000.0], ['mois-l08', true, '2025-08-05', 8000.0],
        ], array_map(fn ($l) => [$l['id'], $l['paye'], $l['date'], $l['montant']], $loyers['lignes']));
        $this->assertSame([3000.0, 24000.0], [$loyers['reste'], $loyers['encaisse']]);
    }

    /** Caution et avance payées avant l'attribution n'ont pas de cité : elles restent au dossier quand une cité est choisie. */
    public function test_payments_without_cite_stay_in_the_file_when_a_cite_is_selected(): void
    {
        foreach ([
            'loyers' => ['id_loyer', 'etudiant_id', 'assignation_id', 'chambre_id', 'cite_id', 'statut', 'mois_facturation', 'annee_facturation', 'solde_restant'],
            'paiements' => ['id_paiement', 'numero_paiement', 'resident_id', 'contrat_id', 'loyer_id', 'chambre_id', 'cite_id', 'type_paiement', 'statut_paiement',
                'methode_paiement', 'mois', 'date_paiement'],
        ] as $table => $colonnes) {
            Schema::create($table, function (Blueprint $t) use ($colonnes) {
                $t->string(array_shift($colonnes))->primary();
                foreach ($colonnes as $colonne) {
                    $t->string($colonne)->nullable();
                }
                $t->decimal('montant', 12, 2)->default(0);
                $t->timestamps();
                $t->softDeletes();
            });
        }
        Schema::create('residence_campagne', function (Blueprint $t) {
            $t->string('campagne_id')->nullable();
            $t->string('cite_id')->nullable();
        });
        foreach ([
            ['pc', 'ancien', 'caution', 'valide', 24000, '2025-09-10', null],
            ['pa', 'ancien', 'avance', 'valide', 16000, '2025-09-10', null],
            ['pr', 'ancien', 'caution', 'rembourse', 20000, '2026-07-05', 'c1'],
            ['pb', 'ancien', 'loyer', 'valide', 8000, '2025-12-05', 'c2'],
            ['px', 'refuse', 'caution', 'valide', 24000, '2025-09-11', null],
        ] as [$id, $etudiant, $type, $statut, $montant, $date, $cite]) {
            DB::table('paiements')->insert(['id_paiement' => $id, 'numero_paiement' => strtoupper($id), 'resident_id' => $etudiant, 'type_paiement' => $type,
                'statut_paiement' => $statut, 'montant' => $montant, 'date_paiement' => $date.' 08:00:00', 'cite_id' => $cite, 'methode_paiement' => 'especes', 'created_at' => $date]);
        }
        $lire = function (array $affichees, array $autorisees): array {
            $this->app->instance(\App\Services\AccesCitesAdministrateur::class, new class($affichees, $autorisees) extends \App\Services\AccesCitesAdministrateur
            {
                public function __construct(private array $affichees, private array $autorisees) {}

                public function cites(): array
                {
                    return $this->affichees;
                }

                public function citesAutorisees(): array
                {
                    return $this->autorisees;
                }
            });
            $agent = $this->agent([]);

            return (fn () => [$this->loyers('ancien', fn () => null), $this->caution('ancien', $agent, fn () => null)])->call(app(DossierEtudiant::class));
        };

        // Compte sans restriction, cité c1 choisie dans la barre du haut : tous les paiements de l'étudiant.
        [$loyers, $caution] = $lire(['c1'], []);
        // Caution et avance du même jour : la caution, premier paiement, est la dernière ligne.
        $this->assertSame(['pr', 'pb', 'pa', 'pc'], array_column($loyers['lignes'], 'id'));
        $this->assertSame([24000.0, 20000.0, 4000.0], [$caution['versee'], $caution['remboursee'], $caution['detenue']]);

        // Compte limité à c1 : ses paiements d'avant l'attribution, mais pas celui d'une cité interdite.
        [$loyers] = $lire(['c1'], ['c1']);
        $this->assertEqualsCanonicalizing(['pr', 'pc', 'pa'], array_column($loyers['lignes'], 'id'));
        // Paiement sans cité d'un étudiant hors des cités du compte : toujours refusé.
        $this->assertNull(\App\Models\Paiement::toutesCitesAutorisees()->find('px'));
    }

    /** L'attribution ne garde que la dernière chambre : les précédentes viennent des changements exécutés, des deux côtés. */
    public function test_stay_lists_first_and_second_rooms_after_a_room_change(): void
    {
        DB::table('chambre')->insert([
            ['id_chambre' => 'ch2', 'cite_id' => 'c1', 'batiment_id' => 'b1', 'numero_chambre' => 'A-13'],
            ['id_chambre' => 'ch3', 'cite_id' => 'c1', 'batiment_id' => 'b1', 'numero_chambre' => 'A-14'],
        ]);
        $changement = fn (string $id, array $data) => DB::table('reaffectations')->insert($data + [
            'id_reaffectation' => $id, 'numero' => $id, 'type' => 'reaffectation', 'motif' => 'sante', 'statut' => 'validee', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $changement('R1', ['etudiant_id' => 'resident', 'assignation_id' => 'a1', 'chambre_origine_id' => 'ch2', 'chambre_destination_id' => 'ch3', 'execute_at' => '2026-10-20 10:00:00']);
        $changement('P1', ['type' => 'permutation', 'etudiant_id' => 'ancien', 'assignation_id' => 'a2', 'chambre_origine_id' => 'ch1', 'chambre_destination_id' => 'ch3',
            'etudiant_tiers_id' => 'resident', 'assignation_tiers_id' => 'a1', 'chambre_tiers_id' => 'ch3', 'execute_at' => '2026-11-20 10:00:00']);
        $changement('R2', ['etudiant_id' => 'resident', 'assignation_id' => 'a1', 'chambre_origine_id' => 'ch1', 'statut' => 'rejetee', 'execute_at' => null]);

        $agent = $this->agent(['hebergement.residents.view']);
        $chambres = fn (string $etudiant) => array_map(fn ($c) => [$c['logement']['chambre'], $c['changement'], $c['date']],
            $this->page($agent, $etudiant)['blocs']['sejours'][0]['chambres']);

        $this->assertSame([['A-13', null, null], ['A-14', 'Réaffectation', '2026-10-20'], ['A-12', 'Permutation', '2026-11-20']], $chambres('resident'));
        $this->assertSame([['A-12', null, null], ['A-14', 'Permutation', '2026-11-20']], $chambres('ancien'));
    }

    public function test_discipline_includes_collective_sanctions_of_his_stay_and_never_reveals_a_declarant(): void
    {
        $sanction = fn (string $id, array $data) => DB::table('sanctions')->insert($data + [
            'id_sanction' => $id, 'numero_sanction' => $id, 'etudiant_id' => null, 'cite_id' => 'c1', 'type' => 'avertissement', 'scope_type' => 'etudiant',
            'faits_reproches' => 'Faits', 'motif' => 'Bruit', 'date_decision' => '2026-11-01', 'date_debut' => '2026-11-01', 'statut' => 'active', 'created_by' => 'agent', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $sanction('S-PERSO', ['etudiant_id' => 'resident']);
        $sanction('S-CITE', ['scope_type' => 'cite']);
        $sanction('S-AVANT', ['scope_type' => 'cite', 'date_decision' => '2026-01-10', 'date_debut' => '2026-01-10']);
        $rapport = fn (string $id, array $data) => DB::table('disciplinary_reports')->insert($data + [
            'id_rapport' => $id, 'numero_rapport' => $id, 'cite_id' => 'c1', 'batiment_id' => 'b1', 'chambre_id' => 'ch1', 'date_incident' => '2026-11-02 20:00:00', 'nature' => 'Tapage',
            'description' => 'Bruit', 'gravite' => 'faible', 'statut' => 'transmis', 'created_by' => 'agent', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $rapport('R-SUBI', ['etudiant_id' => 'resident', 'declarant_id' => 'ancien']);
        $rapport('R-SIGNALE', ['etudiant_id' => 'resident', 'declarant_id' => 'resident', 'date_incident' => '2026-11-01 20:00:00']);

        $props = $this->page($this->agent(['hebergement.residents.view', 'hebergement.discipline.view']), 'resident');
        $discipline = $props['blocs']['discipline'];

        $this->assertEqualsCanonicalizing([['S-PERSO', null], ['S-CITE', 'Toute la cité']], array_map(fn ($s) => [$s['numero'], $s['portee']], $discipline['sanctions']));
        $this->assertSame([['R-SUBI', false], ['R-SIGNALE', true]], array_map(fn ($i) => [$i['numero'], $i['declarant']], $discipline['incidents']));
        $this->assertStringNotContainsString('YAO', json_encode($props));
        $this->assertTrue($props['sanction_active']);
    }
}
