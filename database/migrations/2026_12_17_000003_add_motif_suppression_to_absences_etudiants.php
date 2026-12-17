<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Motif donné par l'administrateur qui supprime une demande d'absence (docs/notes/absences-etudiants.md).
 * Nul pour les demandes supprimées avant cette règle.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('absences_etudiants') || Schema::hasColumn('absences_etudiants', 'motif_suppression')) {
            return;
        }

        Schema::table('absences_etudiants', function (Blueprint $table) {
            $table->text('motif_suppression')->nullable()->after('supprime_par');
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('absences_etudiants') && Schema::hasColumn('absences_etudiants', 'motif_suppression')) {
            Schema::table('absences_etudiants', function (Blueprint $table) {
                $table->dropColumn('motif_suppression');
            });
        }
    }
};
