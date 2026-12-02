<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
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
            $table->index(['campagne_id', 'volet', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('commission_admission_pvs');
    }
};
