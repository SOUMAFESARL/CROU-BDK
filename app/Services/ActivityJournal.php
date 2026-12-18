<?php

namespace App\Services;

use App\Support\ModificationsRequete;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Throwable;

/**
 * Décrit en français les opérations du journal d'activité : ce qui a été fait, sur quel élément
 * et quels champs ont changé. Les libellés viennent de config/activity_journal.php.
 *
 * Entrée en préparation : array{action: string, phrase: string, objet: ?string, id: ?string, nom: ?string}.
 */
class ActivityJournal
{
    private const VERBES = ['create' => 'Création', 'update' => 'Modification', 'delete' => 'Suppression', 'action' => 'Action'];

    /** Champs envoyés pouvant nommer un élément dont la création a échoué. */
    private const NOMS_SAISIS = ['name', 'libelle', 'titre', 'title', 'numero_chambre'];

    /** @var array<string, ?string> */
    private array $noms = [];

    /** La route a-t-elle un libellé dans config/activity_journal.php ? (sinon : libellé générique) */
    public static function estDecrite(?string $nom, ?string $uri): bool
    {
        return self::definition($nom, $uri) !== null;
    }

    /** Actions des consultations (GET) enregistrées : fichiers exportés et documents imprimés ou téléchargés. */
    public const TELECHARGEMENTS = ['export', 'print'];

    /** Consultation à enregistrer ? Seuls les exports et impressions décrits dans config/activity_journal.php le sont. */
    public static function estTelechargement(?string $nom, ?string $uri): bool
    {
        return in_array(self::definition($nom, $uri)[0] ?? null, self::TELECHARGEMENTS, true);
    }

    /** À appeler avant le contrôleur : un élément supprimé n'a plus de nom ensuite. */
    public function preparer(Request $request): array
    {
        return $this->entree(
            $request->route()?->getName(),
            $request->route()?->uri(),
            $request->method(),
            array_merge((array) $request->input(), $this->parametres($request)),
        );
    }

    /**
     * Complète l'entrée après le contrôleur (élément créé, champs modifiés) et rédige la description.
     *
     * @return array{action: string, description: string, objet: ?array{type: string, id: ?string}, champs: list<string>}
     */
    public function terminer(array $entree, ModificationsRequete $modifications, bool $succes): array
    {
        $table = $entree['objet'] ? config("activity_journal.objets.{$entree['objet']}.table") : null;

        if ($succes && $table && $entree['id'] === null && $id = $modifications->cree($table)) {
            $entree['id'] = $id;
            $entree['nom'] = $this->nom($entree['objet'], $id) ?? $entree['nom'];
        }

        // Une opération échouée n'a rien modifié (enregistrements annulés) ; une décision ou un changement
        // de statut est déjà dit par la phrase.
        $colonnes = $succes && str_starts_with($entree['phrase'], self::VERBES['update'])
            ? $modifications->champs($table, $entree['id'])
            : [];

        return [
            'action' => $entree['action'],
            'description' => $this->description($entree),
            'objet' => $entree['objet'] ? ['type' => $entree['objet'], 'id' => $entree['id']] : null,
            'champs' => $this->libellesChamps($colonnes),
        ];
    }

    /** Décrit les lignes enregistrées avant l'ajout des descriptions (migration). */
    public function completerAnciennesLignes(): void
    {
        DB::table('activity_logs')->whereNull('description')
            ->select('id', 'method', 'route_name', 'url', 'context')
            ->chunkById(500, function ($lignes) {
                foreach ($lignes as $ligne) {
                    DB::table('activity_logs')->where('id', $ligne->id)->update($this->decrireLigne($ligne));
                }
            });
    }

    /**
     * Description d'une ligne déjà enregistrée, à partir de sa route et de son adresse.
     *
     * @return array{action: string, description: string}
     */
    public function decrireLigne(object $ligne): array
    {
        $contexte = json_decode((string) $ligne->context, true);
        $valeurs = (array) ($contexte['route_parameters'] ?? []);
        $uri = null;

        parse_str((string) parse_url((string) $ligne->url, PHP_URL_QUERY), $requete);

        try {
            $demande = Request::create((string) $ligne->url, (string) $ligne->method);
            $route = Route::getRoutes()->match($demande);
            if ($route->getName() === $ligne->route_name) {
                $uri = $route->uri();
                $valeurs += $route->parameters();
            }
        } catch (Throwable) {
            // Route supprimée depuis : seuls les paramètres enregistrés sont connus.
        }

        $entree = $this->entree($ligne->route_name, $uri, (string) $ligne->method, array_merge($requete, $valeurs));

        return ['action' => $entree['action'], 'description' => $this->description($entree)];
    }

    /** Paramètres de la route, avec la clé des modèles déjà chargés. */
    public function parametres(Request $request): array
    {
        return collect($request->route()?->parameters() ?? [])
            ->map(fn ($valeur) => match (true) {
                $valeur instanceof Model => (string) $valeur->getKey(),
                is_scalar($valeur) => (string) $valeur,
                default => null,
            })
            ->filter(fn ($valeur) => $valeur !== null)
            ->all();
    }

