<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\DashboardAccess;
use App\Services\HousingDashboardRecap;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class RoleDashboardTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');
        Schema::create('roles', function (Blueprint $t) {
            $t->id();
            $t->string('name');
        });
        Schema::create('modules', function (Blueprint $t) {
            $t->id();
            $t->boolean('is_active');
            $t->unsignedBigInteger('parent_id')->nullable();
        });
        Schema::create('permissions', function (Blueprint $t) {
            $t->id();
            $t->string('slug');
            $t->integer('module_id');
        });
        Schema::create('role_permission', function (Blueprint $t) {
            $t->integer('role_id');
            $t->integer('permission_id');
            $t->timestamps();
        });
        DB::table('roles')->insert(['id' => 2, 'name' => 'Comptable']);
        DB::table('modules')->insert(['id' => 1, 'is_active' => true]);
        DB::table('permissions')->insert(['id' => 1, 'slug' => 'hebergement.paiements.view', 'module_id' => 1]);
        DB::table('role_permission')->insert(['role_id' => 2, 'permission_id' => 1]);
    }

    public function test_finance_role_only_receives_financial_indicators(): void
    {
        $access = app(DashboardAccess::class)->forUser(new User(['role_id' => 2]));
        $this->assertTrue($access['finance']);
        foreach (['students', 'housing', 'parc', 'admissions', 'maintenance'] as $key) {
            $this->assertFalse($access[$key]);
        }
        DB::table('modules')->update(['is_active' => false]);
        $this->assertFalse(app(DashboardAccess::class)->forUser(new User(['role_id' => 2]))['finance']);
    }

    public function test_administrator_keeps_global_dashboard_and_unassigned_user_has_no_access(): void
    {
        $admin = app(DashboardAccess::class)->forUser(new User(['role_id' => 1]));
        $empty = app(DashboardAccess::class)->forUser(new User);
        foreach (['students', 'housing', 'parc', 'admissions', 'finance', 'maintenance'] as $key) {
            $this->assertTrue($admin[$key]);
            $this->assertFalse($empty[$key]);
        }
    }

    public function test_unassigned_dashboard_does_not_query_business_tables(): void
    {
        $this->actingAs(new User(['id_user' => 'test']), 'admin');
        DB::enableQueryLog();
        $request = \Illuminate\Http\Request::create('/dashboard');
        $request->headers->set('X-Inertia', 'true');
        $response = app(\App\Http\Controllers\admin\Dashboard\dashboardController::class)->index(
            $request, app(DashboardAccess::class), app(\App\Services\AdminAccess::class), app(HousingDashboardRecap::class))->toResponse($request);
        $page = $response->getData(true);
        $this->assertSame([], DB::getQueryLog());
        $this->assertSame('Admin/Dashboard/Index', $page['component']);
        $this->assertFalse($page['props']['access']['finance']);
        $this->assertSame(['parc' => null, 'admissions' => null, 'paiements' => null, 'maintenance' => null], $page['props']['links']);
        $this->assertSame([], $page['props']['modules']);
    }

    public function test_housing_recap_only_lists_modules_allowed_by_the_role(): void
    {
        $recap = app(HousingDashboardRecap::class)->forUser(User::make(['role_id' => 2]));

        // Seule la permission des paiements est accordée : les modules qu'elle ouvre (comme le menu), aucun autre.
        // « Vie résidentielle », qu'elle ouvre aussi, n'a plus de carte (retirée du tableau de bord le 2026-12-21).
        $this->assertSame(['Paiements loyer'], array_column($recap, 'label'));
        $this->assertSame(route('admin.hebergement.paiements.index'), $recap[0]['href']);
        // Tables métier absentes de la base de test : le panneau reste affiché, sans graphique.
        $this->assertTrue($recap[0]['unavailable']);
        $this->assertNull($recap[0]['chart']);

        DB::table('modules')->update(['is_active' => false]);
        $this->assertSame([], app(HousingDashboardRecap::class)->forUser(User::make(['role_id' => 2])));
    }

    public function test_housing_recap_covers_every_activity_module_for_the_administrator(): void
    {
        $labels = array_column(app(HousingDashboardRecap::class)->forUser(User::make(['role_id' => 1])), 'label');

        $this->assertContains('Parc immobilier', $labels);
        $this->assertContains('Maintenance', $labels);
        $this->assertContains('Départs & état des lieux', $labels);
        // Ordre de priorité : finances, admissions, puis le parc.
        $this->assertSame(['Paiements loyer', 'Campagnes & admission', 'Parc immobilier'], array_slice($labels, 0, 3));
        // Configuration et synthèse : pas de carte de chiffres ; résultats d'admission retirés du tableau de bord.
        $this->assertNotContains('Paramétrage', $labels);
        $this->assertNotContains('Reporting & statistiques', $labels);
        $this->assertNotContains('Résultats d’admission', $labels);
    }

    public function test_dashboard_period_accepts_today_and_a_chosen_canvas(): void
    {
        \Carbon\Carbon::setTestNow('2026-12-21 10:30:00');
        $controller = app(\App\Http\Controllers\admin\Dashboard\dashboardController::class);
        $resolve = fn (string $period, string $reference = '') => (new \ReflectionMethod($controller, 'resolvePeriod'))->invoke($controller, $period, $reference);
        $references = fn (string $period) => (new \ReflectionMethod($controller, 'periodReferences'))->invoke($controller, $period);

        [$period, $start, $end] = $resolve('today');
        $this->assertSame(['today', '2026-12-21 00:00:00', '2026-12-21 23:59:59'], [$period, (string) $start, (string) $end]);
        $this->assertSame([], $references('today'));

        // Canevas passés : bornes complètes de la semaine, du mois ou du trimestre choisi.
        [, $start, $end, $key] = $resolve('week', '2026-12-10');
        $this->assertSame(['2026-12-07 00:00:00', '2026-12-13 23:59:59', '2026-12-07'], [(string) $start, (string) $end, $key]);
        [, $start, $end] = $resolve('month', '2026-02');
        $this->assertSame(['2026-02-01 00:00:00', '2026-02-28 23:59:59'], [(string) $start, (string) $end]);
        [, $start, $end] = $resolve('quarter', '2026-T2');
        $this->assertSame(['2026-04-01 00:00:00', '2026-06-30 23:59:59'], [(string) $start, (string) $end]);

        // Canevas en cours : borné à aujourd'hui ; repère futur ou invalide : canevas en cours.
        [, $start, $end, $key] = $resolve('month', '2027-03');
        $this->assertSame(['2026-12-01 00:00:00', '2026-12-21 23:59:59', '2026-12'], [(string) $start, (string) $end, $key]);
        [, , , $key] = $resolve('quarter', '2026-T9');
        $this->assertSame('2026-T4', $key);

        $weeks = $references('week');
        $this->assertSame('2026-12-21', $weeks[0]['value']);
        $this->assertSame('Semaine du 14 au 20 déc. 2026', $weeks[1]['label']);
        $this->assertSame('T3 2026 (juil. – sept.)', $references('quarter')[1]['label']);

        \Carbon\Carbon::setTestNow();
    }

    public function test_dashboard_defaults_to_the_current_campaign_year(): void
    {
        \Carbon\Carbon::setTestNow('2026-12-21 10:30:00');
        $controller = app(\App\Http\Controllers\admin\Dashboard\dashboardController::class);
        $resolve = fn (string $period, string $reference = '') => (new \ReflectionMethod($controller, 'resolvePeriod'))->invoke($controller, $period, $reference);
        $references = fn (array $years) => (new \ReflectionMethod($controller, 'periodReferences'))->invoke($controller, 'campaign', $years);

        // Sans choix : année de campagne en cours (1er septembre – aujourd'hui).
        [$period, $start, $end, $key] = $resolve('');
        $this->assertSame(['campaign', '2026-09-01 00:00:00', '2026-12-21 23:59:59', '2026-2027'], [$period, (string) $start, (string) $end, $key]);
        // Année passée : 1er septembre – 31 août ; année future ou mal écrite : année en cours.
        [, $start, $end] = $resolve('campaign', '2024-2025');
        $this->assertSame(['2024-09-01 00:00:00', '2025-08-31 23:59:59'], [(string) $start, (string) $end]);
        $this->assertSame('2026-2027', $resolve('campaign', '2027-2028')[3]);
        $this->assertSame('2026-2027', $resolve('campaign', '2025-2027')[3]);

        // L'année en cours est toujours proposée, en premier, avec les années des campagnes.
        $this->assertSame(
            [['value' => '2026-2027', 'label' => 'Année en cours · 2026-2027'], ['value' => '2025-2026', 'label' => '2025-2026']],
            $references(['2025-2026', '2026-2027']),
        );

        \Carbon\Carbon::setTestNow();
    }
}
