<?php

namespace App\Http\Services;

use App\Models\Etudiant;

/**
 * Suspension automatique du compte de connexion d'un étudiant (docs/notes/vie-etudiante.md) : `etudiants.statut` = 0, comme
 * la suspension par un agent (Vie étudiante), avec un motif qui l'en distingue.
 */
class CompteEtudiant
{
    /** Caution remboursée après la sortie : l'étudiant n'a plus accès à son espace. */
    public const CAUTION_REMBOURSEE = 'caution_remboursee';

    public const MOTIFS = [
        self::CAUTION_REMBOURSEE => 'Caution remboursée',
    ];

    /** À appeler dans la transaction du versement. Un compte déjà suspendu par un agent garde sa suspension. */
    public function suspendreApresRemboursement(string $etudiantId): void
    {
        $etudiant = Etudiant::whereKey($etudiantId)->lockForUpdate()->first();
        if (! $etudiant || ($etudiant->statut !== null && (int) $etudiant->statut !== 1)) {
            return;
        }

        $etudiant->forceFill(['statut' => 0, 'motif_suspension' => self::CAUTION_REMBOURSEE])->save();
    }

    /** Étudiant relogé : lève la suspension due au remboursement de sa caution, jamais celle décidée par un agent. */
    public function rouvrirApresAttribution(Etudiant $etudiant): void
    {
        if ($etudiant->motif_suspension !== self::CAUTION_REMBOURSEE) {
            return;
        }

        $etudiant->forceFill(['statut' => 1, 'motif_suspension' => null])->save();
    }
}
