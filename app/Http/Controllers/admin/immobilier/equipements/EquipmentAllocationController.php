<?php

namespace App\Http\Controllers\admin\immobilier\equipements;

use App\Http\Controllers\Controller;
use App\Models\EquipementAffectation;
use App\Services\EquipementAffectationsListe;
use App\Services\EquipmentAllocationService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use App\Services\AdminAccess;
use App\Support\SimpleXlsx;

class EquipmentAllocationController extends Controller
{
    /** L'ancienne page « Affectations au parc » est l'onglet « Équipements affectés » de « Gestion de stocks » (filtres conservés). */
    public function index(Request $request)
    {
        return redirect()->route('admin.hebergement.equipements.index', ['onglet' => 'affectations'] + $request->query());
    }

    public function pdf(Request $request, AdminAccess $access, EquipementAffectationsListe $liste)
    {
        return $this->exporter($request, $access, $liste, 'pdf');
    }

    public function excel(Request $request, AdminAccess $access, EquipementAffectationsListe $liste)
    {
        return $this->exporter($request, $access, $liste, 'excel');
    }

    /**
     * Export de la liste affichée (statut, état, cité et recherche en cours) : classeur Excel téléchargé,
     * ou PDF à imprimer ouvert dans le navigateur (vue `pdf.liste-provisoire`, A4 paysage).
     */
    private function exporter(Request $request, AdminAccess $access, EquipementAffectationsListe $liste, string $format)
    {
        abort_unless($access->allows($request->user('admin'), "admin.hebergement.equipements.affectations.{$format}"), 403);

        [$query, $filters, $statut] = $liste->filtrer($request);
        $affectations = $query->get();
        $entetes = ['N°', 'Équipement', 'Cité', 'Bâtiment', 'Chambre', 'Quantité', 'État', 'Affecté le', 'Retourné le'];
        $lignes = $affectations->map(fn (EquipementAffectation $item, int $index) => [
            $index + 1,
            $item->equipement?->name,
            $item->cite?->name,
            $item->batiment?->name ?? $item->batiment?->code,
            $item->chambre?->numero_chambre,
            (int) $item->quantite,
            match ($item->etat) {
                'bon' => 'Bon',
                'moyen' => 'Moyen',
                'defectueux' => 'Défectueux',
                default => $item->etat,
            },
            $item->created_at?->format('d/m/Y'),
            $item->returned_at?->format('d/m/Y à H:i'),
        ])->all();

        if ($format === 'excel') {
            $classeur = SimpleXlsx::download('liste-des-affectations.xlsx', 'Affectations', $entetes, $lignes);
            $classeur->headers->set('Cache-Control', 'private, no-store');

            return $classeur;
        }

        return \Barryvdh\DomPDF\Facade\Pdf::loadView('pdf.liste-provisoire', [
            'titre' => 'Liste des affectations au parc',
            'resume' => 'affectation(s)',
            'precisions' => match ($statut) {
                'retournees' => 'Matériel retourné au magasin',
                'a_reparer' => 'Matériel à remettre en état',
                default => 'Matériel affecté au parc',
            }.match ($filters['etat']) {
                'bon' => ' · état bon',
                'moyen' => ' · état moyen',
                'defectueux' => ' · état défectueux',
                default => '',
            },
            'entetes' => $entetes,
            'lignes' => $lignes,
            'vide' => 'Aucune affectation pour les filtres sélectionnés.',
            'pied' => 'Quantité totale de la sélection : '.number_format($affectations->sum('quantite'), 0, ',', ' ').' unité(s).',
        ])->setPaper('a4', 'landscape')->stream('liste-des-affectations.pdf')
            ->header('Cache-Control', 'private, no-store');
    }

    public function store(Request $request, EquipmentAllocationService $service)
    {
        $data = $request->validate([
            'equipement_id' => 'required|string|max:150', 'cite_id' => 'required|string|max:150',
            'batiment_id' => 'nullable|string|max:150', 'chambre_id' => 'nullable|string|max:150',
            'quantite' => 'required|integer|min:1|max:1000000', 'etat' => 'required|in:bon,moyen,defectueux', 'notes' => 'nullable|string|max:2000',
        ]);
        $count = $service->allocateToLocation($data, Auth::guard('admin')->user()?->getKey());
        return back()->with('success', 'Sortie de stock enregistrée pour '.$count.' chambre(s).');
    }
    public function update(Request $request, EquipementAffectation $affectation)
    {
        $data = $request->validate(['etat' => 'required|in:bon,moyen,defectueux']);
        $changed = EquipementAffectation::whereKey($affectation->id)->whereNull('returned_at')->update($data);
        abort_unless($changed, 409, 'Cette affectation a déjà été retournée.');
        return back()->with('success', 'État du matériel mis à jour.');
    }
    public function retour(EquipementAffectation $affectation, EquipmentAllocationService $service)
    {
        $service->returnToStock($affectation, Auth::guard('admin')->user()?->getKey());
        return back()->with('success', 'Retour au stock enregistré.');
    }
}