    private function entree(?string $route, ?string $uri, string $methode, array $valeurs): array
    {
        $definition = self::definition($route, $uri);

        if ($definition === null) {
            $action = match ($methode) {
                'POST' => 'create',
                'PUT', 'PATCH' => 'update',
                'DELETE' => 'delete',
                default => 'action',
            };

            return ['action' => $action, 'phrase' => $this->phraseGenerique($action, $route ?: $uri), 'objet' => null, 'id' => null, 'nom' => null];
        }

        [$action, $phrase, $objet, $source] = $definition;

        if (is_array($phrase)) {
            $phrase = $phrase[$this->texte($valeurs[$phrase[0]] ?? null) ?? '*'] ?? $phrase['*'];
        }

        $valeur = $source !== null ? $this->texte($valeurs[$source] ?? null) : null;

        if ($objet === null) {
            return ['action' => $action, 'phrase' => $phrase, 'objet' => null, 'id' => null, 'nom' => $valeur];
        }
        if (str_starts_with($objet, '@')) {
            $objet = $this->texte($valeurs[substr($objet, 1)] ?? null);
            if ($objet === null || ! config("activity_journal.objets.$objet")) {
                return ['action' => $action, 'phrase' => $phrase, 'objet' => null, 'id' => null, 'nom' => null];
            }
        }

        $nom = $valeur !== null
            ? $this->nom($objet, $valeur)
            : ($source === null ? $this->nomSaisi($valeurs) : null);

        return ['action' => $action, 'phrase' => $phrase, 'objet' => $objet, 'id' => $valeur, 'nom' => $nom];
    }

    /** L'URI distingue les routes de l'API, dont les noms manquent ou se répètent. */
    private static function definition(?string $nom, ?string $uri): ?array
    {
        // Les clés contiennent des points : pas de lecture par config('activity_journal.routes.…').
        $routes = config('activity_journal.routes', []);

        return $routes[$uri ?? ''] ?? $routes[$nom ?? ''] ?? null;
    }

    private function description(array $entree): string
    {
        return Str::limit($entree['phrase'].($entree['nom'] !== null ? ' : '.$entree['nom'] : ''), 490, '…');
    }

    private function phraseGenerique(string $action, ?string $route): string
    {
        $mots = collect(preg_split('/[.\/]+/', (string) $route))
            ->reject(fn ($mot) => $mot === '' || str_starts_with($mot, '{')
                || in_array($mot, ['admin', 'etudiants', 'api', 'V1', 'store', 'update', 'destroy', 'delete'], true))
            ->map(fn ($mot) => str_replace(['_', '-'], ' ', Str::snake($mot)));

        return self::VERBES[$action].($mots->isNotEmpty() ? ' ('.$mots->implode(' › ').')' : '');
    }

    /** Nom de l'élément, suivi de son rattachement entre parenthèses. */
    private function nom(string $objet, string $id, bool $avecLien = true): ?string
    {
        $cle = $objet.'|'.$id.'|'.(int) $avecLien;
        if (array_key_exists($cle, $this->noms)) {
            return $this->noms[$cle];
        }

        $definition = config("activity_journal.objets.$objet");

        try {
            $ligne = DB::table($definition['table'])->where($definition['cle'], $id)->first();
        } catch (Throwable) {
            $ligne = null; // Table absente : la description reste sans nom.
        }
        if (! $ligne) {
            return $this->noms[$cle] = null;
        }

        $nom = null;
        foreach ($definition['nom'] as $colonnes) {
            $nom ??= $this->texte(implode(' ', array_filter(array_map(fn ($colonne) => $ligne->{$colonne} ?? null, explode(' ', $colonnes)))));
        }

        $lien = null;
        if ($avecLien && isset($definition['lien'])) {
            [$objetLie, $colonne] = $definition['lien'];
            $lien = ! empty($ligne->{$colonne}) ? $this->nom($objetLie, (string) $ligne->{$colonne}, false) : null;
        }

        return $this->noms[$cle] = $nom !== null && $lien !== null ? "$nom ($lien)" : ($nom ?? $lien);
    }

    private function nomSaisi(array $valeurs): ?string
    {
        foreach (self::NOMS_SAISIS as $champ) {
            if (($texte = $this->texte($valeurs[$champ] ?? null)) !== null) {
                return $texte;
            }
        }

        return null;
    }

    /** @return list<string> */
    private function libellesChamps(array $colonnes): array
    {
        $libelles = config('activity_journal.champs', []);

        return collect($colonnes)
            ->map(fn (string $colonne) => array_key_exists($colonne, $libelles)
                ? $libelles[$colonne]
                : str_replace('_', ' ', preg_replace('/_(id|code)$/', '', $colonne)))
            ->filter()->unique()->values()->all();
    }

    private function texte(mixed $valeur): ?string
    {
        if (is_bool($valeur)) {
            return $valeur ? '1' : '0';
        }
        if (! is_scalar($valeur)) {
            return null;
        }
        $texte = Str::squish((string) $valeur);

        return $texte === '' ? null : Str::limit($texte, 200, '…');
    }
}
