<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Droits manquants des actions d'administration (docs/notes/permissions-actions.md) :
 * - « Exporter » du journal d'activité, des utilisateurs, des équipements, des résidents, de la vie étudiante, des
 *   remboursements de caution et du reporting : ces exports suivaient le droit « Consulter ». Les rôles qui l'avaient reçoivent le
 *   droit d'exporter pour ne perdre aucun accès ; il se retire ensuite depuis « Rôles et permissions » ;
 * - consulter, créer, modifier et supprimer chaque référentiel (pays, régions, villes…), accordés au seul rôle 1 :
 *   les droits « Référentiels généraux » continuent d'ouvrir tous les référentiels.
 * Idempotente : un second passage ne rend pas un droit retiré entre-temps à un rôle.
 */
return new class extends Migration
{
    /** Module => [nom si le module manque, libellé du droit, droits de consultation repris]. */
    private const EXPORTS = [
        'activity' => ['Journal d’activité', 'Exporter le journal', ['activity.view']],
        'utilisateurs' => ['Utilisateurs', 'Exporter les utilisateurs', ['utilisateurs.view']],
        'hebergement.equipements' => ['Équipements', 'Exporter les équipements', ['hebergement.equipements.view']],
        'hebergement.residents' => ['Résidents et contrats', 'Exporter les résidents', ['hebergement.residents.view']],
        'hebergement.vie-residentielle' => ['Vie résidentielle', 'Exporter la vie étudiante', ['hebergement.residents.view', 'hebergement.admissions.history']],
        'hebergement.paiements.remboursements' => ['Remboursements de caution', 'Exporter les remboursements', ['hebergement.paiements.remboursements.view']],
        // Présent sur certaines bases (créé depuis « Gestion des modules ») : les affectations y restent telles quelles.
        'hebergement.reporting' => ['Reporting et statistiques', 'Exporter les rapports', ['hebergement.reporting.view']],
    ];

    private const REFERENTIELS = [
        'parametrage.countrie' => ['Pays', 'les pays'],
        'parametrage.region' => ['Régions', 'les régions'],
        'parametrage.ville' => ['Villes', 'les villes'],
        'parametrage.niveau' => ['Niveaux d’études', 'les niveaux d’études'],
        'parametrage.filiere' => ['Filières', 'les filières'],
        'parametrage.departement' => ['Départements', 'les départements'],
        'parametrage.type-utilisateur' => ['Types d’utilisateurs', 'les types d’utilisateurs'],
    ];

    private const ACTIONS = ['view' => 'Consulter', 'create' => 'Créer', 'update' => 'Modifier', 'delete' => 'Supprimer'];

    public function up(): void
    {
        DB::transaction(function () {
            foreach (self::EXPORTS as $module => [$nom, $libelle, $sources]) {
                $this->ajouter($module, $nom, 'export', $libelle, $sources);
            }
            foreach (self::REFERENTIELS as $module => [$nom, $objet]) {
                foreach (self::ACTIONS as $action => $verbe) {
                    $this->ajouter($module, $nom, $action, $verbe.' '.$objet);
                }
            }
        });
    }

    public function down(): void
    {
        // Les droits restent : ils peuvent avoir été attribués à des rôles personnalisés.
    }

    private function ajouter(string $slugModule, string $nom, string $action, string $libelle, array $sources = []): void
    {
        $slug = $slugModule.'.'.$action;
        if (DB::table('permissions')->where('slug', $slug)->exists()) {
            return;
        }

        $module = DB::table('modules')->where('slug', $slugModule)->first();
        if (! $module) {
            $parent = DB::table('modules')->where('slug', substr($slugModule, 0, (int) strrpos($slugModule, '.')))->value('id');
            $id = DB::table('modules')->insertGetId([
                'slug' => $slugModule, 'name' => $nom,
                'parent_id' => $parent, 'level' => substr_count($slugModule, '.'),
                'actions' => '[]', 'is_active' => true, 'show_in_menu' => false, 'is_system' => true,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            $module = (object) ['id' => $id, 'name' => $nom, 'actions' => '[]'];
        }

        $actions = array_values(array_unique([...(json_decode($module->actions ?: '[]', true) ?: []), $action]));
        DB::table('modules')->where('id', $module->id)->update(['actions' => json_encode($actions), 'updated_at' => now()]);

        $permission = DB::table('permissions')->insertGetId([
            'slug' => $slug, 'module_id' => $module->id,
            'module' => $module->name, 'action' => $action,
            'name' => $libelle, 'description' => $libelle,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $roles = DB::table('role_permission')
            ->join('permissions', 'permissions.id', '=', 'role_permission.permission_id')
            ->whereIn('permissions.slug', $sources)
            ->pluck('role_permission.role_id');
        if (DB::table('roles')->where('id', 1)->exists()) {
            $roles->push(1);
        }
        foreach ($roles->unique() as $role) {
            DB::table('role_permission')->insertOrIgnore([
                'role_id' => $role, 'permission_id' => $permission,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }
};
