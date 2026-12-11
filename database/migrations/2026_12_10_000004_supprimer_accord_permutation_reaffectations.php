<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Le circuit des permutations ne demande plus l'accord du second étudiant (docs/notes/reaffectations.md) :
 * les demandes encore « en attente d'accord » sont transmises au service Accueil et Logements.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('reaffectations')) {
            return;
        }

        $ids = DB::table('reaffectations')->where('statut', 'attente_accord')->pluck('id_reaffectation');
        if ($ids->isEmpty()) {
            return;
        }

        DB::table('reaffectations')->whereIn('id_reaffectation', $ids)->update(['statut' => 'en_attente', 'updated_at' => now()]);

        if (Schema::hasTable('reaffectation_etapes')) {
            DB::table('reaffectation_etapes')->insert($ids->map(fn ($id) => [
                'reaffectation_id' => $id,
                'statut' => 'en_attente',
                'libelle' => 'Transmise au service (accord de l’autre étudiant non requis)',
                'acteur_type' => 'systeme',
                'acteur_id' => null,
                'auteur_nom' => 'Système',
                'commentaire' => null,
                'created_at' => now(),
            ])->all());
        }
    }

    public function down(): void
    {
        // Pas de retour possible : l'étape d'accord n'existe plus dans le circuit.
    }
};
