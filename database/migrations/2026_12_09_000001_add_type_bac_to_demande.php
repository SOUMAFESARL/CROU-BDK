<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Type de baccalauréat (`general` : note sur 400, `technique` : note sur 480), demandé à l'étape « Études » du formulaire
// public quand le niveau précédent est la Terminale (App\Support\TypeBac). Vide pour les demandes antérieures : enseignement général.
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('demande') && ! Schema::hasColumn('demande', 'type_bac')) {
            Schema::table('demande', function (Blueprint $t) {
                $t->string('type_bac', 20)->nullable()->after('num_table_bac');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('demande', 'type_bac')) {
            Schema::table('demande', fn (Blueprint $t) => $t->dropColumn('type_bac'));
        }
    }
};
