<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** « Résidence » devient « cité » dans la description du module des documents légaux (seul texte concerné en base). */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('modules')->where('slug', 'parametrage.legal-documents')
            ->where('description', 'like', '%de la résidence%')
            ->update(['description' => DB::raw("REPLACE(description, 'de la résidence', 'de la cité')"), 'updated_at' => now()]);
    }

    public function down(): void
    {
        // Libellé seulement : rien à restaurer.
    }
};
