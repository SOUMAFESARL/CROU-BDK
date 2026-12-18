<?php
namespace App\Http\Controllers\admin\immobilier\campagnes_admission;

use App\Http\Controllers\Controller;
use App\Http\Services\AdmissionDerogationService;
use App\Http\Services\DemandeParDerogation;
use Illuminate\Http\Request;

class AdmissionDerogationController extends Controller
{
    /**
     * Bouton « Déroger » de la fiche du dossier : la demande non retenue est rendue recevable (motif obligatoire), puis
     * placée selon le niveau de son volet (liste provisoire, liste définitive ou « Admis à loger »).
     */
    public function store(Request $request, string $student, AdmissionDerogationService $service)
    {
        $data = $request->validate(['motif' => 'required|string|max:2000'], [
            'motif.required' => 'Le motif de la dérogation est obligatoire.',
            'motif.max' => 'Le motif ne doit pas dépasser 2 000 caractères.',
        ]);
        $resultat = $service->deroger(auth('admin')->user(), $student, $data['motif']);

        return back()->with('success', match ($resultat['etape']) {
            DemandeParDerogation::COMMISSION => 'Demande dérogée : elle passe dans la liste définitive (Demandes validées), hors classement. Elle sera admise à loger à la publication.',
            DemandeParDerogation::PUBLIEE => 'Demande dérogée : l’étudiant est admis à loger (paiement, puis attribution d’une chambre). Les règles de disponibilité et de capacité restent applicables.',
            default => 'Demande dérogée : elle passe en tête de la liste provisoire. Les règles de disponibilité et de capacité restent applicables.',
        });
    }

    /** Décision sur une dérogation demandée avant le bouton « Déroger » (ancien circuit à deux responsables). */
    public function decide(Request $request, string $derogation, AdmissionDerogationService $service)
    {
        $data = $request->validate(['decision' => 'required|in:approve,reject', 'reason' => 'required|string|max:2000']);
        $service->decide(auth('admin')->user(), $derogation, $data['decision'] === 'approve', $data['reason']);
        return back()->with('success', $data['decision'] === 'approve'
            ? 'Dérogation approuvée : la demande devient recevable. Les règles de disponibilité et de capacité restent applicables.'
            : 'Dérogation refusée.');
    }
}
