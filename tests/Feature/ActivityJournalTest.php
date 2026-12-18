<?php

namespace Tests\Feature;

use App\Http\Middleware\LogUserActivity;
use App\Models\ActivityLog;
use App\Models\Campagne;
use App\Models\User;
use App\Services\ActivityJournal;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** Enregistrement des opérations : description, élément concerné, champs modifiés, réussite ou échec. */
class ActivityJournalTest extends TestCase
{
    private const ROUTE = 'admin.hebergement.campagnes_admission.';

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');
        $configRepo = \Mockery::mock(\App\Repositories\Interfaces\ConfigAppRepositoryInterface::class);
        $configRepo->shouldReceive('getConfig')->andReturn(null);
        $this->app->instance(\App\Repositories\Interfaces\ConfigAppRepositoryInterface::class, $configRepo);

        // systemConfig() est mémorisée pour tout le processus : le journal est activé ici.
        $this->app->bind(LogUserActivity::class, fn () => new class extends LogUserActivity
        {
            protected function journalActif(): bool
            {
                return true;
            }
        });

        Schema::create('campagne', function (Blueprint $t) {
            $t->string('id_campagne')->primary();
            $t->string('libelle')->nullable();
            $t->date('date_echeance_demande')->nullable();
            $t->string('statut')->nullable();
            $t->string('created_by')->nullable();
            $t->string('updated_by')->nullable();
            $t->string('deleted_by')->nullable();
            $t->softDeletes();
            $t->timestamps();
        });
        (require base_path('database/migrations/2026_08_18_000001_create_activity_logs_table.php'))->up();
        (require base_path('database/migrations/2026_12_17_000004_add_description_and_success_to_activity_logs.php'))->up();

