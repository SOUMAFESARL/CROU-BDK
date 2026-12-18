<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Demande par dérogation (docs/notes/demande-par-derogation.md) : intégration d'un étudiant qui n'a déposé aucune demande,
 * après la clôture des dépôts, saisie par un agent ou par l'étudiant depuis un lien temporaire.
 *
 * - `admission_derogations.type` : `recevabilite` (bouton « Déroger » d'une demande déposée) ou `integration` (demande
 *   par dérogation) ; `etape` : niveau du volet à la dérogation (`provisoire`, `commission`, `publiee`).
 * - `liens_demande_derogation` : liens temporaires envoyés aux étudiants (empreinte du jeton seulement).
 * - Droits `hebergement.admissions.derogations.demande` et `.lien`, accordés au seul rôle 1.
 *
 * Idempotente.
 */
return new class extends Migration
{
    private const MODULE = 'hebergement.admissions.derogations';

    private const ACTIONS = [
        'demande' => 'Saisir une demande par dérogation (étudiant sans demande)',
        'lien' => 'Envoyer un lien de demande par dérogation à un étudiant',
    ];

    public function up(): void
    {
        if (Schema::hasTable('admission_derogations')) {
            Schema::table('admission_derogations', function (Blueprint $table) {
                if (! Schema::hasColumn('admission_derogations', 'type')) {
                    $table->string('type', 20)->default('recevabilite')->index();
                }
                if (! Schema::hasColumn('admission_derogations', 'etape')) {
                    $table->string('etape', 20)->nullable();
                }
            });
        }

        if (! Schema::hasTable('liens_demande_derogation')) {
            Schema::create('liens_demande_derogation', function (Blueprint $table) {
                $table->uuid('id')->primary();
                $table->string('campagne_id', 36)->index();
                $table->string('volet', 16);
                // Réadmission : l'ancien résident désigné par l'agent ; admission : aucun (le formulaire identifie l'étudiant).
                $table->string('etudiant_id', 36)->nullable()->index();
                $table->string('destinataire_nom', 150);
                $table->string('destinataire_telephone', 30)->nullable();
                $table->string('destinataire_email', 150)->nullable();
                $table->text('motif');
                $table->string('jeton', 64)->unique();
                $table->dateTime('expire_at');
                $table->dateTime('utilise_at')->nullable();
                $table->string('demande_id', 36)->nullable();
                $table->dateTime('revoque_at')->nullable();
                $table->string('revoque_par', 36)->nullable();
                $table->string('cree_par', 36)->nullable();
                $table->string('cree_par_nom', 150)->nullable();
                $table->json('envois')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('modules') || ! Schema::hasTable('permissions')) {
            return;
        }
        DB::transaction(function () {
            $module = DB::table('modules')->where('slug', self::MODULE)->first();
            if (! $module) {
                $parent = DB::table('modules')->where('slug', 'hebergement.admissions')->value('id');
                $id = DB::table('modules')->insertGetId([
                    'slug' => self::MODULE, 'name' => 'Dérogations d’admission',
                    'parent_id' => $parent, 'level' => $parent ? 2 : 0,
                    'actions' => '[]', 'is_active' => true, 'show_in_menu' => false, 'is_system' => true,
                    'created_at' => now(), 'updated_at' => now(),
                ]);
                $module = (object) ['id' => $id, 'name' => 'Dérogations d’admission', 'actions' => '[]'];
            }
            $actions = array_values(array_unique(array_merge(json_decode($module->actions ?: '[]', true) ?: [], array_keys(self::ACTIONS))));
            DB::table('modules')->where('id', $module->id)->update(['actions' => json_encode($actions), 'updated_at' => now()]);
            foreach (self::ACTIONS as $action => $libelle) {
                $slug = self::MODULE.'.'.$action;
                if (! DB::table('permissions')->where('slug', $slug)->exists()) {
                    DB::table('permissions')->insert([
                        'slug' => $slug, 'module_id' => $module->id, 'module' => $module->name, 'action' => $action,
                        'name' => $libelle, 'description' => $libelle.'.', 'created_at' => now(), 'updated_at' => now(),
                    ]);
                }
                if (Schema::hasTable('role_permission') && DB::table('roles')->where('id', 1)->exists()) {
                    DB::table('role_permission')->insertOrIgnore([
                        'role_id' => 1, 'permission_id' => DB::table('permissions')->where('slug', $slug)->value('id'),
                        'created_at' => now(), 'updated_at' => now(),
                    ]);
                }
            }
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('liens_demande_derogation');
        // Les droits et les colonnes restent : ils peuvent avoir été attribués ou renseignés.
    }
};
