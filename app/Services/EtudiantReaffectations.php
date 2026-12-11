<?php

namespace App\Services;

use App\Http\Services\ReaffectationService;
use App\Models\AssignationChambre;
use App\Models\DepartureRequest;
use App\Models\Etudiant;
use App\Models\Reaffectation;
use Illuminate\Support\Facades\Schema;

/**
 * Onglet « Réaffectation / permutation » de la page « Mes demandes » (Etudiant/MesDemandes) :
 * demandes de permutation reçues (à accepter ou refuser), historique et formulaire de demande.
 * Les actions sont celles de etudiant\ReaffectationController, qui revérifie tout (ReaffectationService).
 */
class EtudiantReaffectations
{
    public function __construct(private ReaffectationService $service) {}

    public function props(Etudiant $etudiant): array
    {
        $id = (string) $etudiant->getKey();
        if (! Schema::hasTable('reaffectations')) {
            return ['demandes' => [], 'recues' => [], 'formulaire' => null, 'blocage' => null];
        }

        $demandes = Reaffectation::with(['etudiant', 'tiers', 'etapes', 'chambreOrigine.batiment', 'chambreOrigine.cite',
            'chambreTiers.batiment', 'chambreTiers.cite', 'chambreDestination.batiment', 'chambreDestination.cite'])
            ->where(fn ($q) => $q->where('etudiant_id', $id)->orWhere('etudiant_tiers_id', $id))
            ->latest('created_at')->get();
        // Permutations qui attendent la réponse de l'étudiant connecté.
        $recues = $demandes->filter(fn (Reaffectation $r) => $r->statut === Reaffectation::ATTENTE_ACCORD && $r->etudiant_tiers_id === $id);
        $enCours = $demandes->first(fn (Reaffectation $r) => $r->estOuverte() && $r->etudiant_id === $id);
        // Permutation en attente du service : visible par le second étudiant comme une demande en cours.
        $enCours ??= $demandes->first(fn (Reaffectation $r) => $r->statut === Reaffectation::EN_ATTENTE && $r->etudiant_tiers_id === $id);

        $assignation = AssignationChambre::with(['chambre.cite', 'chambre.batiment', 'lit'])->actives()
            ->where('etudiant_id', $id)->latest('date_assignation')->first();
        $sortieEnCours = Schema::hasTable('departure_requests')
            && DepartureRequest::where('etudiant_id', $id)->where('statut', 'en_attente')->exists();
        $blocage = match (true) {
            ! $assignation => 'Une chambre occupée est nécessaire pour demander une réaffectation ou une permutation.',
            $recues->isNotEmpty() => 'Répondez d’abord à la demande de permutation que vous avez reçue.',
            $enCours !== null => 'Vous avez déjà une demande en attente : attendez sa décision ou annulez-la pour en déposer une nouvelle.',
            $sortieEnCours => 'Vous avez une demande de sortie de chambre en cours : une réaffectation n’est pas possible pour le moment.',
            default => null,
        };
        $chambre = $assignation?->chambre;

        return [
            // Historique des demandes de l'étudiant (en attente comprises), hors permutations reçues à accepter ou refuser.
            'demandes' => $demandes->reject(fn (Reaffectation $r) => $recues->contains($r))
                ->map(fn (Reaffectation $r) => $this->presenter($r, $id))->values()->all(),
            'recues' => $recues->map(fn (Reaffectation $r) => $this->presenter($r, $id))->values()->all(),
            // Formulaire ouvert avec une chambre active, sans demande ouverte (déposée ou reçue) ni sortie en cours.
            'formulaire' => $assignation && ! $enCours && $recues->isEmpty() && ! $sortieEnCours ? [
                'url' => route('etudiants.reaffectations.store'),
                'nom' => $etudiant->name,
                'matricule' => $etudiant->matricule,
                'chambre' => $chambre?->numero_chambre,
                'residence' => collect([$chambre?->batiment?->name, $chambre?->cite?->name])->filter()->implode(' · ') ?: null,
                'lit' => $assignation->lit?->numero,
                'dateMin' => today()->addDay()->toDateString(),
                'motifs' => collect(Reaffectation::MOTIFS)->map(fn ($libelle, $code) => ['code' => $code, 'libelle' => $libelle])->values()->all(),
            ] : null,
            'blocage' => $blocage,
        ];
    }

