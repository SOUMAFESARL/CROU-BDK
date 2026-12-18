<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Suppression d'un motif de clôture : suppression douce avec l'auteur et le motif (obligatoire) de la suppression.
 * `cle` devient nullable : elle est vidée à la suppression pour qu'un motif du même libellé puisse être recréé.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('motifs_cloture') || Schema::hasColumn('motifs_cloture', 'motif_suppression')) {
            return;
        }

        Schema::table('motifs_cloture', function (Blueprint $table) {
            $table->string('cle', 100)->nullable()->change();
            $table->string('supprime_par', 150)->nullable();
            $table->text('motif_suppression')->nullable();
            $table->softDeletes();
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('motifs_cloture') || ! Schema::hasColumn('motifs_cloture', 'motif_suppression')) {
            return;
        }

        Schema::table('motifs_cloture', function (Blueprint $table) {
            $table->dropSoftDeletes();
            $table->dropColumn(['supprime_par', 'motif_suppression']);
        });
    }
};
