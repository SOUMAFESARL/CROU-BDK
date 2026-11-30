<?php

namespace Tests\Feature;

use App\Http\Middleware\EnforceSystemSecurity;
use App\Http\Middleware\LogUserActivity;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class EtudiantLoginPageTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // La vue Inertia lit la configuration système (nom, logo…).
        Schema::create('config_app', function (Blueprint $table) {
            $table->string('config_id')->primary();
            $table->timestamps();
        });

        Schema::create('campagne', function (Blueprint $table) {
            $table->string('id_campagne')->primary();
            $table->string('statut')->nullable();
            $table->date('periode_debut')->nullable();
            $table->date('periode_fin')->nullable();
            $table->boolean('lien_demande_masque')->default(false);
            $table->dateTime('suspendue_at')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
    }

    private function loginPageProps(): array
    {
        $this->withoutVite();
        $this->withoutMiddleware([EnforceSystemSecurity::class, LogUserActivity::class]);

        $html = $this->get('/login')->assertOk()->getContent();
        preg_match('/data-page="([^"]+)"/', $html, $matches);

        return json_decode(html_entity_decode($matches[1] ?? ''), true)['props'] ?? [];
    }

    public function test_lien_de_demande_affiche_pendant_une_campagne_ouverte(): void
    {
        DB::table('campagne')->insert([
            'id_campagne' => 'c1',
            'statut' => 'active',
            'periode_debut' => today()->subDay()->toDateString(),
            'periode_fin' => today()->addDay()->toDateString(),
        ]);

        $this->assertSame(route('etudiant.register'), $this->loginPageProps()['registerUrl']);
    }

    public function test_lien_de_demande_masque_par_l_administration_pendant_la_periode(): void
    {
        DB::table('campagne')->insert([
            'id_campagne' => 'c1',
            'statut' => 'active',
            'periode_debut' => today()->subDay()->toDateString(),
            'periode_fin' => today()->addDay()->toDateString(),
            'lien_demande_masque' => true,
        ]);

        $this->assertNull($this->loginPageProps()['registerUrl']);
    }

    public function test_lien_de_demande_desactive_pendant_la_suspension_de_la_campagne(): void
    {
        DB::table('campagne')->insert([
            'id_campagne' => 'c1',
            'statut' => 'active',
            'periode_debut' => today()->subDay()->toDateString(),
            'periode_fin' => today()->addDay()->toDateString(),
            'suspendue_at' => now(),
        ]);

        $this->assertNull($this->loginPageProps()['registerUrl']);
    }

    public function test_lien_de_demande_masque_hors_periode_d_admission(): void
    {
        DB::table('campagne')->insert([
            'id_campagne' => 'c1',
            'statut' => 'active',
            'periode_debut' => today()->subMonth()->toDateString(),
            'periode_fin' => today()->subDay()->toDateString(),
        ]);

        $this->assertNull($this->loginPageProps()['registerUrl']);
    }

    public function test_etudiant_login_page_renders_inertia_component(): void
    {
        $this->withoutVite();
        $this->withoutMiddleware([EnforceSystemSecurity::class, LogUserActivity::class]);

        // Un middleware global reconstruit la réponse : assertInertia() n'y a pas accès, on lit donc data-page.
        $html = $this->get('/login')->assertOk()->getContent();
        preg_match('/data-page="([^"]+)"/', $html, $matches);
        $page = json_decode(html_entity_decode($matches[1] ?? ''), true);

        $this->assertSame('Etudiant/Auth/Login', $page['component'] ?? null);
        $this->assertSame(route('login.etudiant'), $page['props']['loginUrl']);
        $this->assertNull($page['props']['registerUrl']);
        $this->assertNotEmpty($page['props']['csrfToken']);
    }

    public function test_accueil_affiche_uniquement_l_espace_etudiant(): void
    {
        $this->withoutVite();
        $this->withoutMiddleware([EnforceSystemSecurity::class, LogUserActivity::class]);

        $html = $this->get('/')->assertOk()->getContent();
        preg_match('/data-page="([^"]+)"/', $html, $matches);
        $page = json_decode(html_entity_decode($matches[1] ?? ''), true);

        $this->assertSame('Etudiant/Auth/Accueil', $page['component'] ?? null);
        $this->assertSame(route('etudiant.login'), $page['props']['etudiantLoginUrl']);
        // Aucun accès à l'administration depuis l'accueil étudiant.
        $this->assertArrayNotHasKey('adminLoginUrl', $page['props']);
        $this->assertStringNotContainsString(route('admin.login'), json_encode($page['props'], JSON_UNESCAPED_SLASHES));
        // Hors période : les accès demande / résultats / réclamation ne sont pas proposés.
        $this->assertArrayHasKey('registerUrl', $page['props']);
        $this->assertNull($page['props']['registerUrl']);
        $this->assertNull($page['props']['resultatsUrl']);
        $this->assertNull($page['props']['reclamationUrl']);
    }

    public function test_accueil_propose_la_demande_pendant_une_campagne_ouverte(): void
    {
        DB::table('campagne')->insert([
            'id_campagne' => 'c1',
            'statut' => 'active',
            'periode_debut' => today()->subDay()->toDateString(),
            'periode_fin' => today()->addDay()->toDateString(),
        ]);

        $this->withoutVite();
        $this->withoutMiddleware([EnforceSystemSecurity::class, LogUserActivity::class]);

        $html = $this->get('/')->assertOk()->getContent();
        preg_match('/data-page="([^"]+)"/', $html, $matches);
        $props = json_decode(html_entity_decode($matches[1] ?? ''), true)['props'] ?? [];

        $this->assertSame(route('etudiant.register'), $props['registerUrl']);
    }

    public function test_admin_root_redirects_to_admin_login(): void
    {
        $this->withoutMiddleware([EnforceSystemSecurity::class, LogUserActivity::class]);

        $this->get('/admin')->assertRedirect(route('admin.login'));
    }
}
