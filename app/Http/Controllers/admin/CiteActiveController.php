<?php

namespace App\Http\Controllers\admin;

use App\Http\Controllers\Controller;
use App\Services\AccesCitesAdministrateur;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Choix de la cité affichée dans la barre du haut (utilisateur qui voit au moins deux cités). */
class CiteActiveController extends Controller
{
    public function update(Request $request, AccesCitesAdministrateur $acces): RedirectResponse
    {
        $user = $request->user('admin');
        $selecteur = $acces->selecteur($user);
        abort_if($selecteur === null, 403, 'Vous n’avez accès qu’à une seule cité.');

        $donnees = $request->validate([
            'cite_id' => ['nullable', 'string', Rule::in(array_column($selecteur['cites'], 'id'))],
        ], [
            'cite_id.in' => 'La cité sélectionnée ne fait pas partie de vos cités.',
        ]);

        // Valeur vide (option « Toutes les cités ») : toutes les cités de l'utilisateur.
        $acces->choisirCite($user, ($donnees['cite_id'] ?? '') ?: null);

        return redirect()->to($this->pagePrecedente());
    }

    /** Page d'où vient le choix, sans le numéro de page : la liste filtrée peut en compter moins. */
    private function pagePrecedente(): string
    {
        $url = url()->previous(route('admin.dashboard.index'));
        $parties = parse_url($url);
        if (empty($parties['query'])) {
            return $url;
        }

        parse_str($parties['query'], $parametres);
        unset($parametres['page']);
        $base = strtok($url, '?');

        return $parametres === [] ? $base : $base.'?'.http_build_query($parametres);
    }
}
