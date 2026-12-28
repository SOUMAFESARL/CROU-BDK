<?php

namespace Tests\Feature;

use App\Http\Middleware\EnregistrerVisite;
use App\Models\User;
use App\Services\Frequentation;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Graphique de fréquentation du journal d'activité : visiteurs, personnes connectées, présence à l'instant. */
class FrequentationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:', 'cache.default' => 'array']);
        DB::purge('sqlite');
        (require base_path('database/migrations/2026_12_28_000006_create_visites_table.php'))->up();
        $this->travelTo('2026-12-28 10:15:00');
    }

    public function test_une_personne_est_comptee_une_fois_meme_apres_connexion_et_deconnexion(): void
    {
        $service = app(Frequentation::class);
        $navigateur = (string) Str::uuid();

        $service->enregistrer($navigateur, null);
        $this->travelTo('2026-12-28 11:05:00');
        $service->enregistrer($navigateur, 'student:e1');
        $service->enregistrer((string) Str::uuid(), 'student:e1'); // second appareil
        $service->enregistrer((string) Str::uuid(), 'admin:a1');
        $service->enregistrer((string) Str::uuid(), null);

        $resume = $this->resume();
        $this->assertSame([['2026-12-28 10', 1, 0], ['2026-12-28 11', 3, 2]], $resume['heures']);
        $this->assertSame([['2026-12-28', 3, 2]], $resume['jours']);
        $this->assertSame([3, 2], $resume['totaux']['24h']);
        $this->assertSame(['administration' => 1, 'etudiants' => 1], $resume['enLigne']);

        $service->deconnecter('admin:a1');
        $this->assertSame(['administration' => 0, 'etudiants' => 1], $this->resume()['enLigne']);

        // Retour à l'accueil après déconnexion : pas de nouveau visiteur.
        $service->enregistrer(DB::table('visites')->where('visiteur', 'admin:a1')->value('navigateur'), null);
        $this->assertSame([3, 2], $this->resume()['totaux']['24h']);

        $this->travel(6)->minutes();
        $this->assertSame(['administration' => 0, 'etudiants' => 0], $this->resume()['enLigne']);
    }

    public function test_un_habitue_compte_une_fois_dans_le_total_de_la_periode(): void
    {
        $service = app(Frequentation::class);
        $service->enregistrer((string) Str::uuid(), 'student:e1');
        $this->travel(1)->days();
        $service->enregistrer((string) Str::uuid(), 'student:e1');

        $resume = $this->resume();
        $this->assertCount(2, $resume['jours']);
        $this->assertSame([1, 1], $resume['totaux']['7']);
    }

    public function test_le_middleware_ignore_robots_et_erreurs(): void
    {
        $this->visiter(['HTTP_USER_AGENT' => 'Googlebot/2.1']);
        $this->visiter([], 404);
        $this->assertSame(0, DB::table('visites')->count());

        $this->visiter([]);
        $this->assertSame(1, DB::table('visites')->where('connecte', false)->count());

        Auth::guard('admin')->setUser((new User())->forceFill(['id_user' => 'agent', 'role_id' => 1]));
        $this->visiter([]);
        $this->assertSame(1, DB::table('visites')->where('visiteur', 'admin:agent')->where('connecte', true)->count());
    }

    public function test_la_personne_connectee_est_comptee_des_l_ouverture_de_la_page_puis_retiree_a_la_deconnexion(): void
    {
        Auth::guard('admin')->setUser((new User())->forceFill(['id_user' => 'agent', 'role_id' => 1]));
        $pendant = null;
        $this->visiter([], 200, function () use (&$pendant) {
            $pendant = $this->resume()['enLigne'];
        });
        $this->assertSame(['administration' => 1, 'etudiants' => 0], $pendant);

        $this->visiter([], 302, fn () => Auth::guard('admin')->forgetUser());
        $this->assertSame(['administration' => 0, 'etudiants' => 0], $this->resume()['enLigne']);
    }

    private function visiter(array $serveur, int $statut = 200, ?\Closure $page = null): void
    {
        $request = Request::create('/', 'GET', [], [], [], $serveur + ['HTTP_USER_AGENT' => 'Mozilla/5.0 Firefox/140']);
        $request->setLaravelSession($this->app['session']->driver('array'));
        $middleware = new class extends EnregistrerVisite
        {
            protected function journalActif(): bool
            {
                return true;
            }
        };
        $middleware->handle($request, function () use ($statut, $page) {
            $page?->__invoke();

            return new Response('', $statut);
        });
    }

    private function resume(): array
    {
        Cache::flush();

        return app(Frequentation::class)->resume();
    }
}