    /** Statut simplifié pour l'étudiant (en attente, acceptée, rejetée, annulée), avec le détail de l'étape. */
    private function statut(string $statut): array
    {
        [$libelle, $ton, $detail] = match ($statut) {
            Reaffectation::ATTENTE_ACCORD => ['En attente', 'warning', 'Accord de l’autre étudiant attendu.'],
            Reaffectation::EN_ATTENTE => ['En attente', 'warning', null],
            Reaffectation::VALIDEE => ['Acceptée', 'success', null],
            Reaffectation::REJETEE => ['Rejetée', 'danger', 'Rejetée par le service Accueil et Logements.'],
            Reaffectation::REFUS_TIERS => ['Rejetée', 'danger', 'Refusée par l’autre étudiant.'],
            default => ['Annulée', 'neutral', null],
        };

        return ['code' => $statut, 'libelle' => $libelle, 'ton' => $ton, 'detail' => $detail];
    }

    private function presenter(Reaffectation $reaffectation, string $moi): array
    {
        $demandeur = $reaffectation->etudiant_id === $moi;
        $permutation = $reaffectation->type === Reaffectation::PERMUTATION;

        return [
            'id' => (string) $reaffectation->getKey(),
            'numero' => $reaffectation->numero,
            'type' => $reaffectation->type,
            'typeLibelle' => Reaffectation::TYPES[$reaffectation->type] ?? $reaffectation->type,
            'motif' => ReaffectationService::libelleMotif($reaffectation),
            'priseEnCharge' => ReaffectationService::libellePriseEnCharge($reaffectation),
            // Les précisions restent visibles du seul demandeur.
            'details' => $demandeur ? $reaffectation->details : null,
            'origine' => $reaffectation->origine,
            'demandeur' => $demandeur,
            'statut' => $this->statut($reaffectation->statut),
            'deposeeLe' => $reaffectation->created_at?->format('d/m/Y'),
            // Chambre de départ et chambre d'arrivée, vues par l'étudiant connecté.
            'chambreActuelle' => $this->service->libelleChambre($demandeur ? $reaffectation->chambreOrigine : $reaffectation->chambreTiers),
            'chambreProposee' => $permutation ? $this->service->libelleChambre($demandeur ? $reaffectation->chambreTiers : $reaffectation->chambreOrigine) : null,
            'chambreAttribuee' => $reaffectation->statut === Reaffectation::VALIDEE
                ? $this->service->libelleChambre($demandeur ? $reaffectation->chambreDestination : $reaffectation->chambreOrigine)
                : null,
            // Autre étudiant de la permutation (nom et matricule seulement).
            'autreEtudiant' => $permutation ? (fn ($autre) => $autre ? ['nom' => $autre->name, 'matricule' => $autre->matricule] : null)($demandeur ? $reaffectation->tiers : $reaffectation->etudiant) : null,
            'commentaireDecision' => $reaffectation->commentaire_decision,
            'executeeLe' => $reaffectation->execute_at?->format('d/m/Y'),
            'etapes' => $this->service->etapes($reaffectation, $moi),
            'urls' => [
                'annuler' => $demandeur && $reaffectation->estOuverte() ? route('etudiants.reaffectations.annuler', $reaffectation->getKey()) : null,
                'repondre' => ! $demandeur && $reaffectation->statut === Reaffectation::ATTENTE_ACCORD ? route('etudiants.reaffectations.repondre', $reaffectation->getKey()) : null,
            ],
        ];
    }
}
