<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Fréquentation de la plateforme : une ligne par personne et par heure de présence (App\Services\Frequentation). */
return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('visites')) {
            return;
        }

        Schema::create('visites', function (Blueprint $table) {
            $table->id();
            $table->dateTime('heure');
            // `admin:<id>` ou `student:<id>` pour une personne connectée, sinon l'identifiant du navigateur.
            $table->string('visiteur', 170);
            $table->uuid('navigateur');
            $table->boolean('connecte')->default(false);
            // Dernière activité ; vide après une déconnexion.
            $table->dateTime('vu_a')->nullable();

            $table->unique(['heure', 'visiteur']);
            $table->index(['navigateur', 'heure']);
            $table->index(['connecte', 'vu_a']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('visites');
    }
};
