<?php

namespace App\Http\Services;

use App\Models\DepartureRequest;
use Barryvdh\DomPDF\Facade\Pdf;
use Symfony\Component\HttpFoundation\Response;

/**
 * Décompte final de sortie en PDF : affiché dans la page (aperçu avant téléchargement ou impression),
 * ou enregistré quand `$telecharger` est vrai.
 */
class DecompteSortiePdf
{
    public function reponse(DepartureRequest $depart, bool $telecharger): Response
    {
        $depart->loadMissing(['etudiant', 'chambre.cite', 'chambre.batiment', 'settlement']);
        abort_unless($depart->settlement, 404);

        $pdf = Pdf::loadView('admin.hebergement.depart-etat-des-lieux.settlement-pdf', ['departure' => $depart])
            ->setOptions(['isRemoteEnabled' => false, 'isPhpEnabled' => false]);
        $nom = 'decompte-sortie-'.$depart->getKey().'.pdf';

        return ($telecharger ? $pdf->download($nom) : $pdf->stream($nom))->header('Cache-Control', 'private, no-store');
    }
}
