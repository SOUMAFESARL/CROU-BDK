<?php

namespace App\Http\Controllers\etudiant;

use App\Http\Controllers\Controller;
use App\Http\Services\AbsenceService;
use App\Models\AbsenceEtudiant;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;

/**
 * Demandes d'autorisation d'absence depuis l'espace étudiant (menu « Autorisation d'absence »,
 * docs/notes/absences-etudiants.md).
 */
class AbsenceController extends Controller
{
    public function __construct(private AbsenceService $service) {}

    public function store(Request $request): RedirectResponse
    {
        $donnees = $request->validate([
            'type' => ['required', Rule::in(array_keys(AbsenceEtudiant::TYPES))],
            'date_depart' => ['required', 'date_format:Y-m-d\TH:i', 'after:now'],
            'date_retour' => ['required', 'date_format:Y-m-d\TH:i', 'after:date_depart'],
            'motif' => ['required', 'string'],
        ], [
            'type.required' => 'Choisissez le type d’absence.',
            'type.in' => 'Choisissez le type d’absence.',
            'date_depart.required' => 'Indiquez la date et l’heure de départ.',
            'date_depart.date_format' => 'La date ou l’heure de départ n’est pas valide.',
            'date_depart.after' => 'Le départ doit être postérieur à maintenant : la demande se fait avant l’absence.',
            'date_retour.required' => 'Indiquez la date et l’heure de retour.',
            'date_retour.date_format' => 'La date ou l’heure de retour n’est pas valide.',
            'date_retour.after' => 'Le retour doit être postérieur au départ.',
            'motif.required' => 'Indiquez le motif de votre absence.',
        ]);
        $absence = $this->service->demander($request->user('etudiant'), $donnees);

        return $this->retour("Demande {$absence->numero} enregistrée.");
    }

    public function annuler(Request $request, string $absence): RedirectResponse
    {
        $absence = $this->trouver($request, $absence);
        $this->service->annuler($absence);

        return $this->retour("Demande {$absence->numero} annulée.");
    }

    /** Fiche de demande (PDF), que la demande soit en attente, accordée, rejetée, annulée ou supprimée par l'administration. */
    public function fiche(Request $request, string $absence): Response
    {
        return $this->service->fiche($this->trouver($request, $absence, true), true);
    }

    /** Uniquement les demandes de l'étudiant connecté. */
    private function trouver(Request $request, string $id, bool $avecSupprimees = false): AbsenceEtudiant
    {
        return AbsenceEtudiant::withTrashed($avecSupprimees)->where('etudiant_id', $request->user('etudiant')->getKey())->findOrFail($id);
    }

    private function retour(string $message): RedirectResponse
    {
        return redirect()
            ->route('etudiants.dashboard', ['section' => 'absences'])
            ->with('success', $message);
    }
}
