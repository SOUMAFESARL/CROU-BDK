<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Rejouable : la table peut déjà exister sans que la migration soit enregistrée (MySQL n'annule pas un
        // CREATE TABLE quand la suite échoue, ou table importée à la main). Les PV déjà enregistrés sont conservés.
        if (! Schema::hasTable('commission_admission_pvs')) {
            Schema::create('commission_admission_pvs', function (Blueprint $table) {
                $table->id();
                $table->string('campagne_id', 150);
                $table->string('volet', 32);
                $table->string('reference', 150);
                $table->json('contenu');
                $table->unsignedInteger('demandes_validees');
                $table->unsignedInteger('demandes_en_attente');
                $table->unsignedInteger('demandes_en_echec');
                $table->string('valide_par', 150);
                $table->timestamp('created_at');
            });
        }

        if (! Schema::hasIndex('commission_admission_pvs', ['campagne_id', 'volet', 'created_at'])) {
            Schema::table('commission_admission_pvs', function (Blueprint $table) {
                $table->index(['campagne_id', 'volet', 'created_at']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('commission_admission_pvs');
    }
};
