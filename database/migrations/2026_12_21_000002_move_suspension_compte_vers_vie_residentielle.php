<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Le droit de suspendre ou réactiver le compte d'un étudiant passe du module « Résidents et contrats »
 * (`hebergement.residents.suspendre`) au module « Vie résidentielle » (`hebergement.vie-residentielle.suspendre`),
 * celui de la page Vie résidentielle › Vie étudiante où se trouve le bouton.
 * Le droit est renommé et non recréé : les rôles qui l'avaient le gardent. Idempotente.
 */
return new class extends Migration
{
    private const ANCIEN_MODULE = 'hebergement.residents';

    private const MODULE = 'hebergement.vie-residentielle';

    private const NOM = 'Vie résidentielle';

    private const ACTION = 'suspendre';

    private const LIBELLE = 'Suspendre/Réactiver';

    public function up(): void
    {
        DB::transaction(function () {
            $module = DB::table('modules')->where('slug', self::MODULE)->first();
            if (! $module) {
                $parent = DB::table('modules')->where('slug', 'hebergement')->value('id');
                $id = DB::table('modules')->insertGetId([
                    'slug' => self::MODULE, 'name' => self::NOM,
                    'parent_id' => $parent, 'level' => $parent ? 1 : 0,
                    'actions' => '["view"]', 'is_active' => true, 'show_in_menu' => false, 'is_system' => true,
                    'created_at' => now(), 'updated_at' => now(),
                ]);
                $module = (object) ['id' => $id, 'name' => self::NOM, 'actions' => '["view"]'];
            }

            $droit = [
                'slug' => self::MODULE.'.'.self::ACTION, 'module_id' => $module->id, 'module' => $module->name,
                'action' => self::ACTION, 'name' => self::LIBELLE,
                'description' => 'Suspendre ou réactiver le compte de connexion d’un étudiant (page Vie étudiante).', 'updated_at' => now(),
            ];
            $ancien = DB::table('permissions')->where('slug', self::ANCIEN_MODULE.'.'.self::ACTION)->value('id');
            $nouveau = DB::table('permissions')->where('slug', $droit['slug'])->value('id');
            if ($ancien && ! $nouveau) {
                DB::table('permissions')->where('id', $ancien)->update($droit);
                $nouveau = $ancien;
            } elseif ($ancien) {
                // Les deux existent : les rôles de l'ancien droit reçoivent le nouveau.
                foreach (DB::table('role_permission')->where('permission_id', $ancien)->pluck('role_id') as $role) {
                    DB::table('role_permission')->insertOrIgnore(['role_id' => $role, 'permission_id' => $nouveau, 'created_at' => now(), 'updated_at' => now()]);
                }
                DB::table('role_permission')->where('permission_id', $ancien)->delete();
                DB::table('permissions')->where('id', $ancien)->delete();
            } elseif (! $nouveau) {
                $nouveau = DB::table('permissions')->insertGetId($droit + ['created_at' => now()]);
            }
            // Droit déjà en place (base où il a été déplacé avant le changement de libellé) : libellé et module à jour.
            DB::table('permissions')->where('id', $nouveau)->update($droit);
            if (DB::table('roles')->where('id', 1)->exists()) {
                DB::table('role_permission')->insertOrIgnore(['role_id' => 1, 'permission_id' => $nouveau, 'created_at' => now(), 'updated_at' => now()]);
            }

            // Actions déclarées des deux modules (référentiel « Modules et actions »).
            $ancienModule = DB::table('modules')->where('slug', self::ANCIEN_MODULE)->first();
            if ($ancienModule) {
                $actions = array_values(array_diff(json_decode($ancienModule->actions ?: '[]', true) ?: [], [self::ACTION]));
                DB::table('modules')->where('id', $ancienModule->id)->update(['actions' => json_encode($actions), 'updated_at' => now()]);
            }
            $actions = array_values(array_unique([...(json_decode($module->actions ?: '[]', true) ?: []), self::ACTION]));
            DB::table('modules')->where('id', $module->id)->update(['actions' => json_encode($actions), 'updated_at' => now()]);
        });
    }

    public function down(): void
    {
        // Le droit reste dans « Vie résidentielle » : il peut avoir été attribué à des rôles personnalisés.
    }
};
