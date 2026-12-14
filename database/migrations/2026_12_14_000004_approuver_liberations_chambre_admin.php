<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Une libération de chambre saisie par l'administration est désormais approuvée d'office : seule la demande de sortie
 * de l'étudiant attend une décision. Les libérations déjà saisies par un administrateur (`created_by` = un compte de
 * `users`) et encore en attente de décision sont approuvées, avec leur auteur et leur date de saisie comme décision.
 * Les demandes faites par l'étudiant (`created_by` = son identifiant) ne sont pas concernées.
 * Opération de données non réversible : down ne fait rien.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('departure_requests') || ! Schema::hasTable('users')
            || ! Schema::hasColumns('departure_requests', ['decision', 'date_decision', 'traite_par', 'created_by'])) {
            return;
        }

        DB::table('departure_requests')
            ->where('statut', 'en_attente')
            ->where(fn ($q) => $q->whereNull('decision')->orWhere('decision', 'en_attente'))
            ->whereNotNull('created_by')
            ->whereColumn('created_by', '!=', 'etudiant_id')
            ->whereIn('created_by', DB::table('users')->select('id_user'))
            ->orderBy('id_demande_sortie')
            ->get(['id_demande_sortie', 'created_by', 'created_at', 'date_demande'])
            ->each(fn ($demande) => DB::table('departure_requests')->where('id_demande_sortie', $demande->id_demande_sortie)->update([
                'decision' => 'approuvee',
                'motif_decision' => null,
                'date_decision' => $demande->created_at ?? $demande->date_demande ?? now(),
                'traite_par' => $demande->created_by,
            ]));
    }

    public function down(): void
    {
        // Données : rien à restaurer.
    }
};
