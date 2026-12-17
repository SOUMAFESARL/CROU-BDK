<?php

use App\Services\ActivityJournal;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Journal d'activité : description de l'opération (« Modification d'une campagne : Admission 2026-2027 »)
 * et résultat. Les anciennes lignes sont décrites à partir de leur route ; leur résultat reste inconnu
 * (`success` nul) car une redirection 302/303 était enregistrée aussi bien pour un échec que pour un succès.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('activity_logs', function (Blueprint $table) {
            $table->string('description', 500)->nullable()->after('action');
            $table->boolean('success')->nullable()->after('status_code');
        });

        app(ActivityJournal::class)->completerAnciennesLignes();
    }

    public function down(): void
    {
        Schema::table('activity_logs', function (Blueprint $table) {
            $table->dropColumn(['description', 'success']);
        });
    }
};
