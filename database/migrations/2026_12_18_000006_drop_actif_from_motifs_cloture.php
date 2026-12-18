<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Tous les motifs de clôture sont proposés dans « Libérer chambre » : la colonne `actif` (proposé / masqué) est retirée. */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('motifs_cloture') && Schema::hasColumn('motifs_cloture', 'actif')) {
            Schema::table('motifs_cloture', function (Blueprint $table) {
                $table->dropColumn('actif');
            });
        }
    }

    public function down(): void
    {
        // Colonne abandonnée : rien à restaurer.
    }
};
