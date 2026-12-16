<?php

namespace App\Services;

use App\Models\Annonce;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * Pièces jointes des annonces, communes à l'espace étudiant et à l'admin. Les fichiers sont servis par
 * l'application : l'affichage ne dépend ni du lien public/storage ni de l'adresse de stockage configurée à l'envoi.
 * Les routes appelantes vérifient le droit de voir l'annonce.
 */
class AnnoncePiecesJointes
{
    /** Fichiers affichés directement dans le panneau de lecture (les autres sont des liens). */
    private const EXTENSIONS_IMAGE = ['jpg', 'jpeg', 'png', 'gif', 'webp'];

    /**
     * @param  string  $route  route qui sert le fichier (paramètres : annonce, rang de la pièce)
     * @return list<array{url: string, nom: string, image: bool}>
     */
    public function liste(Annonce $annonce, string $route): array
    {
        return collect($this->adresses($annonce))->map(fn (string $adresse, int $index) => [
            'url' => route($route, [$annonce->getKey(), $index]),
            'nom' => $this->nom($adresse),
            'image' => in_array(strtolower(pathinfo($this->nom($adresse), PATHINFO_EXTENSION)), self::EXTENSIONS_IMAGE, true),
        ])->all();
    }

    /** Fichier affiché dans le navigateur ; 404 s'il n'existe pas. */
    public function reponse(Annonce $annonce, int $index): Response
    {
        $adresse = $this->adresses($annonce)[$index] ?? abort(404);
        // Nom seul : les pièces jointes sont toujours déposées dans « annonce » (doc_upload).
        $chemin = 'annonce/'.$this->nom($adresse);
        if (Storage::disk('public')->exists($chemin)) {
            return Storage::disk('public')->response($chemin, null, ['Cache-Control' => 'private, max-age=3600', 'X-Content-Type-Options' => 'nosniff']);
        }
        abort_unless(Str::startsWith($adresse, ['https://', 'http://']), 404);

        return redirect()->away($adresse);
    }

    /** @return list<string> adresses enregistrées (def.png = aucun fichier ; anciennes annonces : JSON encodé deux fois) */
    private function adresses(Annonce $annonce): array
    {
        $pieces = $annonce->pieces_jointes;
        $pieces = is_string($pieces) ? json_decode($pieces, true) : $pieces;

        return collect((array) $pieces)
            ->filter(fn ($adresse) => is_string($adresse) && $adresse !== '' && ! str_ends_with($adresse, '/def.png'))
            ->values()->all();
    }

    private function nom(string $adresse): string
    {
        return basename(parse_url($adresse, PHP_URL_PATH) ?: $adresse);
    }
}
