<?php

namespace Tests\Feature;

use App\Http\Controllers\admin\CiteActiveController;
use App\Models\Cite;
use App\Models\User;
use App\Services\AccesCitesAdministrateur;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

/** Sélecteur de cité de la barre du haut (utilisateur qui voit au moins deux cités). */
class SelecteurCiteTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');
        Schema::create('cite', function (Blueprint $t) {
            $t->string('id_cite')->primary();
            $t->string('name');
            $t->string('campus_id')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('batiment', function (Blueprint $t) {
            $t->string('id_batiment')->primary();
            $t->string('cite_id');
            $t->string('name');
        });
        DB::table('cite')->insert([
            ['id_cite' => 'cite-a', 'name' => 'Cité A'],
            ['id_cite' => 'cite-b', 'name' => 'Cité B'],
            ['id_cite' => 'cite-c', 'name' => 'Cité C'],
        ]);
        DB::table('batiment')->insert([
            ['id_batiment' => 'bat-a', 'cite_id' => 'cite-a', 'name' => 'A1'],
            ['id_batiment' => 'bat-b', 'cite_id' => 'cite-b', 'name' => 'B1'],
            ['id_batiment' => 'bat-c', 'cite_id' => 'cite-c', 'name' => 'C1'],
        ]);
    }

    public function test_user_with_two_cites_can_show_one_or_all_of_them(): void
    {
        $user = $this->connecter(['cite-a', 'cite-b']);
        $acces = app(AccesCitesAdministrateur::class);

        $selecteur = $acces->selecteur($user);
        $this->assertSame(['cite-a', 'cite-b'], array_column($selecteur['cites'], 'id'));
        $this->assertNull($selecteur['active']);
        $this->assertEqualsCanonicalizing(['bat-a', 'bat-b'], $acces->table('batiment')->pluck('id_batiment')->all());

        $this->choisir('cite-b');
        $this->assertSame('cite-b', $acces->selecteur($user)['active']);
        $this->assertSame(['bat-b'], $acces->table('batiment')->pluck('id_batiment')->all());
        $this->assertSame(['cite-b'], Cite::pluck('id_cite')->all());
        // Le contrôle des modifications reste fondé sur les cités autorisées du compte.
        $this->assertSame(['cite-a', 'cite-b'], $acces->citesAutorisees());

        $this->choisir(null);
        $this->assertNull($acces->selecteur($user)['active']);
        $this->assertEqualsCanonicalizing(['bat-a', 'bat-b'], $acces->table('batiment')->pluck('id_batiment')->all());
    }

    public function test_cite_outside_user_access_is_rejected(): void
    {
        $this->connecter(['cite-a', 'cite-b']);

        try {
            $this->choisir('cite-c');
            $this->fail('Cité hors périmètre acceptée');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('cite_id', $e->errors());
        }
        $this->assertSame(['cite-a', 'cite-b'], app(AccesCitesAdministrateur::class)->cites());
    }

    public function test_user_with_a_single_cite_has_no_selector(): void
    {
        $user = $this->connecter(['cite-a']);

        $this->assertNull(app(AccesCitesAdministrateur::class)->selecteur($user));
        $this->expectException(HttpException::class);
        $this->choisir('cite-a');
    }

    public function test_global_user_can_narrow_to_one_cite(): void
    {
        $user = $this->connecter(null);
        $acces = app(AccesCitesAdministrateur::class);

        $this->assertCount(3, $acces->selecteur($user)['cites']);
        $this->assertSame([], $acces->cites());

        $this->choisir('cite-c');
        $this->assertSame(['cite-c'], $acces->cites());
        $this->assertSame(['bat-c'], $acces->table('batiment')->pluck('id_batiment')->all());
    }

    public function test_choice_of_another_user_in_session_is_ignored(): void
    {
        $this->connecter(['cite-a', 'cite-b']);
        $this->choisir('cite-a');

        $autre = $this->connecter(['cite-a', 'cite-b'], 'autre', request()->session());
        $this->assertNull(app(AccesCitesAdministrateur::class)->selecteur($autre)['active']);
        $this->assertSame(['cite-a', 'cite-b'], app(AccesCitesAdministrateur::class)->cites());
    }

    /** Utilisateur connecté sur une page admin ; $cites null = accès à toutes les cités. */
    private function connecter(?array $cites, string $id = 'agent', $session = null): User
    {
        $user = new User(['role_id' => $cites === null ? 1 : 2, 'cites_autorisees' => $cites]);
        $user->id_user = $id;
        $this->actingAs($user, 'admin');

        $request = Request::create('/admin/tableau', 'GET');
        $route = (new Route('GET', '/admin/tableau', fn () => null))->name('admin.dashboard.index');
        $route->bind($request);
        $request->setRouteResolver(fn () => $route);
        $request->setUserResolver(fn () => $user);
        $request->setLaravelSession($session ?? app('session.store'));
        $this->app->instance('request', $request);

        return $user;
    }

    private function choisir(?string $cite): void
    {
        $request = request();
        $post = Request::create('/admin/cite-active', 'POST', ['cite_id' => $cite]);
        $post->setUserResolver($request->getUserResolver());
        $post->setLaravelSession($request->session());
        app(CiteActiveController::class)->update($post, app(AccesCitesAdministrateur::class));
    }
}
