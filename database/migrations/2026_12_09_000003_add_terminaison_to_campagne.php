<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
// Terminaison anticipée d'une campagne (publication des listes définitives avant la date de clôture) : date, motif
// et auteur. La date de clôture (`periode_fin`) est ramenée à la veille de la terminaison.
return new class extends Migration {
    public function up(): void {
        Schema::table('campagne', function (Blueprint $t) {
            if (!Schema::hasColumn('campagne', 'terminee_at')) $t->dateTime('terminee_at')->nullable();
            if (!Schema::hasColumn('campagne', 'motif_terminaison')) $t->text('motif_terminaison')->nullable();
            if (!Schema::hasColumn('campagne', 'terminee_par')) $t->string('terminee_par')->nullable();
        });
    }
    public function down(): void {
        Schema::table('campagne', function (Blueprint $t) {
            foreach (['terminee_at', 'motif_terminaison', 'terminee_par'] as $colonne) {
                if (Schema::hasColumn('campagne', $colonne)) $t->dropColumn($colonne);
            }
        });
    }
};
