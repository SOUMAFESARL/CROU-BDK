<?php

namespace App\Http\Controllers\etudiant;

use App\Http\Controllers\Controller;
use App\Http\Services\RemboursementCautionService;
use App\Models\RemboursementCaution;
use App\Support\Telephone;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;

/**
 * Espace étudiant › Mes demandes › « Remboursement de caution » : dépôt de la demande lors du départ
 * et reçu de remboursement (PDF). Le suivi est affiché par App\Services\EtudiantRemboursementCaution.
 */
class RemboursementCautionController extends Controller
{
    public function __construct(private RemboursementCautionService $remboursements) {}

    public function store(Request $request): RedirectResponse
    {
        $etudiant = Auth::guard('etudiant')->user();
        Telephone::normaliserRequete($request, ['telephone_versement']);
        if ($request->filled('rib')) {
            $request->merge(['rib' => strtoupper(preg_replace('/\s+/', '', (string) $request->input('rib')))]);
        }
        $mode = (string) $request->input('mode_versement');

        $data = $request->validate([
            'mode_versement' => ['required', Rule::in(array_keys(RemboursementCaution::MODES))],
            'telephone_versement' => [Rule::requiredIf(in_array($mode, RemboursementCaution::MODES_MOBILES, true)), 'nullable', Telephone::regle()],
            'titulaire' => [Rule::requiredIf($mode !== 'especes'), 'nullable', 'string', 'max:150'],
            'banque' => [Rule::requiredIf($mode === 'virement'), 'nullable', 'string', 'max:150'],
            'rib' => [Rule::requiredIf($mode === 'virement'), 'nullable', 'regex:/^[A-Z0-9]{20,34}$/'],
            'observations' => ['nullable', 'string', 'max:1000'],
            'certification' => ['accepted'],
        ], [
            'mode_versement.required' => 'Choisissez comment vous souhaitez être remboursé.',
            'telephone_versement.required' => 'Indiquez le numéro du compte Mobile Money qui recevra le remboursement.',
            'titulaire.required' => 'Indiquez le nom du titulaire du compte.',
            'banque.required' => 'Indiquez le nom de votre banque.',
            'rib.required' => 'Indiquez votre RIB.',
            'rib.regex' => 'Le RIB doit contenir de 20 à 34 lettres et chiffres.',
            'certification.accepted' => 'Certifiez l’exactitude des informations de versement.',
        ]);

        $dossier = $this->remboursements->demander($etudiant, $data);

        return redirect()->route('etudiants.dashboard', ['section' => 'demandes', 'onglet' => 'caution'])
            ->with('success', 'Votre demande de remboursement de caution est enregistrée (réf. '.$dossier->reference.').');
    }

    public function recu(string $id)
    {
        $dossier = RemboursementCaution::where('etudiant_id', Auth::guard('etudiant')->id())->findOrFail($id);

        return $this->remboursements->recu($dossier);
    }
}
