<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Droits de la page Paiements › « Remboursement de caution » : sous-module `hebergement.paiements.remboursements`
 * du module « Paiements des loyers » (désactiver les paiements désactive aussi les remboursements).
 * Idempotente. Accordés au rôle 1, et repris des droits des paiements pour les rôles qui ouvraient déjà la page :
 * `hebergement.paiements.view` → `view`, `hebergement.paiements.validate` → `traiter` et `verser`.
 */
return new class extends Migration
{
    private const PARENT = 'hebergement.paiements';

    private const MODULE = 'hebergement.paiements.remboursements';

    private const NOM = 'Remboursements de caution';

    private const ACTIONS = [
        'view' => 'Consulter les cautions versées, les demandes de remboursement et les reçus',
        'traiter' => 'Valider ou rejeter une demande de remboursement de caution',
        'verser' => 'Enregistrer le versement d’un remboursement de caution',
    ];

    /** Droit des paiements => droits du sous-module repris par les rôles qui l'ont. */
    private const REPRISE = [
        'hebergement.paiements.view' => ['view'],
        'hebergement.paiements.validate' => ['traiter', 'verser'],
    ];

    public function up(): void
    {
        DB::transaction(function () {
            $module = DB::table('modules')->where('slug', self::MODULE)->first();
            if (! $module) {
                $parent = DB::table('modules')->where('slug', self::PARENT)->first();
                $id = DB::table('modules')->insertGetId([
                    'slug' => self::MODULE, 'name' => self::NOM,
                    'parent_id' => $parent?->id, 'level' => $parent ? ((int) $parent->level + 1) : 0,
                    'actions' => '[]', 'is_active' => true, 'show_in_menu' => false, 'is_system' => true,
                    'created_at' => now(), 'updated_at' => now(),
                ]);
                $module = (object) ['id' => $id, 'name' => self::NOM, 'actions' => '[]'];
            }

            $actions = array_values(array_unique(array_merge(json_decode($module->actions ?: '[]', true) ?: [], array_keys(self::ACTIONS))));
            DB::table('modules')->where('id', $module->id)->update(['actions' => json_encode($actions), 'updated_at' => now()]);

            $ids = [];
            foreach (self::ACTIONS as $action => $libelle) {
                $slug = self::MODULE.'.'.$action;
                if (! DB::table('permissions')->where('slug', $slug)->exists()) {
                    DB::table('permissions')->insert([
                        'slug' => $slug, 'module_id' => $module->id,
                        'module' => $module->name, 'action' => $action,
                        'name' => $libelle, 'description' => $libelle.'.',
                        'created_at' => now(), 'updated_at' => now(),
                    ]);
                }
                $ids[$action] = DB::table('permissions')->where('slug', $slug)->value('id');
            }

            $accorder = function (int $role, array $actions) use ($ids) {
                foreach ($actions as $action) {
                    DB::table('role_permission')->insertOrIgnore([
                        'role_id' => $role, 'permission_id' => $ids[$action],
                        'created_at' => now(), 'updated_at' => now(),
                    ]);
                }
            };

            if (DB::table('roles')->where('id', 1)->exists()) {
                $accorder(1, array_keys(self::ACTIONS));
            }

            foreach (self::REPRISE as $source => $actions) {
                $roles = DB::table('role_permission')
                    ->join('permissions', 'permissions.id', '=', 'role_permission.permission_id')
                    ->where('permissions.slug', $source)
                    ->pluck('role_permission.role_id');
                foreach ($roles as $role) {
                    $accorder((int) $role, $actions);
                }
            }
        });
    }

    public function down(): void
    {
        // Les droits restent : ils peuvent avoir été attribués à des rôles personnalisés.
    }
};
