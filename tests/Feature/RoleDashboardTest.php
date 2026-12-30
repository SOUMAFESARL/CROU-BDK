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
        $this->assertSame(['Paiements loyer & caution'], array_column($recap, 'label'));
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
        $this->assertSame(['Paiements loyer & caution', 'Campagnes & admission', 'Parc immobilier'], array_slice($labels, 0, 3));
        // Configuration et synthèse : pas de carte de chiffres ; résultats d'admission retirés du tableau de bord.
        $this->assertNotContains('Paramétrage', $labels);
        $this->assertNotContains('Reporting & statistiques', $labels);
        $this->assertNotContains('Résultats d’admission', $labels);
    }

    public function test_rent_recovery_follows_the_chosen_period(): void
    {
        $this->travelTo('2026-12-21 10:30:00');
        Schema::create('loyers', function (Blueprint $t) {
            $t->string('id_loyer')->primary();
            $t->string('statut');
            $t->integer('mois_facturation');
            $t->integer('annee_facturation');
            $t->decimal('total_paye', 12, 2)->default(0);
            $t->decimal('solde_restant', 12, 2)->default(0);
            $t->timestamps();
            $t->softDeletes();
        });
        foreach ([['l1', 'termine', 11, 2025, 5000, 0], ['l2', 'actif', 2, 2026, 0, 3000], ['l3', 'termine', 12, 2026, 9000, 0], ['l4', 'annule', 12, 2026, 0, 7000]] as [$id, $statut, $mois, $annee, $paye, $reste]) {
            DB::table('loyers')->insert(['id_loyer' => $id, 'statut' => $statut, 'mois_facturation' => $mois, 'annee_facturation' => $annee, 'total_paye' => $paye, 'solde_restant' => $reste]);
        }
        // Mois non facturés : la période est transmise au relevé des résidents.
        $this->mock(\App\Services\EtudiantPaiements::class)->shouldReceive('moisNonFacturesDesResidents')
            ->andReturnUsing(fn ($campagne, $du, $au) => ['montant' => $du <= '2026-11' && $au >= '2026-11' ? 6000.0 : 0.0, 'nombre' => 0, 'enRetard' => 0]);

        $carte = function (string $type, string $repere = '') {
            [, $debut, $fin] = app(\App\Support\PeriodeAffichee::class)->resolvePeriod($type, $repere);
            $chart = app(HousingDashboardRecap::class)->forUser(User::make(['role_id' => 2]), \Illuminate\Support\Carbon::instance($debut), \Illuminate\Support\Carbon::instance($fin))[0]['chart'];

            return [$chart['title'], $chart['items'][0]['value'], $chart['items'][1]['value'], $chart['center']];
        };

        $this->assertSame(['Recouvrement des loyers (janvier – décembre 2026)', 9000.0, 9000.0, '50 %'], $carte('year'));
        $this->assertSame(['Recouvrement des loyers (janvier – décembre 2025)', 5000.0, 0.0, '100 %'], $carte('year', '2025'));
        $this->assertSame(['Recouvrement des loyers (septembre 2025 – août 2026)', 5000.0, 3000.0, '62,5 %'], $carte('campaign', '2025-2026'));
        $this->assertSame(['Recouvrement des loyers (décembre 2026)', 9000.0, 0.0, '100 %'], $carte('today'));
        $this->assertSame(['Recouvrement des loyers (mars 2026)', 0.0, 0.0, '—'], $carte('month', '2026-03'));
    }

    public function test_residents_and_curves_follow_the_chosen_period(): void
    {
        $this->travelTo('2026-12-21 10:30:00');
        Schema::create('assignation_chambres', function (Blueprint $t) {
            $t->string('id_assignation')->primary();
            $t->string('statut');
            $t->dateTime('date_assignation');
            $t->dateTime('date_fin')->nullable();
        });
        Schema::create('departure_requests', function (Blueprint $t) {
            $t->string('id_demande_sortie')->primary();
            $t->string('assignation_id')->nullable();
            $t->string('statut');
        });
        foreach ([['en-cours', 'confirmee', '2026-10-05', null], ['parti', 'annulee', '2026-02-01', '2026-11-20'], ['proposition', 'annulee', '2026-02-01', '2026-11-20']] as [$id, $statut, $debut, $fin]) {
            DB::table('assignation_chambres')->insert(['id_assignation' => $id, 'statut' => $statut, 'date_assignation' => $debut, 'date_fin' => $fin]);
        }
        DB::table('departure_requests')->insert(['id_demande_sortie' => 's1', 'assignation_id' => 'parti', 'statut' => 'cloturee']);
        $sejours = fn (string $date) => \App\Models\AssignationChambre::query()->activesAu(\Carbon\Carbon::parse($date)->endOfDay())->orderBy('id_assignation')->pluck('id_assignation')->all();

        // Le résident parti depuis compte pour les périodes de son séjour ; une proposition expirée, jamais.
        $this->assertSame(['en-cours'], $sejours('2026-12-21'));
        $this->assertSame(['en-cours', 'parti'], $sejours('2026-10-31'));
        $this->assertSame(['parti'], $sejours('2026-06-30'));
        $this->assertSame([], $sejours('2025-12-31'));

        Schema::create('disciplinary_reports', function (Blueprint $t) {
            $t->string('id_rapport')->primary();
            $t->dateTime('date_incident');
        });
        DB::table('disciplinary_reports')->insert([['id_rapport' => 'r1', 'date_incident' => '2026-12-03 09:00:00'], ['id_rapport' => 'r2', 'date_incident' => '2026-10-03 09:00:00']]);
        $courbe = function (string $type) {
            [, $debut, $fin] = app(\App\Support\PeriodeAffichee::class)->resolvePeriod($type, '');
            $chart = collect(app(HousingDashboardRecap::class)->forUser(User::make(['role_id' => 1]), \Illuminate\Support\Carbon::instance($debut), \Illuminate\Support\Carbon::instance($fin)))
                ->firstWhere('key', 'admin.hebergement.vie_residentielle.incidents.index')['chart'];

            return [$chart['center'], count($chart['items'])];
        };
        $this->assertSame(['1', 21], $courbe('month'));
        $this->assertSame(['2', 12], $courbe('year'));
        $this->assertSame(['0', 24], $courbe('today'));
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

    public function test_dashboard_accepts_a_custom_period(): void
    {
        $this->travelTo('2026-12-21 10:30:00');
        $controller = app(\App\Http\Controllers\admin\Dashboard\dashboardController::class);
        $resolve = function (string $reference) use ($controller) {
            [$period, $start, $end, $key] = (new \ReflectionMethod($controller, 'resolvePeriod'))->invoke($controller, 'custom', $reference);

            return [$period, (string) $start, (string) $end, $key];
        };

        // Deux dates libres, bornes comprises ; fin future : bornée à aujourd'hui.
        $this->assertSame(['custom', '2026-11-15 00:00:00', '2026-12-10 23:59:59', '2026-11-15_2026-12-10'], $resolve('2026-11-15_2026-12-10'));
        $this->assertSame(['custom', '2026-12-05 00:00:00', '2026-12-21 23:59:59', '2026-12-05_2026-12-21'], $resolve('2026-12-05_2027-01-31'));
        // Dates absentes, invalides, inversées, futures ou trop anciennes : année de campagne en cours.
        foreach (['', '2026-12-05', '2026-02-30_2026-03-05', '2026-12-10_2026-12-05', '2027-01-01_2027-01-31', '0001-01-01_2026-12-10'] as $reference) {
            $this->assertSame(['campaign', '2026-2027'], [$resolve($reference)[0], $resolve($reference)[3]], $reference);
        }

        // La page reçoit la période et ses dates, sans canevas proposés.
        $this->actingAs(new User(['id_user' => 'test']), 'admin');
        $request = \Illuminate\Http\Request::create('/dashboard', 'GET', ['periode' => 'custom', 'repere' => '2026-11-15_2026-12-10']);
        $request->headers->set('X-Inertia', 'true');
        $props = app()->call([$controller, 'index'], ['request' => $request])->toResponse($request)->getData(true)['props'];
        $this->assertSame(['custom', '2026-11-15_2026-12-10', []], [$props['period'], $props['reference'], $props['references']]);
        $this->assertSame('15 nov. 2026 — 10 déc. 2026', $props['periodLabel']);
    }

    public function test_custom_period_curves_follow_its_length(): void
    {
        $controller = app(\App\Http\Controllers\admin\Dashboard\dashboardController::class);
        $courbe = function (string $debut, string $fin) use ($controller) {
            $paiements = collect(['2026-11-20', '2027-01-08'])->map(fn ($date) => (object) ['montant' => 1000, 'date_paiement' => \Carbon\Carbon::parse($date)]);

            return (new \ReflectionMethod($controller, 'buildTrend'))->invoke($controller, collect(), $paiements,
                \Carbon\Carbon::parse($debut), \Carbon\Carbon::parse($fin)->endOfDay(), 'custom');
        };

        // Un jour : par heure ; jusqu'à un mois : par jour.
        $this->assertCount(24, $courbe('2026-11-20', '2026-11-20')['labels']);
        $this->assertCount(31, $courbe('2026-11-15', '2026-12-15')['labels']);
        // Au-delà : par mois, du premier au dernier mois entamé, même si la période commence en cours de mois.
        $trend = $courbe('2026-11-15', '2027-01-10');
        $this->assertSame(['nov. 2026', 'déc. 2026', 'janv. 2027'], $trend['labels']);
        $this->assertEquals([1000, 0, 1000], $trend['payments']);
        $this->assertCount(3, $courbe('2026-12-31', '2027-02-28')['labels']);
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
