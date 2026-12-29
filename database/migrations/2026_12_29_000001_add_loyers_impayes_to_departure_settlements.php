<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Loyers impayés retranchés de la caution au décompte de sortie (null : décompte établi avant cette règle). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('departure_settlements', function (Blueprint $t) {
            $t->json('retenues_loyers')->nullable()->after('total_degradations');
            $t->decimal('total_loyers', 12, 2)->default(0)->after('retenues_loyers');
        });
    }

    public function down(): void
    {
        Schema::table('departure_settlements', fn (Blueprint $t) => $t->dropColumn(['retenues_loyers', 'total_loyers']));
    }
};
