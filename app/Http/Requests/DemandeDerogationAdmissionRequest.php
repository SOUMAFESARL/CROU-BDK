<?php

namespace App\Http\Requests;

/**
 * Demande d'admission par dérogation (`DemandeParDerogation`) : mêmes champs, mêmes pièces et mêmes contrôles que le
 * formulaire public de demande d'hébergement, pour la campagne de la dérogation (attribut `derogation_campagne`, posé par
 * le contrôleur d'après la saisie préparée ou le lien), jamais en brouillon. Le délai de dépôt ne s'applique pas.
 */
class DemandeDerogationAdmissionRequest extends DemandeHebergementRequest
{
    public function authorize()
    {
        return is_string($this->attributes->get('derogation_campagne'));
    }

    protected function prepareForValidation(): void
    {
        $this->merge(['id_campagne' => (string) $this->attributes->get('derogation_campagne'), 'save_as_draft' => 0]);
        parent::prepareForValidation();
    }
}
