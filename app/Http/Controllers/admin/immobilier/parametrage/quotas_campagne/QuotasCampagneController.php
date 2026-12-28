<?php

namespace App\Http\Controllers\admin\immobilier\parametrage\quotas_campagne;

use App\Http\Controllers\Controller;
use App\Services\ParametrageHebergement;
use Illuminate\Http\Request;
use Inertia\Inertia;

class QuotasCampagneController extends Controller
{
    /** Capacités des résidences ouvertes à une campagne et répartition des demandes (aucun quota n'est encore enregistré). */
    public function index(Request $request, ParametrageHebergement $parametrage)
    {
        $campagnes = $parametrage->campagnes();
        $campagne = $parametrage->campagneChoisie($request, $campagnes);

        return Inertia::render('Admin/Hebergement/Parametrage/Quotas', [
            'campagnes' => $parametrage->options($campagnes),
            'campagneId' => $campagne ? (string) $campagne->getKey() : null,
            'quotas' => $campagne ? $parametrage->quotas($campagne) : null,
            'urls' => [
                'index' => route('admin.hebergement.parametrage-herb.quotas-campagne.index'),
            ],
        ]);
    }
}
