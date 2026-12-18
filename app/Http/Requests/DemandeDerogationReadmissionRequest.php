<?php

namespace App\Http\Requests;

use App\Models\Etudiant;

/**
 * Demande de réadmission par dérogation (`DemandeParDerogation`) : mêmes champs, mêmes pièces et mêmes contrôles que le
 * formulaire de réadmission de l'espace étudiant, pour l'ancien résident et la campagne de la dérogation (attributs
 * `student` et `derogation_campagne`, posés par le contrôleur), sans connexion à l'espace étudiant.
 */
class DemandeDerogationReadmissionRequest extends ReadmissionWebRequest
{
    public function etudiant(): ?Etudiant
    {
        $etudiant = $this->attributes->get('student');

        return $etudiant instanceof Etudiant ? $etudiant : null;
    }

    public function authorize(): bool
    {
        return $this->etudiant() !== null && is_string($this->attributes->get('derogation_campagne'));
    }

    protected function prepareForValidation(): void
    {
        $this->merge(['campagne_id' => (string) $this->attributes->get('derogation_campagne')]);
    }
}
