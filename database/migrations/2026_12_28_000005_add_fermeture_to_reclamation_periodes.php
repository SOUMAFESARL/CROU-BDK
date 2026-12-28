<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Fermeture anticipée d'une période de réclamation : motif, auteur et date de fin prévue avant la fermeture. */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('reclamation_periodes', 'ferme_at')) {
            return;
        }
        Schema::table('reclamation_periodes', function (Blueprint $table) {
            $table->date('date_fin_initiale')->nullable();
            $table->text('motif_fermeture')->nullable();
            $table->timestamp('ferme_at')->nullable();
            $table->string('ferme_par', 150)->nullable();
            $table->string('ferme_par_nom', 150)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('reclamation_periodes', function (Blueprint $table) {
            $table->dropColumn(['date_fin_initiale', 'motif_fermeture', 'ferme_at', 'ferme_par', 'ferme_par_nom']);
        });
    }
};
