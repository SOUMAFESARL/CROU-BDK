<?php

namespace App\Services;

use App\Http\Services\AttributionRules;
use App\Models\{AssignationChambre, Batiment, Chambre, Cite, OrdreTravail, TypeCite, User};
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class ParkReportingService
{
    /** Filtre « Genre admis » de la liste des chambres : valeur de l'URL => libellé (colonne « Genre admis »). */
    public const GENRES = ['hommes' => 'Hommes', 'femmes' => 'Femmes', 'mixte' => 'Mixte', 'a_verifier' => 'À vérifier'];

    /** Filtre « Chambre PMR » de la liste des chambres. */
    public const PMR = ['oui' => 'Chambres PMR', 'non' => 'Chambres non PMR'];

    /** Libellés des métriques par état de chambre (mêmes états que Chambre::ETATS). */
    private const ETATS_CHAMBRE = [
        'disponible' => 'Chambres disponibles',
        'occupee' => 'Chambres occupées',
        'reservee' => 'Chambres réservées',
        'maintenance' => 'Chambres en maintenance',
        'hors_service' => 'Chambres hors service',
        'fermee' => 'Chambres fermées',
    ];

    public function __construct(private HousingDashboardScope $scope, private AttributionRules $attribution)
    {
    }

    public function cites(User $user)
    {
        $residences = (int) $user->role_id === 1 && $user->accesCitesConfigure() === null ? null : $this->scope->residences($user);

        return $this->scope->apply(Cite::query(), $residences, 'id_cite');
    }

    public function sections(Carbon $start, Carbon $end, ?string $cite, User $user): array
    {
        $cites = $this->cites($user)->when($cite, fn ($query) => $query->whereKey($cite));
        $rooms = Chambre::configurees()->whereIn('cite_id', (clone $cites)->select('id_cite'))
            ->with(['typeChambre', 'typeOccupation', 'batiment.typeOccupation', 'cite.typeCite'])
            ->orderBy('numero_chambre')->get();
        $assignments = AssignationChambre::whereIn('chambre_id', $rooms->modelKeys());
        $used = (clone $assignments)->mobilisantPlace()->with('etudiant.genre')->get()->groupBy('chambre_id');
        $active = (clone $assignments)->actives()->count();
        $exploitableRooms = $rooms->filter(fn (Chambre $room) => $room->estActivePourAttribution()
            && in_array($room->etat, ['disponible', 'occupee', 'reservee'], true));
        $exploitableCapacity = (int) $exploitableRooms->sum('capacite_max');
        $activeByRoom = (clone $assignments)->actives()->whereIn('chambre_id', $exploitableRooms->modelKeys())
            ->selectRaw('chambre_id, COUNT(*) as total')->groupBy('chambre_id')->pluck('total', 'chambre_id');
        $activeInService = $activeByRoom->sum();
        $capacity = (int) $rooms->sum('capacite_max');

        $availability = $rooms->map(function (Chambre $room) use ($used) {
            $occupants = $used->get($room->getKey(), new Collection);
            if ($room->etat !== 'disponible' || !$room->estActivePourAttribution()
                || ($free = (int) $room->capacite_max - $occupants->count()) <= 0) {
                return null;
            }

            $required = $this->attribution->sexeRequis($room);
            $occupiedBy = $this->attribution->sexeOccupants($occupants);
            if (!in_array($required, ['m', 'f', 'mixte'], true)
                || ($occupiedBy && ($occupiedBy === 'mixte' || !in_array($required, ['mixte', $occupiedBy], true)))) {
                return null;
            }

            $gender = match ($occupiedBy ?? $required) {
                'm' => 'Hommes',
                'f' => 'Femmes',
                default => 'Mixte',
            };

            return ['citeId' => $room->cite_id, 'cite' => $room->cite->name, 'type' => $this->roomType($room), 'genre' => $gender, 'places' => $free];
        })->filter();

        $available = $availability->sum('places');
        $groups = $rooms->groupBy('cite_id')->map(function ($items, $id) use ($availability) {
            $name = $items->first()->cite->name;
            return [$name, $items->count(), (int) $items->sum('capacite_max'), $availability->where('citeId', $id)->sum('places')];
        })->values()->all();
        $rates = $exploitableRooms->groupBy('cite_id')->map(function ($items, $id) use ($activeByRoom, $availability) {
            $beds = $items->sum('capacite_max');
            if (!$beds) {
                return null;
            }

            return [$items->first()->cite->name, round(100 * $items->sum(fn ($room) => $activeByRoom->get($room->getKey(), 0)) / $beds, 1),
                round(100 * $availability->where('citeId', $id)->sum('places') / $beds, 1)];
        })->filter()->values()->all();
        $distribution = fn ($groups) => $groups->map(fn ($items, $label) => [$label, $items->count()])->values()->all();

        $sections = [
            $this->section('overview', 'Vue générale', 'Capacité en lits configurés.', [
                'Cités' => (clone $cites)->count(),
                'Bâtiments' => Batiment::whereIn('cite_id', (clone $cites)->select('id_cite'))->count(),
                'Chambres' => $rooms->count(),
                'Capacité totale' => $capacity,
                'Places occupées' => $active,
                'Places réservées' => (clone $assignments)->mobilisantPlace()->where(fn ($query) => $query->where('statut', 'en_attente')->orWhere('date_assignation', '>', now()))->count(),
                'Places libres utilisables' => $available,
                'Occupation / capacité totale (%)' => $capacity ? round(100 * $active / $capacity, 1) : 0,
                'Lits exploitables' => $exploitableCapacity,
                ...($exploitableCapacity ? [
                    'Occupation / lits exploitables (%)' => round(100 * $activeInService / $exploitableCapacity, 1),
                    'Disponibilité / lits exploitables (%)' => round(100 * $available / $exploitableCapacity, 1),
                ] : []),
                // Un nombre (et sa part des chambres) pour chaque état de Chambre::ETATS.
                ...collect(self::ETATS_CHAMBRE)->mapWithKeys(function ($label, $state) use ($rooms) {
                    $count = $rooms->where('etat', $state)->count();

                    return [$label => $count] + ($rooms->isNotEmpty() ? [$label.' (%)' => round(100 * $count / $rooms->count(), 1)] : []);
                })->all(),
            ], [
                // Grille de deux colonnes, dans cet ordre : « Chambres par type » et « Comparatif des cités » sur la première
                // ligne, « Occupation et disponibilité par cité » et « Chambres par genre » sur la seconde. Les répartitions
                // reprennent la carte « Campagnes & admission » du tableau de bord (anneau et tableau).
                $this->table('Chambres par type', ['Type', 'Chambres'], $distribution($rooms->groupBy(fn ($room) => $this->roomType($room))), 'breakdown'),
                $this->table('Comparatif des cités', ['Cité', 'Chambres', 'Capacité', 'Places libres'], $groups, 'comparison'),
                $this->table('Occupation et disponibilité par cité', ['Cité', 'Occupation (%)', 'Disponibilité (%)'], $rates, 'comparison'),
                // Par genre admis (colonne « Genre admis » du détail des chambres) : Hommes, Femmes et Mixte toujours
                // présents, dans cet ordre ; « À vérifier » seulement s'il y a des chambres à revoir.
                $this->table('Chambres par genre', ['Genre admis', 'Chambres'], collect(self::GENRES)
                    ->map(fn ($label) => [$label, $rooms->filter(fn (Chambre $room) => $this->genreAdmis($room) === $label)->count()])
                    ->reject(fn ($row) => $row[0] === self::GENRES['a_verifier'] && $row[1] === 0)->values()->all(), 'breakdown'),
            ]),
            // Liste de toutes les chambres (filtres, exports) : remplace les onglets Disponibilités, En maintenance et
            // Hors service. Ses lignes sont envoyées à part (prop `chambres`, paginée), voir listeChambres().
            $this->section('chambres', 'Détail des chambres', 'Toutes les chambres configurées des cités accessibles, avec leur état et leurs places libres.', [], []),
        ];
        // Les onglets « État des équipements » et « Contrôles préventifs » ont été retirés à la demande du CROU.

        return $sections;
    }

    /**
     * Filtres de la liste des chambres, lus dans la requête. `residence` (et non `cite`) : le paramètre `cite`
     * filtre déjà tout le rapport. Une valeur inconnue (état hors Chambre::ETATS…) est ignorée.
     *
     * @return array{recherche: string, residence: string, batiment: string, etat: string, type: string, genre: string, pmr: string}
     */
    public function filtresChambres(array $entree): array
    {
        $texte = fn (string $cle) => is_string($entree[$cle] ?? null) ? trim($entree[$cle]) : '';
        $etat = $texte('etat');
        $genre = $texte('genre');
        $pmr = $texte('pmr');

        return [
            'recherche' => mb_substr($texte('recherche'), 0, 50),
            'residence' => $texte('residence'),
            'batiment' => $texte('batiment'),
            'etat' => isset(Chambre::ETATS[$etat]) ? $etat : '',
            'type' => $texte('type'),
            'genre' => isset(self::GENRES[$genre]) ? $genre : '',
            'pmr' => isset(self::PMR[$pmr]) ? $pmr : '',
        ];
    }

    /** Chambres configurées des cités accessibles, filtrées, rangées par cité, bâtiment puis numéro. */
    public function requeteChambres(User $user, array $filtres): Builder
    {
        return Chambre::configurees()
            ->whereIn('cite_id', $this->cites($user)->select('id_cite'))
            ->when($filtres['residence'], fn ($query, $cite) => $query->where('cite_id', $cite))
            ->when($filtres['batiment'], fn ($query, $batiment) => $query->where('batiment_id', $batiment))
            ->when($filtres['etat'], fn ($query, $etat) => $query->where('etat', $etat))
            ->when($filtres['type'], fn ($query, $type) => $query->where('type_chambre_id', $type))
            ->when($filtres['pmr'], fn ($query, $pmr) => $this->filtrerPmr($query, $pmr))
            ->when($filtres['genre'], fn ($query, $genre) => $this->filtrerGenre($query, $genre))
            ->when($filtres['recherche'], fn ($query, $numero) => $query->where('numero_chambre', 'like', '%'.addcslashes($numero, '%_\\').'%'))
            ->with(['typeChambre', 'typeOccupation', 'batiment.typeOccupation', 'cite.typeCite'])
            ->orderBy(DB::table('cite')->select('name')->whereColumn('cite.id_cite', 'chambre.cite_id'))
            ->orderBy(DB::table('batiment')->select('name')->whereColumn('batiment.id_batiment', 'chambre.batiment_id'))
            ->orderBy('numero_chambre')->orderBy('id_chambre');
    }

    /** `oui` : chambres PMR ; `non` : les autres (PMR non renseigné compris). */
    private function filtrerPmr(Builder $query, string $pmr): Builder
    {
        return $pmr === 'oui'
            ? $query->where('pmr', true)
            : $query->where(fn ($query) => $query->where('pmr', false)->orWhereNull('pmr'));
    }

    /**
     * Garde les chambres dont le genre admis (`AttributionRules::sexeRequis`, colonne « Genre admis ») est $genre,
     * en SQL pour garder la pagination. Le genre se lit sur trois niveaux (type d'occupation de la chambre, du
     * bâtiment, type de la cité), tous rattachés au référentiel `type_cite` : chaque type y est classé « mixte »,
     * « m », « f » ou inconnu, comme le fait sexeRequis. Chambre pour hommes : les trois niveaux sont mixtes ou
     * pour hommes, et au moins un pour hommes ; mixte : les trois sont mixtes ; « À vérifier » : ni l'un ni l'autre
     * (niveau inconnu ou non renseigné, ou niveaux contradictoires).
     */
    private function filtrerGenre(Builder $query, string $genre): Builder
    {
        $classes = TypeCite::query()->get()->groupBy(fn (TypeCite $type) => Str::lower(Str::ascii(trim((string) $type->name))) === 'mixte'
            ? 'mixte'
            : ($this->attribution->sexeGenre($type->name) ?? 'inconnu'))->map->modelKeys();
        $ids = fn (string ...$cles) => collect($cles)->flatMap(fn ($cle) => $classes->get($cle, []))->all();
        // Les trois niveaux pris parmi $admis (un niveau non renseigné ne l'est jamais : pas de NULL sous un NOT).
        $tous = fn (Builder $query, array $admis) => $query
            ->whereNotNull('type_occupation_id')->whereIn('type_occupation_id', $admis)
            ->whereHas('batiment', fn ($batiment) => $batiment->whereIn('type_occupation_id', $admis))
            ->whereHas('cite', fn ($cite) => $cite->whereIn('type_cite_id', $admis));
        $auMoinsUn = fn (Builder $query, array $types) => $query->where(fn ($query) => $query
            ->whereIn('type_occupation_id', $types)
            ->orWhereHas('batiment', fn ($batiment) => $batiment->whereIn('type_occupation_id', $types))
            ->orWhereHas('cite', fn ($cite) => $cite->whereIn('type_cite_id', $types)));

        return match ($genre) {
            'mixte' => $tous($query, $ids('mixte')),
            'hommes' => $auMoinsUn($tous($query, $ids('mixte', 'm')), $ids('m')),
            'femmes' => $auMoinsUn($tous($query, $ids('mixte', 'f')), $ids('f')),
            default => $query->whereNot(fn ($query) => $tous($query, $ids('mixte', 'm')))
                ->whereNot(fn ($query) => $tous($query, $ids('mixte', 'f'))),
        };
    }

    /** Page de la liste (10 chambres) ; les liens de pagination gardent les filtres et rouvrent l'onglet « Chambres ». */
    public function listeChambres(User $user, array $filtres): LengthAwarePaginator
    {
        $page = $this->requeteChambres($user, $filtres)->paginate(10)->withQueryString()->appends('onglet', 'chambres');
        $lignes = collect($this->lignesChambres($page->getCollection(), $user));

        return $page->setCollection($lignes);
    }

    /**
     * Une ligne par chambre : occupants (séjours en cours), places libres (capacité moins places occupées ou réservées,
     * pour une chambre attribuable seulement) et, pour une chambre en maintenance ou hors service, les OT correctifs
     * ou urgents encore ouverts (réservé aux utilisateurs qui consultent la maintenance).
     *
     * @param  Collection<int, Chambre>|\Illuminate\Support\Collection<int, Chambre>  $chambres
     */
    public function lignesChambres($chambres, User $user): array
    {
        $ids = $chambres->modelKeys();
        $occupants = AssignationChambre::actives()->whereIn('chambre_id', $ids)
            ->selectRaw('chambre_id, COUNT(*) as total')->groupBy('chambre_id')->pluck('total', 'chambre_id');
        $mobilisees = AssignationChambre::mobilisantPlace()->whereIn('chambre_id', $ids)
            ->selectRaw('chambre_id, COUNT(*) as total')->groupBy('chambre_id')->pluck('total', 'chambre_id');
        $immobilisees = $chambres->whereIn('etat', ['maintenance', 'hors_service'])->modelKeys();
        $ordres = $immobilisees && $this->voitMaintenance($user)
            ? $this->ordresOuverts()->whereIn('type_intervention', ['corrective', 'urgente'])
                ->whereIn('chambre_id', $immobilisees)->oldest()->get()->groupBy('chambre_id')
            : collect();

        return $chambres->map(function (Chambre $chambre) use ($occupants, $mobilisees, $ordres) {
            $exploitable = $chambre->estActivePourAttribution() && in_array($chambre->etat, ['disponible', 'occupee', 'reservee'], true);
            $ot = $ordres->get($chambre->getKey(), collect());
            $premier = $ot->first();

            return [
                'id' => $chambre->getKey(),
                'numero' => (string) $chambre->numero_chambre,
                'cite' => $chambre->cite?->name ?? '—',
                'batiment' => $chambre->batiment?->name ?? '—',
                'type' => $this->roomType($chambre),
                'genre' => $this->genreAdmis($chambre),
                'capacite' => (int) $chambre->capacite_max,
                'occupants' => (int) $occupants->get($chambre->getKey(), 0),
                'libres' => $exploitable ? max(0, (int) $chambre->capacite_max - (int) $mobilisees->get($chambre->getKey(), 0)) : null,
                'etat' => (string) $chambre->etat,
                'etat_label' => $chambre->getLabelEtat(),
                'intervention' => $premier ? collect([
                    $ot->pluck('numero_ot')->filter()->implode(', '),
                    $premier->cause ?: $premier->titre,
                    $premier->created_at ? 'depuis '.max(0, (int) $premier->created_at->diffInDays(now())).' j' : null,
                ])->filter()->implode(' · ') : null,
            ];
        })->values()->all();
    }

    /**
     * Filtres de la liste et leurs choix, en cascade (tiroir « Filtres ») : le bâtiment ne se choisit qu'une fois la
     * cité choisie (ou d'emblée s'il n'y a qu'une cité accessible) ; la cité et le bâtiment choisis limitent les types,
     * états, genres admis et choix PMR proposés aux valeurs présentes parmi leurs chambres. Un choix qui n'est plus
     * proposé (bâtiment d'une autre cité, type absent du bâtiment choisi…) est abandonné, comme une valeur inconnue.
     *
     * @return array{filtres: array, options: array}
     */
    public function filtresEtOptions(User $user, array $entree): array
    {
        $filtres = $this->filtresChambres($entree);
        $cites = $this->cites($user)->orderBy('name')->get(['id_cite', 'name']);
        if (!$cites->contains('id_cite', $filtres['residence'])) {
            $filtres['residence'] = '';
        }
        $citeBatiments = $filtres['residence'] ?: ($cites->count() === 1 ? $cites->first()->id_cite : null);
        $batiments = $citeBatiments
            ? Batiment::where('cite_id', $citeBatiments)->orderBy('name')->get(['id_batiment', 'name'])
            : collect();
        if (!$batiments->contains('id_batiment', $filtres['batiment'])) {
            $filtres['batiment'] = '';
        }

        // Chambres de la cité et du bâtiment choisis : elles fixent les autres choix.
        $perimetre = fn () => Chambre::configurees()->whereIn('cite_id', $cites->modelKeys())
            ->when($filtres['residence'], fn ($query, $cite) => $query->where('cite_id', $cite))
            ->when($filtres['batiment'], fn ($query, $batiment) => $query->where('batiment_id', $batiment));
        $etats = $perimetre()->distinct()->pluck('etat')->all();
        $liste = fn ($valeurs) => collect($valeurs)->map(fn ($label, $id) => ['id' => (string) $id, 'name' => $label])->values();

        $options = [
            'cites' => $cites->map(fn (Cite $cite) => ['id' => $cite->id_cite, 'name' => $cite->name])->values(),
            'batiments' => $batiments->map(fn (Batiment $batiment) => ['id' => $batiment->id_batiment, 'name' => $batiment->name])->values(),
            'types' => $perimetre()->with('typeChambre')->select('type_chambre_id')->distinct()->get()
                ->map(fn (Chambre $chambre) => ['id' => (string) $chambre->type_chambre_id, 'name' => $chambre->typeChambre?->name ?? 'Non renseigné'])
                ->sortBy('name')->values(),
            'etats' => $liste(collect(Chambre::ETATS)->only($etats)),
            'genres' => $liste(collect(self::GENRES)->filter(fn ($label, $genre) => $this->filtrerGenre($perimetre(), $genre)->exists())),
            'pmr' => $liste(collect(self::PMR)->filter(fn ($label, $pmr) => $this->filtrerPmr($perimetre(), $pmr)->exists())),
        ];
        foreach (['type' => 'types', 'etat' => 'etats', 'genre' => 'genres', 'pmr' => 'pmr'] as $cle => $choix) {
            if (!$options[$choix]->contains('id', $filtres[$cle])) {
                $filtres[$cle] = '';
            }
        }

        return compact('filtres', 'options');
    }

    /** Colonnes des exports : celles du tableau, sans les interventions en cours (affichées à l'écran seulement). */
    public function exportChambres(User $user, array $filtres): array
    {
        $lignes = collect($this->lignesChambres($this->requeteChambres($user, $filtres)->get(), $user));

        return [
            'entetes' => ['Cité', 'Bâtiment', 'Chambre', 'Type', 'Genre admis', 'Nombre de lits', 'Occupants', 'Places libres', 'État'],
            'lignes' => $lignes->map(fn (array $ligne) => [
                $ligne['cite'], $ligne['batiment'], $ligne['numero'], $ligne['type'], $ligne['genre'], $ligne['capacite'],
                $ligne['occupants'], $ligne['libres'] ?? '—', $ligne['etat_label'],
            ])->all(),
        ];
    }

    private function voitMaintenance(User $user): bool
    {
        return $user->hasPermission('hebergement.maintenance.view') && Schema::hasTable((new OrdreTravail)->getTable());
    }

    /** Ordres de travail non supprimés et encore ouverts. */
    private function ordresOuverts(): Builder
    {
        return OrdreTravail::whereNull('deleted_at')->whereIn('statut', ['en_attente', 'en_cours', 'en_attente_pieces', 'reporte']);
    }

    /** Genre admis par la chambre (`AttributionRules::sexeRequis`), libellé de self::GENRES. */
    private function genreAdmis(Chambre $room): string
    {
        return match ($this->attribution->sexeRequis($room)) {
            'm' => self::GENRES['hommes'],
            'f' => self::GENRES['femmes'],
            'mixte' => self::GENRES['mixte'],
            default => self::GENRES['a_verifier'],
        };
    }

    private function roomType(Chambre $room): string
    {
        $type = $room->typeChambre?->name ?? 'Non renseigné';

        return $room->pmr ? $type.' · PMR' : $type;
    }

    private function section(string $tab, string $title, string $note, array $metrics, array $tables): array
    {
        return compact('tab', 'title', 'note', 'metrics', 'tables') + ['unavailable' => false];
    }

    private function table(string $title, array $headers, array $rows, string $kind = 'detail'): array
    {
        return compact('title', 'headers', 'rows', 'kind');
    }
}
