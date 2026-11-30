<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
// Suspension d'une campagne (bouton « Suspendre » de la liste des campagnes) : date, motif et auteur.
// Une campagne suspendue ne propose plus le lien « Faire une demande d'hébergement » sur la page de connexion.
return new class extends Migration {
    public function up(): void {
        Schema::table('campagne', function (Blueprint $t) {
            if (!Schema::hasColumn('campagne', 'suspendue_at')) $t->dateTime('suspendue_at')->nullable();
            if (!Schema::hasColumn('campagne', 'motif_suspension')) $t->text('motif_suspension')->nullable();
            if (!Schema::hasColumn('campagne', 'suspendue_par')) $t->string('suspendue_par')->nullable();
        });
    }
    public function down(): void {
        Schema::table('campagne', function (Blueprint $t) {
            foreach (['suspendue_at', 'motif_suspension', 'suspendue_par'] as $colonne) {
                if (Schema::hasColumn('campagne', $colonne)) $t->dropColumn($colonne);
            }
        });
    }
};
