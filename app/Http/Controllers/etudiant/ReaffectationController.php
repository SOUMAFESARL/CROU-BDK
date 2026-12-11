<?php

namespace App\Http\Controllers\etudiant;

use App\Http\Controllers\Controller;
use App\Http\Services\ReaffectationService;
use App\Models\Reaffectation;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Demandes de réaffectation et de permutation de chambre depuis l'espace étudiant
 * (onglet « Réaffectation / permutation » de « Mes demandes », docs/notes/reaffectations.md).
 */
class ReaffectationController extends Controller
{
    public function __construct(private ReaffectationService $service) {}

    public function store(Request $request): RedirectResponse
    {
        $donnees = $request->validate([
            'type' => ['required', Rule::in(array_keys(Reaffectation::TYPES))],
            'motif' => ['required', Rule::in(array_keys(Reaffectation::MOTIFS))],
            'motif_precision' => ['nullable', 'required_if:motif,autre', 'string', 'max:150'],
            'details' => ['required', 'string', 'min:10', 'max:2000'],
            'prise_en_charge' => ['required', Rule::in(array_keys(Reaffectation::PRISES_EN_CHARGE))],
            'date_souhaitee' => ['nullable', 'required_if:prise_en_charge,date', 'date_format:Y-m-d', 'after:today'],
            'matricule_tiers' => ['nullable', 'required_if:type,'.Reaffectation::PERMUTATION, 'string', 'max:50'],
            'engagement' => ['accepted'],
        ], [
            'type.required' => 'Choisissez le type de demande.',
            'type.in' => 'Le type de demande choisi n’est pas valide.',
            'motif.required' => 'Choisissez le motif de la demande.',
            'motif.in' => 'Le motif choisi n’est pas valide.',
            'motif_precision.required_if' => 'Précisez le motif de la demande.',
            'motif_precision.max' => 'La précision du motif ne doit pas dépasser 150 caractères.',
            'prise_en_charge.required' => 'Indiquez quand vous souhaitez changer de chambre.',
            'prise_en_charge.in' => 'Le choix de la prise en charge n’est pas valide.',
            'date_souhaitee.required_if' => 'Choisissez la date de prise en charge souhaitée.',
            'date_souhaitee.date_format' => 'La date de prise en charge n’est pas valide.',
            'date_souhaitee.after' => 'La date de prise en charge doit être postérieure à aujourd’hui.',
            'details.required' => 'Expliquez votre situation.',
            'details.min' => 'Expliquez votre situation en au moins 10 caractères.',
            'details.max' => 'L’explication ne doit pas dépasser 2 000 caractères.',
            'matricule_tiers.required_if' => 'Indiquez le matricule de l’étudiant avec qui vous souhaitez permuter.',
            'matricule_tiers.max' => 'Le matricule ne doit pas dépasser 50 caractères.',
            'engagement.accepted' => 'Vous devez certifier l’exactitude des informations fournies.',
        ]);

        $reaffectation = $this->service->demander($request->user('etudiant'), $donnees);

        return $this->retour($reaffectation->type === Reaffectation::PERMUTATION
            ? "Demande {$reaffectation->numero} enregistrée : l’autre étudiant doit maintenant l’accepter depuis son espace."
            : "Demande {$reaffectation->numero} enregistrée : elle sera étudiée par le service Accueil et Logements.");
    }

    /** Réponse du second étudiant à une demande de permutation. */
    public function repondre(Request $request, Reaffectation $reaffectation): RedirectResponse
    {
        $donnees = $request->validate([
            'decision' => ['required', Rule::in(['accepter', 'refuser'])],
            'commentaire' => ['nullable', 'string', 'max:1000'],
        ], [
            'decision.required' => 'Choisissez votre réponse.',
            'decision.in' => 'La réponse choisie n’est pas valide.',
            'commentaire.max' => 'Le commentaire ne doit pas dépasser 1 000 caractères.',
        ]);
        $accepte = $donnees['decision'] === 'accepter';
        $this->service->repondre($reaffectation, $request->user('etudiant'), $accepte, $donnees['commentaire'] ?? null);

        return $this->retour($accepte
            ? 'Vous avez accepté la permutation : la demande est transmise au service Accueil et Logements.'
            : 'Vous avez refusé la permutation.');
    }

    public function annuler(Request $request, Reaffectation $reaffectation): RedirectResponse
    {
        $this->service->annuler($reaffectation, $request->user('etudiant'));

        return $this->retour("Demande {$reaffectation->numero} annulée.");
    }

    private function retour(string $message): RedirectResponse
    {
        return redirect()
            ->route('etudiants.dashboard', ['section' => 'demandes', 'onglet' => 'reaffectation'])
            ->with('success', $message);
    }
}
