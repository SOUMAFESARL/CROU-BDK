<?php

namespace App\Http\Controllers\admin\immobilier\parametrage\batiments_campagne;

use App\Http\Controllers\Controller;
use App\Services\ParametrageHebergement;
use Illuminate\Http\Request;
use Inertia\Inertia;

class BatimentsCampagneController extends Controller
{
    /** Résidences et bâtiments ouverts à une campagne (choisis dans le formulaire de la campagne). */
    public function index(Request $request, ParametrageHebergement $parametrage)
    {
        $campagnes = $parametrage->campagnes();
        $campagne = $parametrage->campagneChoisie($request, $campagnes);

        return Inertia::render('Admin/Hebergement/Parametrage/Batiments', [
            'campagnes' => $parametrage->options($campagnes),
            'campagneId' => $campagne ? (string) $campagne->getKey() : null,
            'batiments' => $campagne ? $parametrage->batiments($campagne) : null,
            'urls' => [
                'index' => route('admin.hebergement.parametrage-herb.batiments-campagne.index'),
            ],
        ]);
    }
}
