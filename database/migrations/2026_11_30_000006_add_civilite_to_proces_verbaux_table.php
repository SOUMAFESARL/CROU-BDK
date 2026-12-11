<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Procès-verbaux : civilité de l'étudiant (« Homme » ou « Femme », libellés de la table `genre`). Nullable : les listes
 * importées avant cette colonne n'ont pas l'information (docs/notes/proces-verbaux.md).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('proces_verbaux') && ! Schema::hasColumn('proces_verbaux', 'civilite')) {
            Schema::table('proces_verbaux', function (Blueprint $t) {
                $t->string('civilite', 10)->nullable()->after('matricule');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('proces_verbaux', 'civilite')) {
            Schema::table('proces_verbaux', fn (Blueprint $t) => $t->dropColumn('civilite'));
        }
    }
};
