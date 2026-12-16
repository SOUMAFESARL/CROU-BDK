<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Annonces ouvertes par chaque étudiant : celles qui n'y figurent pas sont « non lues » (badge du menu étudiant). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('annonce_lectures', function (Blueprint $table) {
            $table->id();
            $table->string('annonce_id', 64)->index();
            $table->string('etudiant_id', 64)->index();
            $table->timestamps();
            $table->unique(['annonce_id', 'etudiant_id'], 'annonce_lecture_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('annonce_lectures');
    }
};
