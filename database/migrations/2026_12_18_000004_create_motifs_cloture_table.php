<?php

use App\Models\MotifCloture;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Motifs de clôture, tous proposés dans « Libérer chambre » (paramètres de clôture, onglet « Motifs de clôture »).
 * `cle` (libellé sans casse, accents ni apostrophes) évite les doublons ; un motif saisi librement y est ajouté.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('motifs_cloture')) {
            return;
        }

        Schema::create('motifs_cloture', function (Blueprint $table) {
            $table->uuid('id_motif')->primary();
            $table->string('libelle', 100);
            $table->string('cle', 100)->unique();
            $table->string('created_by', 150)->nullable();
            $table->string('updated_by', 150)->nullable();
            $table->timestamps();
        });

        // Motifs proposés jusqu'ici (codes historiques des demandes de sortie).
        $maintenant = now();
        DB::table('motifs_cloture')->insert(collect(MotifCloture::CODES)->values()->map(fn (string $libelle) => [
            'id_motif' => (string) Str::uuid(),
            'libelle' => $libelle,
            'cle' => MotifCloture::cle($libelle),
            'created_at' => $maintenant,
            'updated_at' => $maintenant,
        ])->all());
    }

    public function down(): void
    {
        Schema::dropIfExists('motifs_cloture');
    }
};
