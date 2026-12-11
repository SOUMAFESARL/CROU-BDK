<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * L'accord du second étudiant est de nouveau exigé pour une permutation demandée par un étudiant
 * (docs/notes/reaffectations.md) : les permutations transmises au service sans cet accord, et pas encore traitées,
 * repassent « en attente d'accord » pour que l'autre étudiant puisse les accepter ou les refuser depuis son espace.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('reaffectations')) {
            return;
        }

        $ids = DB::table('reaffectations')
            ->where('type', 'permutation')->where('origine', 'etudiant')
            ->where('statut', 'en_attente')->whereNull('reponse_tiers_at')
            ->pluck('id_reaffectation');
        if ($ids->isEmpty()) {
            return;
        }

        DB::table('reaffectations')->whereIn('id_reaffectation', $ids)->update(['statut' => 'attente_accord', 'updated_at' => now()]);

        if (Schema::hasTable('reaffectation_etapes')) {
            DB::table('reaffectation_etapes')->insert($ids->map(fn ($id) => [
                'reaffectation_id' => $id,
                'statut' => 'attente_accord',
                'libelle' => 'Accord de l’autre étudiant demandé',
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
        // Pas de retour : la permutation attend la réponse de l'autre étudiant.
    }
};
