<?php

namespace Tests\Feature;

use App\Http\Middleware\CheckAdminAccess;
use App\Http\Middleware\CheckPermission;
use App\Models\User;
use App\Services\AdminAccess;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class AdminPermissionsTest extends TestCase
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
            $t->primary(['role_id', 'permission_id']);
        });
        DB::table('roles')->insert(['id' => 2, 'name' => 'Administrateur']);
        DB::table('modules')->insert(['id' => 1, 'is_active' => true]);
        DB::table('permissions')->insert(['id' => 1, 'slug' => 'hebergement.paiements.view', 'module_id' => 1]);
        DB::table('role_permission')->insert(['role_id' => 2, 'permission_id' => 1]);
    }

    private function requestFor(string $name, ?User $user): Request
    {
        $request = Request::create('/admin/test');
        $route = (new Route('GET', 'admin/test', fn () => null))->name($name);
        $request->setRouteResolver(fn () => $route);
        $request->setUserResolver(fn () => $user);

        return $request;
    }

    public function test_read_permission_does_not_allow_writes_or_other_modules(): void
    {
        $access = app(AdminAccess::class);
        $user = new User(['role_id' => 2]);
        $this->assertTrue($access->allows($user, 'admin.hebergement.paiements.index'));
        $this->assertTrue($access->allows($user, 'admin.hebergement.index'));
        foreach (['admin.hebergement.paiements.store', 'admin.hebergement.paiements.valider', 'admin.hebergement.paiements.export', 'admin.users.index', 'admin.parametrage.roles-permissions.index'] as $route) {
            $this->assertFalse($access->allows($user, $route), $route);
        }
        $response = app(CheckAdminAccess::class)->handle($this->requestFor('admin.hebergement.paiements.index', $user), fn () => response('allowed'));
        $this->assertSame('allowed', $response->getContent());
        $this->expectException(HttpException::class);
        app(CheckAdminAccess::class)->handle($this->requestFor('admin.hebergement.paiements.store', $user), fn () => $this->fail('Write controller reached'));
    }

    public function test_react_sidebar_menu_only_lists_allowed_entries(): void
    {
        $menu = app(\App\Services\AdminMenu::class);
        $request = Request::create('/admin/hebergement');

        $labels = array_column($menu->forUser(new User(['role_id' => 2]), $request), 'label');
        $this->assertSame(['Tableau de bord', 'Gestion Hébergement'], $labels);

        $this->assertCount(5, $menu->forUser(new User(['role_id' => 1]), $request));
        $this->assertSame([], $menu->forUser(null, $request));
    }

    public function test_sidebar_submenu_only_lists_allowed_modules_and_marks_the_active_one(): void
    {
        $menu = app(\App\Services\AdminMenu::class);
        $request = Request::create('/admin/gestion-hebergement/paiements');
        $request->setRouteResolver(fn () => app('router')->getRoutes()->getByName('admin.hebergement.paiements.index'));

        $hebergement = collect($menu->forUser(new User(['role_id' => 2]), $request))->firstWhere('label', 'Gestion Hébergement');
        $this->assertTrue($hebergement['active']);
        $this->assertSame(['Paiements loyer & caution', 'Vie résidentielle'], array_column($hebergement['children'], 'label'));
        $this->assertTrue($hebergement['children'][0]['active']);

        $tous = collect($menu->forUser(new User(['role_id' => 1]), $request))->firstWhere('label', 'Gestion Hébergement');
        $this->assertCount(count(config('admin_menu')[2]['children']), $tous['children']);
        $this->assertSame(['Paiements loyer & caution'], array_column(array_filter($tous['children'], fn ($c) => $c['active']), 'label'));

        $cartes = $menu->childrenOf(new User(['role_id' => 2]), 'admin.hebergement.index', $request);
        $this->assertSame('Encaissements et soldes', $cartes[0]['description']);
    }

    public function test_parametrage_submenu_is_filtered_and_marks_the_active_module(): void
    {
        $menu = app(\App\Services\AdminMenu::class);
        $request = Request::create('/admin/parametrage/ville');
        $request->setRouteResolver(fn () => app('router')->getRoutes()->getByName('admin.parametrage.ville.index'));

        // Le rôle 2 n'a aucun droit de paramétrage : ni rubrique ni modules.
        $this->assertNull(collect($menu->forUser(new User(['role_id' => 2]), $request))->firstWhere('label', 'Paramètres'));
        $this->assertSame([], $menu->childrenOf(new User(['role_id' => 2]), 'admin.parametrage.index', $request));

        $parametres = collect($menu->forUser(new User(['role_id' => 1]), $request))->firstWhere('label', 'Paramètres');
        $this->assertTrue($parametres['active']);
        $this->assertCount(12, $parametres['children']);
        $this->assertSame(['Régions & villes'], array_column(array_filter($parametres['children'], fn ($c) => $c['active']), 'label'));
    }

    public function test_inactive_module_and_missing_role_are_denied(): void
    {
        DB::table('modules')->update(['is_active' => false]);
        $access = app(AdminAccess::class);
        $this->assertFalse($access->allows(new User(['role_id' => 2]), 'admin.hebergement.paiements.index'));
        $this->assertFalse($access->allows(new User, 'admin.users.index'));
        $this->assertFalse($access->allows(null, 'admin.dashboard.index'));
        $this->assertTrue($access->allows(new User, 'admin.dashboard.index'));
        $this->assertTrue($access->allows(new User, 'admin.logout'));
        $this->assertTrue($access->allows(new User(['role_id' => 1]), 'admin.users.store'));
        $this->assertFalse($access->allows(new User(['role_id' => 1]), 'admin.unclassified'));
    }

    public function test_no_configuration_does_not_bypass_permissions(): void
    {
        DB::table('role_permission')->delete();
        $this->actingAs(new User(['role_id' => 2]), 'admin');
        $this->expectException(HttpException::class);
        app(CheckPermission::class)->handle(Request::create('/'), fn () => $this->fail('Permission bypass'), 'parametrage.roles.update');
    }

    public function test_login_is_public_but_lookup_endpoints_require_authentication(): void
    {
        $middleware = app(CheckAdminAccess::class);
        $response = $middleware->handle($this->requestFor('admin.login', null), fn () => response('login'));
        $this->assertSame('login', $response->getContent());
        $response = $middleware->handle($this->requestFor('admin.chambre_batiment', null), fn () => $this->fail('Lookup exposed'));
        $this->assertSame(302, $response->getStatusCode());
    }

    public function test_every_admin_route_is_classified_and_protected(): void
    {
        $rules = config('admin_permissions.routes');
        foreach (app('router')->getRoutes() as $route) {
            if (! str_starts_with((string) $route->getName(), 'admin.')) {
                continue;
            }
            $this->assertContains(CheckAdminAccess::class, $route->gatherMiddleware(), $route->getName());
            $this->assertTrue(array_key_exists($route->getName(), $rules) || in_array($route->getName(), config('admin_permissions.public'), true), $route->getName());
        }
    }

    public function test_sensitive_get_actions_require_mutation_permissions(): void
    {
        $rules = config('admin_permissions.routes');
        $this->assertSame('hebergement.admissions.dossier.document', $rules['admin.hebergement.campagnes_admission.validate_document']);
        $this->assertSame('hebergement.annonces.update', $rules['admin.hebergement.annonce.update']);
        $this->assertSame('hebergement.parc.create', $rules['admin.hebergement.parc-immobilier.massCreateChambres']);
        $this->assertSame('parametrage.roles.delete', $rules['admin.parametrage.roles-permissions.roles.destroy']);
    }

    /** Toute écriture et tout export suivent un droit d'action attribuable aux rôles, jamais le seul droit « Consulter ». */
    public function test_actions_and_exports_never_rely_on_a_view_permission(): void
    {
        $rules = config('admin_permissions.routes');
        // Compte de l'agent connecté : aucune permission à attribuer.
        $personnelles = ['admin.profile.password', 'admin.profile.photo.update', 'admin.profile.photo.destroy', 'admin.cite-active.update', 'admin.logout'];
        foreach (app('router')->getRoutes() as $route) {
            $nom = (string) $route->getName();
            if (! array_key_exists($nom, $rules) || in_array($nom, $personnelles, true)) {
                continue;
            }
            $export = preg_match('/\.(export|export_pdf|excel|print)$/', $nom) || isset(config('admin_permissions.pages')[$nom]);
            if (! $export && $route->methods()[0] === 'GET') {
                continue;
            }
            $this->assertNotEmpty($rules[$nom], $nom);
            foreach ((array) $rules[$nom] as $droit) {
                $this->assertDoesNotMatchRegularExpression('/\.(view|history|personal|documents)$/', $droit, $nom);
                $export && $this->assertStringEndsWith('.export', $droit, $nom);
            }
        }
        foreach (config('admin_permissions.pages') as $export => $page) {
            $this->assertArrayHasKey($export, $rules);
            $this->assertArrayHasKey($page, $rules);
        }
    }

    private function donner(string ...$slugs): User
    {
        DB::table('role_permission')->where('role_id', 2)->delete();
        foreach ($slugs as $slug) {
            $id = DB::table('permissions')->where('slug', $slug)->value('id')
                ?? DB::table('permissions')->insertGetId(['slug' => $slug, 'module_id' => 1]);
            DB::table('role_permission')->insert(['role_id' => 2, 'permission_id' => $id]);
        }

        return new User(['role_id' => 2]);
    }

    public function test_an_export_needs_its_own_permission_and_the_exported_page(): void
    {
        $access = app(AdminAccess::class);
        foreach ([
            'admin.users.export' => ['utilisateurs.view', 'utilisateurs.export'],
            'admin.activity-logs.print' => ['activity.view', 'activity.export'],
            'admin.hebergement.parc-immobilier.cites.excel' => ['hebergement.parc.view', 'hebergement.parc.export'],
            'admin.hebergement.equipements.pdf' => ['hebergement.equipements.view', 'hebergement.equipements.export'],
            'admin.hebergement.residents_contrat.export' => ['hebergement.residents.view', 'hebergement.residents.export'],
            'admin.hebergement.vie_residentielle.etudiants.pdf' => ['hebergement.admissions.history', 'hebergement.vie-residentielle.export'],
            'admin.hebergement.paiements.remboursements.export' => ['hebergement.paiements.remboursements.view', 'hebergement.paiements.remboursements.export'],
            'admin.hebergement.maintenance.export' => ['hebergement.maintenance.view', 'hebergement.maintenance.export'],
            'admin.hebergement.reporting.paiements.excel' => ['hebergement.reporting.view', 'hebergement.reporting.export'],
        ] as $route => [$consulter, $exporter]) {
            $this->assertFalse($access->allows($this->donner($consulter), $route), $route);
            $this->assertFalse($access->allows($this->donner($exporter), $route), $route);
            $this->assertTrue($access->allows($this->donner($consulter, $exporter), $route), $route);
        }
    }

    public function test_each_referentiel_has_its_own_permissions(): void
    {
        $access = app(AdminAccess::class);
        $agent = $this->donner('parametrage.ville.view', 'parametrage.ville.delete');
        $this->assertTrue($access->allows($agent, 'admin.parametrage.ville.index'));
        $this->assertTrue($access->allows($agent, 'admin.parametrage.ville.delete'));
        foreach (['ville.update', 'region.index', 'region.delete', 'filiere.index'] as $route) {
            $this->assertFalse($access->allows($agent, 'admin.parametrage.'.$route), $route);
        }
        // Sans droit sur les régions, l'entrée « Régions & villes » du menu ouvre les villes.
        $menu = collect(app(\App\Services\AdminMenu::class)->forUser($agent, Request::create('/admin')))->firstWhere('label', 'Paramètres');
        $this->assertSame([route('admin.parametrage.ville.index')], array_column($menu['children'], 'href'));

        // « Référentiels généraux » ouvre toujours l'ensemble des référentiels.
        $agent = $this->donner('parametrage.referentiels.delete');
        foreach (['countrie', 'region', 'ville', 'niveau-etude', 'filiere', 'departement', 'type-utilisateur'] as $referentiel) {
            $this->assertTrue($access->allows($agent, "admin.parametrage.$referentiel.delete"), $referentiel);
        }
    }

    public function test_user_creation_requires_separate_role_assignment_permission(): void
    {
        $request = \App\Http\Requests\UserRequest::create('/admin/utilisateur/store', 'POST', ['role_id' => 2]);
        $request->setUserResolver(fn () => new User(['role_id' => 2]));
        $this->assertFalse($request->authorize());
        DB::table('permissions')->insert(['id' => 2, 'slug' => 'parametrage.roles.assign', 'module_id' => 1]);
        DB::table('role_permission')->insert(['role_id' => 2, 'permission_id' => 2]);
        $this->assertTrue($request->authorize());
        $request->merge(['role_id' => 1]);
        $this->assertFalse($request->authorize());
        $request->setUserResolver(fn () => new User(['role_id' => 1]));
        $this->assertTrue($request->authorize());
    }

    /** Les droits des onglets des admissions passent dans des sous-modules sans que les rôles les perdent. */
    public function test_droits_des_onglets_admissions_ranges_en_sous_modules(): void
    {
        Schema::table('modules', function (Blueprint $t) {
            $t->string('slug')->nullable();
            $t->string('name')->nullable();
            $t->integer('parent_id')->nullable();
            $t->integer('level')->default(0);
            $t->integer('position')->default(0);
            $t->text('actions')->nullable();
            $t->boolean('show_in_menu')->default(false);
            $t->boolean('is_system')->default(false);
            $t->timestamps();
        });
        Schema::table('permissions', function (Blueprint $t) {
            foreach (['module', 'action', 'name', 'description'] as $colonne) {
                $t->string($colonne)->nullable();
            }
            $t->timestamps();
        });
        DB::table('roles')->insert(['id' => 3, 'name' => 'Sous-onglets']);
        DB::table('modules')->insert([
            ['id' => 4, 'is_active' => true, 'slug' => 'hebergement.admissions.derogations', 'parent_id' => 3, 'level' => 2, 'name' => 'Dérogations', 'actions' => '["validate"]'],
            ['id' => 2, 'is_active' => true, 'slug' => 'hebergement', 'parent_id' => null, 'level' => 0, 'name' => 'Hébergement', 'actions' => '[]'],
            ['id' => 3, 'is_active' => true, 'slug' => 'hebergement.admissions', 'parent_id' => 2, 'level' => 1, 'name' => 'Campagnes et admissions', 'actions' => '["view","create","campagnes_view","commission_view","commission_attente_valider"]'],
        ]);
        DB::table('permissions')->insert([
            ['id' => 10, 'slug' => 'hebergement.admissions.view', 'module_id' => 3, 'action' => 'view'],
            ['id' => 11, 'slug' => 'hebergement.admissions.commission_view', 'module_id' => 3, 'action' => 'commission_view'],
            ['id' => 14, 'slug' => 'hebergement.admissions.commission_validees_approuver', 'module_id' => 3, 'action' => 'commission_validees_approuver'],
            ['id' => 15, 'slug' => 'hebergement.admissions.demandes_view', 'module_id' => 3, 'action' => 'demandes_view'],
            ['id' => 16, 'slug' => 'hebergement.admissions.toutes_view', 'module_id' => 3, 'action' => 'toutes_view'],
            ['id' => 17, 'slug' => 'hebergement.admissions.provisoire_readmission_valider', 'module_id' => 3, 'action' => 'provisoire_readmission_valider'],
            ['id' => 18, 'slug' => 'hebergement.admissions.definitive_attente_export', 'module_id' => 3, 'action' => 'definitive_attente_export'],
            ['id' => 19, 'slug' => 'hebergement.admissions.rejetees_lever_refus', 'module_id' => 3, 'action' => 'rejetees_lever_refus'],
            ['id' => 13, 'slug' => 'hebergement.admissions.campagnes_view', 'module_id' => 3, 'action' => 'campagnes_view'],
            ['id' => 12, 'slug' => 'hebergement.admissions.commission_attente_valider', 'module_id' => 3, 'action' => 'commission_attente_valider'],
        ]);
        DB::table('role_permission')->insert([['role_id' => 2, 'permission_id' => 11], ['role_id' => 2, 'permission_id' => 12], ['role_id' => 2, 'permission_id' => 13], ['role_id' => 2, 'permission_id' => 14], ['role_id' => 2, 'permission_id' => 16], ['role_id' => 3, 'permission_id' => 15], ['role_id' => 3, 'permission_id' => 17], ['role_id' => 3, 'permission_id' => 18], ['role_id' => 3, 'permission_id' => 19]]);

        $migration = require database_path('migrations/2026_11_25_000001_ranger_droits_admissions_en_sous_modules.php');
        $migration->up();
        $nombre = DB::table('permissions')->count();
        $migration->up();
        $this->assertSame($nombre, DB::table('permissions')->count());

        // Le module ne garde que ses droits de base ; l'onglet imbriqué suit son onglet parent.
        $this->assertSame('["view","create"]', DB::table('modules')->where('id', 3)->value('actions'));
        $this->assertSame(['hebergement.admissions.view'], DB::table('permissions')->where('module_id', 3)->pluck('slug')->all());
        $commission = DB::table('modules')->where('slug', 'hebergement.admissions.commission')->first();
        $attente = DB::table('modules')->where('slug', 'hebergement.admissions.commission-attente')->first();
        $this->assertSame([3, 2], [(int) $commission->parent_id, (int) $commission->level]);
        $this->assertSame([(int) $commission->id, 3], [(int) $attente->parent_id, (int) $attente->level]);

        // La liste des campagnes n'a pas de sous-module : elle suit « Consulter » du module.
        $this->assertFalse(DB::table('modules')->where('slug', 'hebergement.admissions.campagnes')->exists());
        $this->assertTrue((new User(['role_id' => 2]))->hasPermission('hebergement.admissions.view'));

        // « Toutes les demandes » et « Liste des demandes » ne font qu'un ; qui n'ouvrait pas la liste ne la reçoit pas.
        $this->assertFalse(DB::table('modules')->where('slug', 'hebergement.admissions.toutes')->exists());
        $this->assertTrue((new User(['role_id' => 2]))->hasPermission('hebergement.admissions.demandes.view'));
        $this->assertFalse((new User(['role_id' => 3]))->hasPermission('hebergement.admissions.demandes.view'));

        // Les listes provisoires (admissions et réadmissions) partagent les mêmes droits.
        $this->assertSame(1, DB::table('modules')->where('slug', 'like', 'hebergement.admissions.provisoire%')->count());
        $this->assertTrue((new User(['role_id' => 3]))->hasPermission('hebergement.admissions.provisoire.validate'));

        // Les listes définitives n'ont plus de sous-module par onglet.
        $this->assertSame(['hebergement.admissions.definitives'], DB::table('modules')->where('slug', 'like', 'hebergement.admissions.definitive%')->pluck('slug')->all());
        $this->assertTrue((new User(['role_id' => 3]))->hasPermission('hebergement.admissions.definitives.export'));

        // « Lever un refus automatique » rejoint « Déroger ».
        $this->assertSame('["deroger"]', DB::table('modules')->where('id', 4)->value('actions'));
        $this->assertFalse(DB::table('permissions')->where('slug', 'like', '%lever_refus')->exists());
        $this->assertTrue((new User(['role_id' => 3]))->hasPermission('hebergement.admissions.derogations.deroger'));

        // « Approuver la liste » se donne sur la décision de la commission.
        $this->assertTrue((new User(['role_id' => 2]))->hasPermission('hebergement.admissions.commission.approuver'));
        $this->assertSame('["view","approuver"]', $commission->actions);
        $this->assertFalse(DB::table('permissions')->where('slug', 'like', '%commission%validees%approuver')->exists());

        // Tous les droits du service existent, et l'attribution du rôle suit.
        foreach (\App\Services\AdmissionPermissions::SCOPES as $onglet => [, $actions]) {
            foreach ($actions as $action) {
                $slug = \App\Services\AdmissionPermissions::slug($onglet, $action);
                $this->assertTrue(DB::table('permissions')->where('slug', $slug)->exists(), $slug);
            }
        }
        $this->assertTrue((new User(['role_id' => 2]))->hasPermission('hebergement.admissions.commission-attente.validate'));
        $this->assertFalse((new User(['role_id' => 2]))->hasPermission('hebergement.admissions.commission-attente.refuser'));

        // Désactiver le module coupe toujours les droits de ses onglets.
        DB::table('modules')->where('id', 3)->update(['is_active' => false]);
        $this->assertFalse((new User(['role_id' => 2]))->hasPermission('hebergement.admissions.commission-attente.validate'));
    }

    public function test_migration_covers_route_permissions_without_granting_other_roles(): void
    {
        Schema::table('modules', function (Blueprint $t) {
            $t->string('slug')->nullable();
            $t->string('name')->nullable();
            $t->integer('parent_id')->nullable();
            $t->integer('level')->default(0);
            $t->integer('position')->default(0);
            $t->text('actions')->nullable();
            $t->boolean('show_in_menu')->default(false);
            $t->boolean('is_system')->default(false);
            $t->timestamps();
        });
        Schema::table('permissions', function (Blueprint $t) {
            $t->string('module')->nullable();
            $t->string('action')->nullable();
            $t->string('name')->nullable();
            $t->text('description')->nullable();
            $t->timestamps();
        });
        DB::table('roles')->insert(['id' => 1, 'name' => 'Super administrateur']);
        DB::table('modules')->where('id', 1)->update(['slug' => 'hebergement.paiements', 'name' => 'Paiements', 'actions' => '["view"]']);
        $migration = require database_path('migrations/2026_09_29_000001_complete_admin_permissions.php');
        $migration->up();
        $count = DB::table('permissions')->count();
        $referentiels = DB::table('permissions')->where('slug', 'parametrage.referentiels.view')->first();
        DB::table('permissions')->where('id', $referentiels->id)->update(['module_id' => 1]);
        (require database_path('migrations/2026_12_10_000001_repair_referentiels_permission_module.php'))->up();
        $this->assertDatabaseHas('permissions', ['id' => $referentiels->id, 'module_id' => $referentiels->module_id]);
        $migration->up();
        $this->assertSame($count, DB::table('permissions')->count());
        $this->assertSame(1, DB::table('role_permission')->where('role_id', 2)->count());
        // Permissions ajoutées par les migrations suivantes (même principe : rôle 1 seulement).
        foreach (['2026_09_29_000002_add_admin_view_permissions.php', '2026_10_17_000001_add_campagne_update_delete_permissions.php', '2026_11_10_000002_add_eligibilite_permissions.php', '2026_11_13_000002_add_discipline_configure_permission.php', '2026_11_23_000003_add_types_paiement_permissions.php', '2026_11_24_000001_add_admission_screen_permissions.php', '2026_11_24_000006_add_reclamations_permissions.php', '2026_11_24_000009_rename_reclamations_update_permission_to_traiter.php', '2026_11_25_000001_ranger_droits_admissions_en_sous_modules.php', '2026_11_25_000004_add_resultats_permissions.php', '2026_11_25_000007_add_resultats_admettre_permission.php', '2026_11_25_000008_remove_attributions_module.php', '2026_11_30_000003_add_proces_verbaux_permissions.php', '2026_11_30_000007_add_proces_verbaux_export_permission.php', '2026_12_10_000002_add_reaffectations_permissions.php', '2026_12_17_000002_add_absences_permissions.php', '2026_12_18_000002_create_demandes_par_derogation.php', '2026_12_21_000001_add_suspension_compte_etudiant_permission.php', '2026_12_21_000002_move_suspension_compte_vers_vie_residentielle.php'] as $suivante) {
            (require database_path('migrations/'.$suivante))->up();
        }
        $this->assertSame(1, DB::table('role_permission')->where('role_id', 2)->count());
        // Remboursements de caution : repris des droits des paiements (le rôle 2 consulte les paiements, il ne les valide pas).
        $remboursements = require database_path('migrations/2026_12_14_000002_add_remboursements_caution_permissions.php');
        $remboursements->up();
        $remboursements->up();
        $droitsRole2 = DB::table('role_permission')->join('permissions', 'permissions.id', '=', 'role_permission.permission_id')
            ->where('role_id', 2)->pluck('permissions.slug')->sort()->values()->all();
        $this->assertSame(['hebergement.paiements.remboursements.view', 'hebergement.paiements.view'], $droitsRole2);
        $this->assertSame(3, DB::table('role_permission')->join('permissions', 'permissions.id', '=', 'role_permission.permission_id')
            ->where('role_id', 1)->where('permissions.slug', 'like', 'hebergement.paiements.remboursements.%')->count());
        $this->assertSame(DB::table('modules')->where('slug', 'hebergement.paiements')->value('id'),
            DB::table('modules')->where('slug', 'hebergement.paiements.remboursements')->value('parent_id'));
        // Exports : repris du droit « Consulter » ; un droit retiré ensuite n'est pas rendu par un second passage.
        $exports = require database_path('migrations/2026_12_28_000001_add_export_et_referentiels_permissions.php');
        $exports->up();
        $lireRole2 = fn () => DB::table('role_permission')->join('permissions', 'permissions.id', '=', 'role_permission.permission_id')
            ->where('role_id', 2)->pluck('permissions.slug')->sort()->values()->all();
        $this->assertSame(['hebergement.paiements.remboursements.export', 'hebergement.paiements.remboursements.view', 'hebergement.paiements.view'], $lireRole2());
        DB::table('role_permission')->where('role_id', 2)
            ->where('permission_id', DB::table('permissions')->where('slug', 'hebergement.paiements.remboursements.export')->value('id'))->delete();
        $total = DB::table('permissions')->count();
        $exports->up();
        $this->assertSame($total, DB::table('permissions')->count());
        $this->assertSame(['hebergement.paiements.remboursements.view', 'hebergement.paiements.view'], $lireRole2());
        // Export de la maintenance : rôle 1 seulement.
        (require database_path('migrations/2026_12_28_000003_add_maintenance_export_permission.php'))->up();
        $this->assertSame(['hebergement.paiements.remboursements.view', 'hebergement.paiements.view'], $lireRole2());
        // Libellés courts : ni nom ni infobulle à rallonge sur les droits spécifiques.
        (require database_path('migrations/2026_12_28_000002_raccourcir_libelles_permissions.php'))->up();
        $this->assertSame('Traiter (plus de 2 semaines)', DB::table('permissions')->where('slug', 'hebergement.absences.traiter_longue')->value('name'));
        $this->assertContains('export', json_decode(DB::table('modules')->where('slug', 'utilisateurs')->value('actions'), true));
        $this->assertSame(DB::table('modules')->where('slug', 'parametrage')->value('id'), DB::table('modules')->where('slug', 'parametrage.ville')->value('parent_id'));
        foreach (config('admin_permissions.routes') as $rule) {
            foreach ((array) $rule as $slug) {
                $this->assertTrue(DB::table('permissions')->where('slug', $slug)->exists(), $slug);
            }
        }
    }

    public function test_migration_remplace_le_module_attributions_par_les_droits_des_residents(): void
    {
        Schema::table('modules', function (Blueprint $t) {
            $t->string('slug')->nullable();
            $t->string('name')->nullable();
            $t->integer('parent_id')->nullable();
            $t->text('actions')->nullable();
            $t->timestamps();
        });
        Schema::table('permissions', function (Blueprint $t) {
            $t->string('module')->nullable();
            $t->string('action')->nullable();
            $t->string('name')->nullable();
            $t->text('description')->nullable();
            $t->timestamps();
        });
        DB::table('modules')->insert([
            ['id' => 80, 'slug' => 'hebergement.attributions', 'name' => 'Attribution des chambres', 'actions' => '["view","assign","validate","export"]', 'is_active' => true],
            ['id' => 90, 'slug' => 'hebergement.residents', 'name' => 'Résidents et contrats', 'actions' => '["view"]', 'is_active' => true],
        ]);
        foreach (['view' => 2, 'assign' => 2, 'validate' => 3, 'export' => 3] as $action => $role) {
            $id = DB::table('permissions')->insertGetId(['slug' => 'hebergement.attributions.'.$action, 'module_id' => 80]);
            DB::table('role_permission')->insert(['role_id' => $role, 'permission_id' => $id]);
        }

        $migration = require database_path('migrations/2026_11_25_000008_remove_attributions_module.php');
        $migration->up();
        $migration->up();

        $this->assertFalse(DB::table('modules')->where('slug', 'hebergement.attributions')->exists());
        $this->assertFalse(DB::table('permissions')->where('slug', 'like', 'hebergement.attributions.%')->exists());
        $this->assertSame('["view","attribuer","pmr"]', DB::table('modules')->where('id', 90)->value('actions'));
        // Chaque rôle garde exactement le droit équivalent.
        $roles = fn (string $slug) => DB::table('role_permission')->join('permissions', 'permissions.id', '=', 'role_permission.permission_id')
            ->where('slug', $slug)->where('role_id', '!=', 1)->pluck('role_id')->all();
        $this->assertEquals([2], $roles('hebergement.residents.attribuer'));
        $this->assertEquals([3], $roles('hebergement.residents.pmr'));
    }

    public function test_menu_hides_unavailable_modules(): void
    {
        $this->actingAs(new User(['role_id' => 2]), 'admin');
        $html = view('components.app-menu', ['activeMenu' => 'hebergement', 'activeSubMenu' => 'finances'])->render();
        $this->assertStringContainsString(route('admin.hebergement.paiements.index'), $html);
        $this->assertStringNotContainsString(route('admin.users.index'), $html);
        $this->assertStringNotContainsString(route('admin.parametrage.roles-permissions.index'), $html);
        $this->assertStringNotContainsString(route('admin.hebergement.parc-immobilier.index'), $html);
    }

    public function test_all_admin_templates_compile(): void
    {
        $compiler = app('blade.compiler');
        $files = \Illuminate\Support\Facades\File::allFiles(resource_path('views/admin'));
        foreach ($files as $file) {
            if (! str_contains($file->getContents(), '@adminroute')) {
                continue;
            }
            $compiled = $compiler->compileString($file->getContents());
            try {
                $this->assertIsArray(token_get_all($compiled, TOKEN_PARSE), $file->getPathname());
            } catch (\ParseError $error) {
                $this->fail($file->getPathname().': '.$error->getMessage());
            }
        }
    }
}
