<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Date de la dernière modification d'une annonce déjà publiée, signalée à l'étudiant (« Modifiée »).
 * `updated_at` ne convient pas : il change aussi à chaque « J'aime ». Vide pour les modifications antérieures.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('annonces') || Schema::hasColumn('annonces', 'date_modification')) {
            return;
        }

        Schema::table('annonces', function (Blueprint $table) {
            $table->dateTime('date_modification')->nullable();
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('annonces') && Schema::hasColumn('annonces', 'date_modification')) {
            Schema::table('annonces', function (Blueprint $table) {
                $table->dropColumn('date_modification');
            });
        }
    }
};
