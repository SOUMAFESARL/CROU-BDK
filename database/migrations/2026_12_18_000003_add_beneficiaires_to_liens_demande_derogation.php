<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lien de demande par dérogation pour un ou plusieurs étudiants (docs/notes/demande-par-derogation.md) : l'agent ne
 * saisit plus le nom ni les coordonnées du destinataire, mais le matricule ou le numéro de table de chaque étudiant
 * autorisé. L'étudiant donne ce numéro avant que le formulaire s'ouvre ; chaque numéro sert une fois.
 *
 * - `liens_demande_derogation.destinataire_nom` devient facultatif ; `plusieurs` : lien partagé par plusieurs étudiants.
 * - `liens_demande_derogation_beneficiaires` : numéros autorisés, ancien résident retrouvé (réadmission), utilisation.
 *
 * Idempotente.
 */
return new class extends Migration
{
    private const INDEX_UNIQUE = 'liens_derogation_benef_lien_identifiant_unique';

    public function up(): void
    {
        if (Schema::hasTable('liens_demande_derogation')) {
            Schema::table('liens_demande_derogation', function (Blueprint $table) {
                $table->string('destinataire_nom', 150)->nullable()->change();
                if (! Schema::hasColumn('liens_demande_derogation', 'plusieurs')) {
                    $table->boolean('plusieurs')->default(false);
                }
            });
        }

        if (! Schema::hasTable('liens_demande_derogation_beneficiaires')) {
            Schema::create('liens_demande_derogation_beneficiaires', function (Blueprint $table) {
                $table->uuid('id')->primary();
                $table->string('lien_id', 36)->index();
                // Matricule ou numéro de table, en majuscules et sans espace.
                $table->string('identifiant', 50);
                // Réadmission : ancien résident retrouvé d'après le numéro à la création du lien.
                $table->string('etudiant_id', 36)->nullable();
                $table->dateTime('utilise_at')->nullable();
                $table->string('demande_id', 36)->nullable();
                $table->timestamps();
            });
        }

        // Nom court : le nom généré dépasse les 64 caractères admis par MySQL. Ajouté à part pour reprendre une table
        // créée par une exécution précédente interrompue avant l'index.
        if (! Schema::hasIndex('liens_demande_derogation_beneficiaires', self::INDEX_UNIQUE)) {
            Schema::table('liens_demande_derogation_beneficiaires', fn (Blueprint $table) => $table->unique(['lien_id', 'identifiant'], self::INDEX_UNIQUE));
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('liens_demande_derogation_beneficiaires');
        if (Schema::hasColumn('liens_demande_derogation', 'plusieurs')) {
            Schema::table('liens_demande_derogation', fn (Blueprint $table) => $table->dropColumn('plusieurs'));
        }
    }
};
