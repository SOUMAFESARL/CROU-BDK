<?php

namespace App\Http\Controllers\admin\immobilier\parametrage\type_equipement;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\Equipement;
use App\Models\TypeEquipement;

class TypeEquipementController extends Controller
{
    /**
     * Les types d'équipement se gèrent dans l'onglet « Types d'équipement » de « Gestion de stocks »
     * (`EquipementController::index`, `?onglet=types`) : l'ancienne adresse y mène.
     */
    public function index()
    {
        return redirect()->route('admin.hebergement.equipements.index', ['onglet' => 'types']);
    }

    /**
     * Enregistrer un nouveau type d'équipement
     */
    public function store(Request $request)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'description' => 'nullable|string',
        ]);

        TypeEquipement::create($validated);

        return back()->with('success', 'Type d\'équipement ajouté avec succès !');
    }

    /**
     * Mettre à jour un type d'équipement
     */
    public function update(Request $request, $id)
    {
        $type_equipement = TypeEquipement::findOrFail($id);

        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'description' => 'nullable|string',
        ]);

        $type_equipement->update($validated);

        return back()->with('success', 'Type d\'équipement modifié avec succès !');
    }

    /**
     * Supprimer un type d'équipement
     */
    public function destroy($id)
    {
        $type_equipement = TypeEquipement::findOrFail($id);
        $utilisations = Equipement::where('type_equipement_id', $type_equipement->id_type_equipement)->count();
        if ($utilisations > 0) {
            return back()->with('error', "Ce type est utilisé par {$utilisations} équipement(s) du catalogue : choisissez-leur un autre type avant de le supprimer.");
        }
        $type_equipement->delete();

        return back()->with('success', 'Type d\'équipement supprimé avec succès !');
    }
}