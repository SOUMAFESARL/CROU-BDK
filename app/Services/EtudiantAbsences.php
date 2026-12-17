<?php

namespace App\Services;

use App\Http\Services\AbsenceService;
use App\Models\AbsenceEtudiant;
use App\Models\Etudiant;
use Illuminate\Support\Facades\Schema;

/**
 * Page « Autorisation d'absence » de l'espace étudiant (Etudiant/Absences) : historique des demandes et formulaire. Les actions sont celles de etudiant\AbsenceController, qui revérifie tout (AbsenceService).
 */
class EtudiantAbsences
{
    public function __construct(private AbsenceService $service) {}

    public function props(Etudiant $etudiant): array
    {
        // Choix des filtres de la liste (appliqués à l'écran : toutes les demandes sont envoyées).
        $filtres = ['statuts' => AbsenceEtudiant::STATUTS, 'types' => AbsenceEtudiant::TYPES];
        if (! Schema::hasTable('absences_etudiants')) {
            return ['demandes' => [], 'filtres' => $filtres, 'formulaire' => null, 'blocage' => null];
        }

        $id = (string) $etudiant->getKey();
        $chambre = $this->service->sejour($id)?->chambre;

        return [
            // L'étudiant garde aussi les demandes supprimées par l'administration.
            'demandes' => AbsenceEtudiant::withTrashed()->where('etudiant_id', $id)->latest('created_at')->get()
                ->map(fn (AbsenceEtudiant $absence) => $this->presenter($absence))->all(),
            'filtres' => $filtres,
            'formulaire' => $chambre ? [
                'url' => route('etudiants.absences.store'),
                'nom' => $etudiant->name,
                ...AbsenceService::identifiants($etudiant),
                'chambre' => $chambre->numero_chambre,
                'residence' => collect([$chambre->batiment?->name, $chambre->cite?->name])->filter()->implode(' · ') ?: null,
                // Heure du serveur : le départ doit être postérieur.
                'maintenant' => now()->format('Y-m-d\TH:i'),
                'joursCourte' => AbsenceEtudiant::JOURS_COURTE,
                'types' => AbsenceEtudiant::TYPES,
            ] : null,
            'blocage' => $chambre ? null : 'Seul un étudiant logé en cité peut demander une autorisation d’absence.',
        ];
    }

    private function presenter(AbsenceEtudiant $absence): array
    {
        return [
            'id' => (string) $absence->getKey(),
            'numero' => $absence->numero,
            'deposeeLe' => $absence->created_at?->format('d/m/Y'),
            'depart' => $absence->date_depart->format('d/m/Y à H:i'),
            'retour' => $absence->date_retour->format('d/m/Y à H:i'),
            'duree' => $absence->duree(),
            'type' => AbsenceEtudiant::TYPES[$absence->type],
            'motif' => $absence->motif,
            'statut' => AbsenceService::statut($absence->statut),
            'decideeLe' => $absence->decide_at?->format('d/m/Y'),
            'commentaire' => $absence->commentaire_decision,
            'supprimeeLe' => $absence->deleted_at?->format('d/m/Y'),
            'motifSuppression' => $absence->trashed() ? $absence->motif_suppression : null,
            'urls' => [
                'fiche' => route('etudiants.absences.fiche', $absence->getKey()),
                'annuler' => $absence->statut === AbsenceEtudiant::EN_ATTENTE && ! $absence->trashed() ? route('etudiants.absences.annuler', $absence->getKey()) : null,
            ],
        ];
    }
}
