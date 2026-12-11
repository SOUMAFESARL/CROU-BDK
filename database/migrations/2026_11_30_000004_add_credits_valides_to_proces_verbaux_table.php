<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Procès-verbaux : nombre de crédits validés sur l'année (sur 60). Nullable : les listes importées avant cette colonne
 * n'ont pas l'information (docs/notes/proces-verbaux.md).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('proces_verbaux') && ! Schema::hasColumn('proces_verbaux', 'credits_valides')) {
            Schema::table('proces_verbaux', function (Blueprint $t) {
                $t->unsignedTinyInteger('credits_valides')->nullable()->after('pourcentage_ue');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('proces_verbaux', 'credits_valides')) {
            Schema::table('proces_verbaux', fn (Blueprint $t) => $t->dropColumn('credits_valides'));
        }
    }
};
