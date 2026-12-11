<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Précisions d'une demande de réaffectation ou de permutation (docs/notes/reaffectations.md) :
 * - `motif_precision` : obligatoire quand le motif est « Autre motif » ;
 * - `prise_en_charge` (`immediate` ou `date`) et `date_souhaitee` : quand l'étudiant souhaite changer de chambre.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('reaffectations')) {
            return;
        }
        Schema::table('reaffectations', function (Blueprint $table) {
            if (! Schema::hasColumn('reaffectations', 'motif_precision')) {
                $table->string('motif_precision', 150)->nullable()->after('motif');
            }
            if (! Schema::hasColumn('reaffectations', 'prise_en_charge')) {
                $table->string('prise_en_charge', 20)->nullable()->after('details');
            }
            if (! Schema::hasColumn('reaffectations', 'date_souhaitee')) {
                $table->date('date_souhaitee')->nullable()->after('prise_en_charge');
            }
        });
    }

    public function down(): void
    {
        foreach (['date_souhaitee', 'prise_en_charge', 'motif_precision'] as $colonne) {
            if (Schema::hasColumn('reaffectations', $colonne)) {
                Schema::table('reaffectations', fn (Blueprint $table) => $table->dropColumn($colonne));
            }
        }
    }
};
