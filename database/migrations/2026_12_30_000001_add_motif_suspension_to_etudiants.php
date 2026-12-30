<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Motif d'une suspension automatique du compte étudiant (App\Http\Services\CompteEtudiant, docs/notes/vie-etudiante.md).
 * Nul pour un compte actif ou suspendu par un agent : seule une suspension automatique est levée automatiquement.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('etudiants') || Schema::hasColumn('etudiants', 'motif_suspension')) {
            return;
        }

        Schema::table('etudiants', function (Blueprint $table) {
            $table->string('motif_suspension', 50)->nullable()->after('statut');
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('etudiants') && Schema::hasColumn('etudiants', 'motif_suspension')) {
            Schema::table('etudiants', function (Blueprint $table) {
                $table->dropColumn('motif_suspension');
            });
        }
    }
};
