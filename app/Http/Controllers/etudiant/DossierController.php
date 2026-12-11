<?php

namespace App\Http\Controllers\etudiant;

use App\Http\Controllers\DossierWorkflowController;
use App\Models\DemandeEtudiant;
use Illuminate\Http\Request;

/** Transitions du dossier depuis l'espace étudiant web (le contrôleur parent sert aussi l'API mobile). */
class DossierController extends DossierWorkflowController
{
    /** L'étudiant ne peut pas annuler son dossier : l'annulation revient à l'administration. */
    public function student(Request $request, DemandeEtudiant $demande)
    {
        abort_if($request->input('etat') === 'annule', 403, 'Vous ne pouvez pas annuler votre dossier. Adressez-vous au service Logement.');

        return parent::student($request, $demande);
    }
}
