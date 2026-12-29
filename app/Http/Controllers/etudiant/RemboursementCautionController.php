<?php

namespace App\Http\Controllers\etudiant;

use App\Http\Controllers\Controller;
use App\Http\Services\DecompteSortiePdf;
use App\Http\Services\RemboursementCautionService;
use App\Models\DepartureRequest;
use App\Models\RemboursementCaution;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Espace étudiant › Mes demandes › « Remboursement de caution » : dépôt de la demande lors du départ, validation du
 * remboursement après celle du service et reçu de remboursement (PDF). Le suivi est affiché par App\Services\EtudiantRemboursementCaution.
 */
class RemboursementCautionController extends Controller
{
    public function __construct(private RemboursementCautionService $remboursements) {}

    public function store(Request $request): RedirectResponse
    {
        // Aucune demande avant la signature de l'état des lieux de sortie par l'étudiant.
        $dossier = $this->remboursements->demander(Auth::guard('etudiant')->user(), $this->coordonnees($request), exigerSignature: true);

        return redirect()->route('etudiants.dashboard', ['section' => 'demandes', 'onglet' => 'caution'])
            ->with('success', 'Votre demande de remboursement de caution est enregistrée (réf. '.$dossier->reference.').');
    }

    /** Validation du remboursement par l'étudiant, une fois le montant validé par le service (« Valider le remboursement »). */
    public function valider(Request $request, string $id): RedirectResponse
    {
        $etudiant = Auth::guard('etudiant')->user();
        $dossier = RemboursementCaution::where('etudiant_id', $etudiant->getKey())->findOrFail($id);
        $dossier = $this->remboursements->confirmer($etudiant, $dossier, $this->coordonnees($request));

        return redirect()->route('etudiants.dashboard', ['section' => 'demandes', 'onglet' => 'caution'])
            ->with('success', 'Remboursement validé (réf. '.$dossier->reference.') : il vous sera remis en espèces.');
    }

    /** Refus du montant par l'étudiant, avec motif : le service réexamine le dossier. */
    public function refuser(Request $request, string $id): RedirectResponse
    {
        $donnees = $request->validate(
            ['motif_refus' => ['required', 'string', 'max:1000']],
            ['motif_refus.required' => 'Indiquez pourquoi vous refusez ce montant.', 'motif_refus.max' => 'Le motif ne peut pas dépasser 1 000 caractères.'],
        );
        $etudiant = Auth::guard('etudiant')->user();
        $dossier = RemboursementCaution::where('etudiant_id', $etudiant->getKey())->findOrFail($id);
        $dossier = $this->remboursements->refuser($etudiant, $dossier, $donnees['motif_refus']);

        return redirect()->route('etudiants.dashboard', ['section' => 'demandes', 'onglet' => 'caution'])
            ->with('success', 'Votre refus est enregistré (réf. '.$dossier->reference.') : le service de l’hébergement va réexaminer le montant.');
    }

    /**
     * Observations et engagement de l'étudiant, communs à la demande et à la validation. Le mode de versement n'est pas
     * demandé : l'administration rembourse en espèces.
     */
    private function coordonnees(Request $request): array
    {
        return $request->validate([
            'observations' => ['nullable', 'string', 'max:1000'],
            'certification' => ['accepted'],
        ], [
            'certification.accepted' => 'Confirmez avoir pris connaissance des conditions du remboursement.',
        ]);
    }

    /** Reçu de remboursement : affiché pour l'aperçu, enregistré avec ?telecharger=1. */
    public function recu(Request $request, string $id)
    {
        $dossier = RemboursementCaution::where('etudiant_id', Auth::guard('etudiant')->id())->findOrFail($id);

        return $this->remboursements->recu($dossier, $request->boolean('telecharger'));
    }

    /**
     * Décompte de sortie de l'étudiant : affiché pour l'aperçu, enregistré avec ?telecharger=1.
     * La route `etudiants.documents.settlement` (partagée avec l'API mobile) reste un téléchargement direct.
     */
    public function decompte(Request $request, string $id)
    {
        $depart = DepartureRequest::where('etudiant_id', Auth::guard('etudiant')->id())->findOrFail($id);

        return app(DecompteSortiePdf::class)->reponse($depart, $request->boolean('telecharger'));
    }
}