        DB::table('campagne')->insert(['id_campagne' => 'c1', 'libelle' => 'Admission 2026', 'statut' => 'active']);
        $this->actingAs(new User(['id_user' => 'agent', 'role_id' => 1, 'name' => 'Koffi']), 'admin');
    }

    public function test_une_modification_indique_l_element_et_les_champs_modifies(): void
    {
        $log = $this->executer('update_campagne', ['id' => 'c1'], function () {
            Campagne::findOrFail('c1')->update(['libelle' => 'Admission 2027', 'date_echeance_demande' => '2027-01-31']);

            return back()->with('success', 'ok');
        });

        $this->assertSame('update', $log->action);
        $this->assertSame('Modification d’une campagne : Admission 2026', $log->description);
        $this->assertSame(['libellé', 'date limite de dépôt'], $log->context['champs']);
        $this->assertTrue($log->success);
        $this->assertSame(['admin', 'agent', 'Koffi'], [$log->actor_type, $log->actor_id, $log->actor_name]);
    }

    public function test_un_element_supprime_garde_son_nom_et_un_element_cree_est_nomme(): void
    {
        $suppression = $this->executer('destroy_campagne', ['id' => 'c1'], function () {
            DB::table('campagne')->delete();

            return back();
        });
        $this->assertSame(['delete', 'Suppression d’une campagne : Admission 2026'], [$suppression->action, $suppression->description]);

        $creation = $this->executer('post_campagnes', [], function () {
            Campagne::create(['libelle' => 'Réadmission 2027']);

            return back();
        });
        $this->assertSame(['create', 'Création d’une campagne : Réadmission 2027'], [$creation->action, $creation->description]);
    }

    public function test_un_formulaire_refuse_par_redirection_est_un_echec(): void
    {
        // Validation : redirection 302 avec les erreurs en session.
        $validation = $this->executer('post_campagnes', [], fn () => throw ValidationException::withMessages(['libelle' => 'Le libellé est obligatoire.']), ['libelle' => 'Essai']);
        $this->assertSame(302, (int) $validation->status_code);
        $this->assertFalse($validation->success);
        $this->assertSame('Création d’une campagne : Essai', $validation->description);
        $this->assertSame('Le libellé est obligatoire.', $validation->context['erreur']);

        $refus = $this->executer('suspendre_campagne', ['id' => 'c1'], fn () => back()->with('error', 'Campagne déjà suspendue.'));
        $this->assertFalse($refus->success);
        $this->assertSame('Campagne déjà suspendue.', $refus->context['erreur']);

        // L'erreur de la requête précédente, encore en session, ne compte pas.
        $this->assertTrue($this->executer('reprendre_campagne', ['id' => 'c1'], fn () => back()->with('success', 'ok'))->success);
    }

    public function test_les_reponses_en_erreur_et_les_json_refuses_sont_des_echecs(): void
    {
        $interdit = $this->executer('destroy_campagne', ['id' => 'c1'], fn () => abort(403));
        $this->assertFalse($interdit->success);
        $this->assertSame(403, (int) $interdit->status_code);

        $json = $this->executer('update_campagne', ['id' => 'c1'], fn () => response()->json(['success' => false, 'message' => 'Dates invalides.']));
        $this->assertFalse($json->success);
        $this->assertSame('Dates invalides.', $json->context['erreur']);

        $this->assertTrue($this->executer('update_campagne', ['id' => 'c1'], fn () => response()->json(['success' => true]))->success);
    }

    public function test_les_anciennes_lignes_sont_decrites_sans_inventer_leur_resultat(): void
    {
        DB::table('activity_logs')->insert([
            'id' => 'ancienne', 'action' => 'create', 'method' => 'POST', 'route_name' => self::ROUTE.'decision_liste',
            'url' => 'http://crou.test/admin/gestion-hebergement/campagnes_admissions/demandes/d1/decision-liste',
            'status_code' => 302, 'context' => '{"route_parameters":[]}',
        ]);
        DB::table('activity_logs')->insert([
            'id' => 'campagne', 'action' => 'update', 'method' => 'PUT', 'route_name' => self::ROUTE.'update_campagne',
            'url' => 'http://crou.test/admin/gestion-hebergement/campagnes_admissions/campagnes/c1',
            'status_code' => 303, 'context' => null,
        ]);

        app(ActivityJournal::class)->completerAnciennesLignes();

        $decision = ActivityLog::find('ancienne');
        $this->assertSame(['update', 'Changement d’état d’une demande'], [$decision->action, $decision->description]);
        $this->assertNull($decision->success);
        $this->assertSame('Modification d’une campagne : Admission 2026', ActivityLog::find('campagne')->description);
    }

    /** Une route oubliée serait affichée avec un libellé générique : l'ajouter à config/activity_journal.php. */
    public function test_chaque_route_de_modification_a_un_libelle(): void
    {
        $oubliees = collect(Route::getRoutes()->getRoutes())
            ->filter(fn ($route) => array_intersect($route->methods(), ['POST', 'PUT', 'PATCH', 'DELETE'])
                && preg_match('/^(admin|etudiants?)\./', (string) $route->getName())
                && ! ActivityJournal::estDecrite($route->getName(), $route->uri()))
            ->map(fn ($route) => $route->getName())->unique()->values()->all();

        $this->assertSame([], $oubliees);

        foreach (config('activity_journal.routes') as $nom => [$action, $phrase, $objet]) {
            $this->assertContains($action, ['login', 'logout', 'create', 'update', 'delete', 'import', 'export', 'print', 'action'], $nom);
            $this->assertTrue(is_string($phrase) || isset($phrase['*']), $nom);
            $this->assertTrue($objet === null || str_starts_with($objet, '@') || config("activity_journal.objets.$objet") !== null, $nom);
        }
    }

    /** Une route d'export, de PDF ou d'impression oubliée ne serait pas enregistrée : l'ajouter à config/activity_journal.php. */
    public function test_chaque_export_ou_impression_a_un_libelle(): void
    {
        $oubliees = collect(Route::getRoutes()->getRoutes())
            ->filter(fn ($route) => in_array('GET', $route->methods(), true)
                && preg_match('/^(admin|etudiants)\./', (string) $route->getName())
                && preg_match('/(^|[._-])(export|pdf|print|fiche|recu|receipt|modele|template)([._-]|$)|\.pdf[A-Z]|\.quittances\./', (string) $route->getName())
                && ! ActivityJournal::estTelechargement($route->getName(), $route->uri()))
            ->map(fn ($route) => $route->getName())->unique()->values()->all();

        $this->assertSame([], $oubliees);
    }

    public function test_un_import_un_export_sont_enregistres_mais_pas_une_simple_consultation(): void
    {
        $this->assertSame('import', config('activity_journal.routes')['admin.parametrage.filiere.import'][0]);

        $export = $this->executer('liste_provisoire_export', ['volet' => 'admission', 'format' => 'excel'], fn () => response('fichier'));
        $this->assertSame(['export', 'GET', 'Export de la liste provisoire (admission)'], [$export->action, $export->method, $export->description]);
        $this->assertTrue($export->success);

        // Rien à exporter : redirection avec l'erreur en session.
        $refus = $this->executer('liste_provisoire_export', ['volet' => 'admission', 'format' => 'pdf'], fn () => throw ValidationException::withMessages(['export' => 'Aucune demande à exporter.']));
        $this->assertFalse($refus->success);
        $this->assertSame('Aucune demande à exporter.', $refus->context['erreur']);

        Route::get('essai-consultation', fn () => 'liste')
            ->middleware([\Illuminate\Session\Middleware\StartSession::class, LogUserActivity::class])
            ->name(self::ROUTE.'admission');
        ActivityLog::query()->delete();
        $this->get('/essai-consultation')->assertOk();
        $this->assertSame(0, ActivityLog::query()->count());
    }

    /** Passe une requête dans le vrai pipeline (session, exceptions) avec un contrôleur simulé, sous le nom de la route réelle. */
    private function executer(string $route, array $parametres, \Closure $controleur, array $donnees = []): ActivityLog
    {
        $reelle = Route::getRoutes()->getByName(self::ROUTE.$route);
        $methode = collect($reelle->methods())->first(fn ($m) => $m !== 'HEAD');
        $uri = 'essai-'.uniqid();

        Route::match([$methode], $uri.implode('', array_map(fn ($nom) => '/{'.$nom.'}', array_keys($parametres))), fn () => $controleur())
            ->middleware([\Illuminate\Session\Middleware\StartSession::class, LogUserActivity::class])
            ->name(self::ROUTE.$route);

        ActivityLog::query()->delete();
        $this->call($methode, '/'.$uri.'/'.implode('/', $parametres), $donnees);

        return ActivityLog::query()->sole();
    }
}
