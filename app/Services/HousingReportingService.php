<?php

namespace App\Services;

use App\Http\Services\DossierWorkflow;
use App\Models\{ActivityLog, AdmissionDerogation, Campagne, Cite, DossierTransition, Reclamation, AssignationChambre, Chambre, DemandeEtudiant, DepartureRequest, DepartureSettlement, DisciplinaryReport, Equipement, EquipementAffectation, EquipementMouvement, EtatDesLieux, HousingEntryAppointment, HousingEntryMessage, Loyer, OrdreTravail, Paiement, Sanction, TypeChambre, TypeCite, TypeEquipement, Annonce, AnnonceDelivery};
use Carbon\Carbon;
use Illuminate\Support\Facades\Schema;
use App\Models\User;

class HousingReportingService
{
    public const MODULE_PERMISSIONS = [
        'parc-immobilier' => ['hebergement.parc.view'],
        'equipements' => ['hebergement.equipements.view'],
        'campagnes' => ['hebergement.admissions.view'],
        'residents' => ['hebergement.residents.view'],
        'entree-logement' => ['hebergement.residents.view'],
        'vie-cite' => ['hebergement.maintenance.view', 'hebergement.departs.view', 'hebergement.discipline.view', 'hebergement.annonces.view'],
        'finances' => ['hebergement.paiements.view'],
        'parametrage-herb' => ['hebergement.parametrage.view'],
        'audit' => ['activity.view'],
    ];

    public function visibleModules(?User $user): array
    {
        if (!$user?->hasPermission('hebergement.reporting.view')) {
            return [];
        }

        return array_filter(self::MODULES, fn ($key) =>
            app(AdminViewAccess::class)->any($user, self::MODULE_PERMISSIONS[$key]), ARRAY_FILTER_USE_KEY);
    }

    public const MODULES = [
        'parc-immobilier' => 'Parc immobilier et occupation',
        'equipements' => 'Équipements et stocks',
        'campagnes' => 'Campagnes et admissions',
        'residents' => 'Résidents et contrats',
        'entree-logement' => 'Notifications et entrée en logement',
        'vie-cite' => 'Vie résidentielle',
        'finances' => 'Loyers et paiements',
        'parametrage-herb' => 'Paramétrage de l’hébergement',
        'audit' => 'Supervision et audit',
    ];

    /** Anciens modules devenus des onglets de « Vie résidentielle » (clé du module => onglet) : leurs adresses y redirigent. */
    public const ONGLETS_VIE_CITE = ['maintenance' => 'maintenance', 'departs' => 'departs'];

    /** Valeur du choix « Campagne affichée » (module campagnes) qui retient les dossiers de toutes les campagnes. */
    public const TOUTES_CAMPAGNES = 'toutes';

    /**
     * @param  string|null  $campagne  module campagnes : identifiant de la campagne affichée, TOUTES_CAMPAGNES, ou null
     *                                  pour les dossiers déposés pendant la période.
     */
    public function reports(string $module, Carbon $start, Carbon $end, ?string $cite, ?User $user = null, ?string $campagne = null): array
    {
        $user ??= auth('admin')->user();
        $reports = [];
        foreach ($this->visibleModules($user) as $key => $title) {
            if ($module !== 'synthese' && $module !== $key) continue;
            $reports[$key] = ['title' => $title, 'sections' => array_values(array_filter($this->sections($key, $start, $end, $cite, $user, $campagne)))];
        }
        return $reports;
    }

    private function rooms(?string $cite)
    {
        return Chambre::query()->when($cite, fn ($q) => $q->where('cite_id', $cite));
    }

    private function assignments(?string $cite)
    {
        return AssignationChambre::query()->whereIn('chambre_id', $this->rooms($cite)->select('id_chambre'));
    }

    private function scope($query, ?string $cite, string $column = 'cite_id')
    {
        return $query->when($cite, fn ($q) => $q->where($column, $cite));
    }

    private function byRoom($query, ?string $cite, string $column = 'chambre_id')
    {
        return $query->when($cite, fn ($q) => $q->whereIn($column, $this->rooms($cite)->select('id_chambre')));
    }

    private function section(string $title, string $note, array $models, callable $load): array
    {
        foreach ($models as $model) {
            if (!Schema::hasTable((new $model)->getTable())) {
                return compact('title', 'note') + ['unavailable' => true, 'metrics' => [], 'tables' => []];
            }
        }
        // Unexpected SQL errors must remain errors, never plausible zero statistics.
        return compact('title', 'note') + ['unavailable' => false] + $load();
    }

    private function distribution($query, string $column, string $title, array $labels = []): array
    {
        $rows = (clone $query)->select($column)->selectRaw('COUNT(*) as total')
            ->groupBy($column)->orderByDesc('total')->toBase()->get()
            ->map(fn ($row) => [$row->$column ? ($labels[$row->$column] ?? $row->$column) : 'Non renseigné', (int) $row->total])->all();
        return ['kind' => 'distribution', 'title' => $title, 'headers' => ['Répartition', 'Nombre'], 'rows' => $rows];
    }

    /** Réunit les lignes de même libellé : natures et motifs sont enregistrés tantôt par leur code, tantôt par leur libellé. */
    private function fusionnerLibelles(array $table): array
    {
        $table['rows'] = collect($table['rows'])->groupBy(fn ($row) => $row[0])
            ->map(fn ($rows, $libelle) => [(string) $libelle, $rows->sum(fn ($row) => $row[1])])
            ->sortByDesc(fn ($row) => $row[1])->values()->all();

        return $table;
    }

    private function monthly($query, string $date, string $title, ?string $amount = null): array
    {
        // SUBSTR works on MySQL and SQLite; field names are internal constants only.
        $aggregate = $amount ? "SUM($amount)" : 'COUNT(*)';
        $rows = (clone $query)->selectRaw("SUBSTR($date, 1, 7) as month, $aggregate as total")
            ->groupBy('month')->orderBy('month')->toBase()->get()
            ->map(fn ($row) => [$row->month, (float) $row->total])->all();
        return ['kind' => 'monthly', 'title' => $title, 'headers' => ['Mois', $amount ? 'Montant (F CFA)' : 'Nombre'], 'rows' => $rows];
    }

    private function sectionFor(User $user, string $permission, string $title, string $note, array $models, callable $load): ?array
    {
        return $user->hasPermission($permission) ? $this->section($title, $note, $models, $load) : null;
    }

    private function percent(int|float $numerator, int|float $denominator): ?float
    {
        return $denominator > 0 ? round(100 * $numerator / $denominator, 1) : null;
    }

    private function meanDays($query, string $start, string $end): ?float
    {
        $average = $query->whereNotNull($start)->whereNotNull($end)->whereColumn($end, '>=', $start)
            ->select($start, $end)->cursor()
            ->avg(fn ($row) => Carbon::parse($row->{$start})->diffInDays(Carbon::parse($row->{$end})));

        return $average === null ? null : round($average, 1);
    }

    private function table(string $kind, string $title, array $headers, array $rows): array
    {
        return compact('kind', 'title', 'headers', 'rows');
    }

    /**
     * Campagnes et admissions, sur le modèle du parc immobilier : une seule vue générale, lisible sans défiler longtemps.
     * Indicateurs groupés par thème côté React (DISPOSITIONS['campagnes'] de kpi-groupes.tsx), puis deux graphiques côte à
     * côte : « Niveaux d’étude » et « Dossiers par campagne » (« Dépôts par jour / semaine / mois » quand une seule campagne
     * est affichée). « États du dossier » et « Attributions par type demandé » retirés à la demande du CROU.
     *
     * $campagne : la campagne choisie (tous ses dossiers, sans limite de période), TOUTES_CAMPAGNES (tous les dossiers),
     * ou null : dossiers déposés pendant la période.
     */
    private function admissions(array $period, ?string $cite, User $user, ?string $campagne = null): array
    {
        $uneCampagne = $campagne !== null && $campagne !== self::TOUTES_CAMPAGNES;
        $deposits = fn () => DemandeEtudiant::query()->where('etat_dossier', '!=', 'brouillon')
            ->when($campagne === null, fn ($q) => $q->whereRaw('COALESCE(date_demande, created_at) BETWEEN ? AND ?', $period))
            ->when($uneCampagne, fn ($q) => $q->where('campagne_id', $campagne))
            ->when($cite, fn ($q) => $q->whereIn('assignation_id', $this->assignments($cite)->select('id_assignation')));
        $eligibleStates = ['eligible', 'confirme', 'pre_attribue', 'accepte', 'attribue_definitif', 'cloture'];
        $models = [DemandeEtudiant::class, Campagne::class, AssignationChambre::class, Chambre::class];
        $note = 'Dossiers de la campagne affichée (ou déposés pendant la période) et leur état actuel.';

        $section = $this->section('Vue générale', $note, $models, function () use ($deposits, $eligibleStates, $cite, $period, $user, $campagne, $uneCampagne) {
            $query = $deposits();
            $total = (clone $query)->count();
            $eligible = (clone $query)->whereIn('etat_dossier', $eligibleStates)->count();
            $rejected = (clone $query)->where('etat_dossier', 'refuse')->count();
            $metrics = [
                'Dossiers déposés' => $total,
                'Dossiers recevables ou admis' => $eligible, 'Dossiers recevables ou admis (%)' => $this->percent($eligible, $total),
                'Dossiers refusés' => $rejected, 'Dossiers refusés (%)' => $this->percent($rejected, $total),
            ];
            // Irrecevables : même classement que l'onglet « Demandes irrecevables » de la page Admissions (au moins un
            // critère de la campagne non conforme, ou demande classée au-delà de la liste élargie), sur la dernière demande
            // de chaque étudiant de la campagne affichée. Pas de sens hors du choix d'une campagne.
            if ($campagne !== null) {
                $irrecevables = $this->irrecevables($uneCampagne ? $campagne : null);
                $metrics += ['Dossiers irrecevables' => $irrecevables, 'Dossiers irrecevables (%)' => $this->percent($irrecevables, $total)];
            }
            // Demandes d'admission ou de réadmission, recevables, non recevables (refusées ou irrecevables) et dérogées, chacune avec ses
            // hommes et ses femmes (« Incomplets » et « Délai de première décision » retirés à la demande du CROU).
            $metrics += $this->genresAdmissions($query, $eligibleStates, $campagne);

            // Réclamations de la campagne affichée, ou déposées dans la période (toutes cités) ; traitée = date de traitement renseignée.
            if ($cite === null && $user->hasPermission('hebergement.reclamations.view') && Schema::hasTable((new Reclamation)->getTable())) {
                $claims = Reclamation::query()
                    ->when($campagne === null, fn ($q) => $q->whereBetween('created_at', $period))
                    ->when($uneCampagne, fn ($q) => $q->where('campagne_id', $campagne));
                $claimsTotal = (clone $claims)->count();
                $treated = (clone $claims)->whereNotNull('traite_at')->count();
                $metrics += [
                    'Réclamations déposées' => $claimsTotal, 'Réclamations traitées' => $treated,
                    'Réclamations traitées (%)' => $this->percent($treated, $claimsTotal),
                    'Délai moyen de réponse (j)' => $this->meanDays(clone $claims, 'created_at', 'traite_at'),
                ];
            }

            return ['metrics' => array_filter($metrics, fn ($value) => $value !== null), 'tables' => [
                $this->niveauxParGenre($query),
                // Une seule campagne : la répartition par campagne n'aurait qu'une part, place au rythme des dépôts.
                $uneCampagne
                    ? $this->rythmeDepots($query)
                    : $this->breakdown($this->distribution($query, 'campagne_id', 'Dossiers par campagne', Campagne::pluck('libelle', 'id_campagne')->all()), ['Campagne', 'Dossiers']),
            ]];
        });

        // Onglet « Détail des demandes » (filtres, exports), comme « Détail des chambres » du parc : ses lignes sont envoyées
        // à part (prop `demandes`, paginée, AdmissionReportingService). Seulement avec le choix d'une campagne.
        return [
            ['tab' => 'overview'] + $section,
            ...($campagne === null ? [] : [['tab' => 'demandes'] + $this->section('Détail des demandes', 'Demandes déposées (hors brouillons) de la campagne affichée.', [], fn () => ['metrics' => [], 'tables' => []])]),
        ];
    }

    /**
     * « Niveaux d'étude » par genre (`kind` stacked) : lignes [niveau, hommes, femmes, non renseigné], dans l'ordre des
     * niveaux (`niveau_etude.ordre`), les niveaux inconnus puis « Non renseigné » à la fin.
     */
    private function niveauxParGenre($query): array
    {
        $demandes = (clone $query)->toBase()->get(['etudiant_id', 'niveau_etude_actuel_code']);
        $regles = app(\App\Http\Services\AttributionRules::class);
        $sexes = \App\Models\Genre::query()->pluck('name', 'id')->map(fn ($nom) => $regles->sexeGenre($nom));
        $genres = \App\Models\Etudiant::withTrashed()->whereIn('id_etudiant', $demandes->pluck('etudiant_id')->filter()->unique()->values())->pluck('genre_id', 'id_etudiant');
        $niveaux = Schema::hasTable('niveau_etude')
            ? \App\Models\NiveauEtude::query()->whereIn('id_niveau_etude', $demandes->pluck('niveau_etude_actuel_code')->filter()->unique()->values())
                ->orderBy('ordre')->orderBy('name')->pluck('name', 'id_niveau_etude')
            : collect();
        $lignes = $niveaux->mapWithKeys(fn ($nom, $code) => [(string) $code => [$nom, 0, 0, 0]])->all();
        foreach ($demandes as $demande) {
            $code = (string) $demande->niveau_etude_actuel_code;
            $cle = $code === '' ? "\0" : $code;
            $lignes[$cle] ??= [$code === '' ? 'Non renseigné' : $code, 0, 0, 0];
            $colonne = match ($sexes[$genres[$demande->etudiant_id] ?? null] ?? null) {
                'm' => 1,
                'f' => 2,
                default => 3,
            };
            $lignes[$cle][$colonne]++;
        }
        if (isset($lignes["\0"])) {
            // « Non renseigné » en dernier.
            $vide = $lignes["\0"];
            unset($lignes["\0"]);
            $lignes["\0"] = $vide;
        }

        return ['kind' => 'stacked', 'title' => 'Niveaux d’étude', 'headers' => ['Niveau', 'Hommes', 'Femmes', 'Non renseigné'], 'rows' => array_values($lignes)];
    }

    /**
     * Rythme des dépôts de la campagne (`kind` timeline) : par jour jusqu'à 45 jours d'étendue, par semaine (lundi)
     * jusqu'à 30 semaines, par mois au-delà ; les périodes sans dépôt valent 0 pour garder l'échelle du temps.
     */
    private function rythmeDepots($query): array
    {
        // `courbe` : courbe avec la valeur de chaque point (modèle « Line Chart - Label » de shadcn), à la demande du CROU.
        return ['kind' => 'courbe'] + $this->rythme((clone $query)->selectRaw('COALESCE(date_demande, created_at) as depot')->toBase()->pluck('depot'), 'Dépôts');
    }

    /** Rythme d'une suite de dates (`kind` timeline) : « <quoi> par jour / semaine / mois » selon l'étendue. */
    private function rythme(\Illuminate\Support\Collection $dates, string $quoi): array
    {
        $dates = $dates->filter()->map(fn ($date) => Carbon::parse($date)->startOfDay())->sort()->values();
        if ($dates->isEmpty()) {
            return ['kind' => 'timeline', 'title' => "$quoi par jour", 'headers' => ['Jour', $quoi], 'rows' => []];
        }
        $etendue = $dates->first()->diffInDays($dates->last());
        [$pas, $titre, $entete] = match (true) {
            $etendue <= 45 => ['day', "$quoi par jour", 'Jour'],
            $etendue <= 210 => ['week', "$quoi par semaine", 'Semaine du'],
            default => ['month', "$quoi par mois", 'Mois'],
        };
        $debut = fn (Carbon $date) => match ($pas) {
            'week' => $date->copy()->startOfWeek(Carbon::MONDAY),
            'month' => $date->copy()->startOfMonth(),
            default => $date->copy(),
        };
        $cle = fn (Carbon $date) => $pas === 'month' ? $date->format('Y-m') : $date->format('Y-m-d');
        $totaux = $dates->countBy(fn (Carbon $date) => $cle($debut($date)));
        $rows = [];
        for ($curseur = $debut($dates->first()), $fin = $debut($dates->last()); $curseur->lte($fin); $curseur = match ($pas) {
            'week' => $curseur->addWeek(),
            'month' => $curseur->addMonthNoOverflow(),
            default => $curseur->addDay(),
        }) {
            $rows[] = [$cle($curseur), (int) ($totaux[$cle($curseur)] ?? 0)];
        }

        return ['kind' => 'timeline', 'title' => $titre, 'headers' => [$entete, $quoi], 'rows' => $rows];
    }

    /** Catégories de la carte « Hommes et femmes » des résidents : clé de métrique => résidents retenus. */
    private const CATEGORIES_RESIDENTS = [
        'Résidents' => null,
        'Nouveaux résidents' => 'admission',
        'Résidents réadmis' => 'readmission',
        'Résidents boursiers' => 'boursier',
    ];

    /**
     * Résidents et contrats, sur le modèle des campagnes : uniquement les étudiants résidents (ResidentReportingService)
     * de la campagne affichée, sans limite de période. Indicateurs groupés côté React (DISPOSITIONS['residents']), puis
     * trois graphiques sur deux colonnes : « Résidents par cité » | « Niveaux d’étude », puis « Résidents par type de
     * chambre » sur toute la ligne. Onglet « Détail des résidents » (liste, filtres, exports).
     */
    private function residents(?string $cite, ?string $campagne): array
    {
        $campagne ??= self::TOUTES_CAMPAGNES;
        $models = [\App\Models\Etudiant::class, AssignationChambre::class, Chambre::class];
        $note = 'Étudiants résidents de la campagne affichée ; logement et contrat de leur affectation en cours.';

        $section = $this->section('Vue générale', $note, $models, function () use ($cite, $campagne) {
            $residents = app(ResidentReportingService::class)->residents($campagne)
                ->when($cite, fn ($lignes) => $lignes->where('cite_id', $cite))->values();
            $total = $residents->count();
            $metrics = ['Chambres occupées' => $residents->pluck('chambre_id')->filter()->unique()->count()];
            foreach (self::CATEGORIES_RESIDENTS as $libelle => $critere) {
                $lot = match ($critere) {
                    null => $residents,
                    'boursier' => $residents->where('boursier', true),
                    default => $residents->where('volet', $critere),
                };
                $metrics[$libelle] = $lot->count();
                $metrics[$libelle.' · Hommes'] = $lot->where('sexe', 'm')->count();
                $metrics[$libelle.' · Femmes'] = $lot->where('sexe', 'f')->count();
                if ($inconnus = $lot->whereNull('sexe')->count()) {
                    $metrics[$libelle.' · Non renseigné'] = $inconnus;
                }
            }
            // Contrat de l'affectation en cours : approuvé par le résident (espace étudiant ou application), ou pas encore.
            $approuves = $residents->where('contrat', 'approuve');
            $metrics += [
                'Contrats approuvés' => $approuves->count(), 'Contrats approuvés (%)' => $this->percent($approuves->count(), $total),
                'Contrats à approuver' => $total - $approuves->count(), 'Contrats à approuver (%)' => $this->percent($total - $approuves->count(), $total),
            ];
            $delais = $approuves->filter(fn ($ligne) => $ligne['entree'] && $ligne['approbation']->gte($ligne['entree']))
                ->map(fn ($ligne) => $ligne['entree']->copy()->startOfDay()->diffInDays($ligne['approbation']->copy()->startOfDay()));
            $metrics['Délai moyen d’approbation (j)'] = $delais->isEmpty() ? null : round($delais->avg(), 1);

            return ['metrics' => array_filter($metrics, fn ($value) => $value !== null), 'tables' => [
                $this->parGenre($residents, 'Résidents par cité', 'Cité', fn ($ligne) => $ligne['cite'] === '—' ? 'Sans logement' : $ligne['cite']),
                $this->parGenre($residents->sortBy(fn ($ligne) => [$ligne['niveau_ordre'] ?? PHP_INT_MAX, $ligne['niveau'] === '—' ? 1 : 0]), 'Niveaux d’étude', 'Niveau',
                    fn ($ligne) => $ligne['niveau'] === '—' ? 'Non renseigné' : $ligne['niveau'], false),
                $this->table('breakdown', 'Résidents par type de chambre', ['Type de chambre', 'Résidents'], $residents
                    ->countBy(fn ($ligne) => $ligne['type'] === '—' ? 'Non renseigné' : $ligne['type'])->sortDesc()
                    ->map(fn ($nombre, $type) => [$type, $nombre])->values()->all()),
                // « Entrées par jour / semaine / mois » retiré à la demande du CROU.
            ]];
        });

        return [
            ['tab' => 'overview'] + $section,
            ['tab' => 'residents'] + $this->section('Détail des résidents', 'Étudiants résidents de la campagne affichée.', [], fn () => ['metrics' => [], 'tables' => []]),
        ];
    }

    /**
     * Loyers et paiements, sur le modèle des campagnes et des résidents : chiffres de la campagne affichée (ou de toutes
     * les campagnes, aussi retenues sans choix), calculés comme sur la page
     * Paiements (FinanceReportingService). Vue générale en tableau de bord côté React (vue-finances.tsx). Onglets « Détail des paiements » et, pour les agents qui consultent les remboursements de caution,
     * « Détail des remboursements » (listes, filtres, exports).
     */
    private function finances(?string $campagne, ?User $user = null): array
    {
        $campagne ??= self::TOUTES_CAMPAGNES;
        $note = 'Loyers et paiements de la campagne affichée ; soldes et statuts à la date du jour.';
        $section = $this->section('Vue générale', $note, [Loyer::class, Paiement::class, AssignationChambre::class],
            fn () => app(FinanceReportingService::class)->vueGenerale($campagne));

        return [
            ['tab' => 'overview'] + $section,
            ['tab' => 'paiements'] + $this->section('Détail des paiements', 'Paiements de la campagne affichée, tous statuts.', [], fn () => ['metrics' => [], 'tables' => []]),
            app(RemboursementReportingService::class)->disponible($user)
                ? ['tab' => 'remboursements'] + $this->section('Détail des remboursements', 'Remboursements de caution de la campagne affichée, à toutes les étapes.', [], fn () => ['metrics' => [], 'tables' => []])
                : null,
        ];
    }

    /**
     * Barres empilées par genre (`kind` stacked) : lignes [catégorie, hommes, femmes, non renseigné], dans l'ordre des
     * résidents reçus (ou par ordre alphabétique avec `$trier`), « Non renseigné » / « Sans logement » à la fin.
     */
    private function parGenre(\Illuminate\Support\Collection $residents, string $titre, string $entete, callable $categorie, bool $trier = true): array
    {
        $lignes = [];
        foreach ($residents as $resident) {
            $cle = $categorie($resident);
            $lignes[$cle] ??= [$cle, 0, 0, 0];
            $lignes[$cle][match ($resident['sexe']) {
                'm' => 1,
                'f' => 2,
                default => 3,
            }]++;
        }
        if ($trier) {
            uksort($lignes, fn ($a, $b) => strcasecmp($a, $b));
        }
        foreach (['Non renseigné', 'Sans logement'] as $fin) {
            if (isset($lignes[$fin])) {
                $ligne = $lignes[$fin];
                unset($lignes[$fin]);
                $lignes[$fin] = $ligne;
            }
        }

        return ['kind' => 'stacked', 'title' => $titre, 'headers' => [$entete, 'Hommes', 'Femmes', 'Non renseigné'], 'rows' => array_values($lignes)];
    }

    /** Demandes irrecevables (`RecevabiliteDemandes::classer`, liste `rejetees`) de la campagne, ou de toutes les campagnes. */
    private function irrecevables(?string $campagneId): int
    {
        return count(app(AdmissionReportingService::class)->classement($campagneId ?? self::TOUTES_CAMPAGNES)['rejetees'] ?? []);
    }

    /** Catégories de la carte « Hommes et femmes » : clé de métrique => libellé. */
    public const CATEGORIES_GENRE = [
        'admission' => 'Demandes d’admission',
        'readmission' => 'Demandes de réadmission',
        'recevables' => 'Recevables',
        'non_recevables' => 'Non recevables',
        'deroges' => 'Dérogés',
    ];

    /**
     * Dossiers par catégorie et par sexe : « <catégorie> », « <catégorie> · Hommes », « <catégorie> · Femmes » (et
     * « · Non renseigné » s'il y en a), plus « Nombre de dérogations ».
     * Le volet (admission ou réadmission) suit `CriteresCampagne::voletsDemandes`, comme les listes de demandes : celui de la
     * campagne si elle n'en ouvre qu'un, sinon réadmission pour un ancien résident. Non recevable = refusé ou classé irrecevable ; dérogé = dossier
     * ayant une dérogation approuvée (bouton « Déroger » ou demande par dérogation). Le sexe est celui de l'étudiant.
     */
    private function genresAdmissions($query, array $eligibleStates, ?string $campagne = null): array
    {
        $demandes = (clone $query)->with(['campagne' => fn ($q) => $q->withTrashed()])
            ->get(['id_demande', 'etudiant_id', 'campagne_id', 'etat_dossier']);
        $regles = app(\App\Http\Services\AttributionRules::class);
        $sexes = \App\Models\Genre::query()->pluck('name', 'id')->map(fn ($nom) => $regles->sexeGenre($nom));
        $genreEtudiant = \App\Models\Etudiant::withTrashed()->whereIn('id_etudiant', $demandes->pluck('etudiant_id')->filter()->unique()->values())
            ->pluck('genre_id', 'id_etudiant');
        // Volets calculés campagne par campagne : voletsDemandes() rend un volet par étudiant.
        $criteres = app(\App\Http\Services\Eligibilite\CriteresCampagne::class);
        $volets = $demandes->groupBy('campagne_id')->map(fn ($lot) => $criteres->voletsDemandes($lot));
        $deroges = Schema::hasTable((new AdmissionDerogation)->getTable())
            ? AdmissionDerogation::query()->where('status', 'approved')->whereIn('demande_id', $demandes->modelKeys())
                ->distinct()->pluck('demande_id')->map(fn ($id) => (string) $id)->flip()
            : null;

        // Dossiers classés irrecevables par la page Admissions, même encore « Soumis » (carte « Irrecevables »).
        $classement = $campagne === null ? [] : app(AdmissionReportingService::class)->classement($campagne);
        $irrecevables = collect($classement['rejetees'] ?? [])
            ->map(fn ($etudiant) => (string) ($classement['demandes'][(string) $etudiant] ?? null)?->getKey())->filter()->flip();

        $compteurs = [];
        foreach ($demandes as $demande) {
            $volet = $volets[$demande->campagne_id][(string) $demande->etudiant_id] ?? 'admission';
            $categories = [$volet === 'readmission' ? 'readmission' : 'admission'];
            if (in_array($demande->etat_dossier, $eligibleStates, true)) {
                $categories[] = 'recevables';
            } elseif ($demande->etat_dossier === 'refuse' || $irrecevables->has((string) $demande->getKey())) {
                $categories[] = 'non_recevables';
            }
            if ($deroges?->has((string) $demande->getKey())) {
                $categories[] = 'deroges';
            }
            $sexe = match ($sexes[$genreEtudiant[$demande->etudiant_id] ?? null] ?? null) {
                'm' => 'Hommes',
                'f' => 'Femmes',
                default => 'Non renseigné',
            };
            foreach ($categories as $categorie) {
                $compteurs[$categorie][$sexe] = ($compteurs[$categorie][$sexe] ?? 0) + 1;
            }
        }

        $metrics = [];
        foreach (self::CATEGORIES_GENRE as $categorie => $libelle) {
            if ($categorie === 'deroges' && $deroges === null) {
                continue;
            }
            $parSexe = $compteurs[$categorie] ?? [];
            $metrics[$libelle] = array_sum($parSexe);
            $metrics[$libelle.' · Hommes'] = $parSexe['Hommes'] ?? 0;
            $metrics[$libelle.' · Femmes'] = $parSexe['Femmes'] ?? 0;
            if (($parSexe['Non renseigné'] ?? 0) > 0) {
                $metrics[$libelle.' · Non renseigné'] = $parSexe['Non renseigné'];
            }
        }
        if ($deroges !== null) {
            $metrics['Nombre de dérogations'] = $metrics['Dérogés'];
        }

        return $metrics;
    }

    /** Répartition affichée en anneau et tableau (modèle « Campagnes & admission » du tableau de bord). */
    private function breakdown(array $distribution, array $headers): array
    {
        return ['kind' => 'breakdown', 'headers' => $headers] + $distribution;
    }

    /** Libellés des valeurs enregistrées (graphiques de « Vie résidentielle »). */
    public const STATUTS_OT = ['en_attente' => 'En attente', 'en_cours' => 'En cours', 'en_attente_pieces' => 'En attente de pièces', 'termine' => 'Terminé', 'annule' => 'Annulé', 'reporte' => 'Reporté'];

    public const TYPES_OT = ['corrective' => 'Corrective', 'preventive' => 'Préventive', 'urgente' => 'Urgente'];

    public const STATUTS_RAPPORT = ['brouillon' => 'Brouillon', 'transmis' => 'Transmis', 'en_cours' => 'En cours', 'retourne' => 'Retourné', 'decision_prise' => 'Décision prise', 'cloture' => 'Clôturé'];

    /** Indicateurs des onglets repris dans la vue générale de « Vie résidentielle ». */
    private const INDICATEURS_VIE_CITE = [
        'Interventions', 'Demandes de sortie', 'Incidents signalés', 'Annonces',
        'Interventions ouvertes', 'OT résolus', 'Taux d’OT résolus (%)', 'Délai moyen de résolution (j)', 'Coût réel (F CFA)',
        'Sorties à réaliser', 'Sorties en retard', 'Demandes clôturées', 'États des lieux d’entrée', 'États des lieux de sortie',
        'Sanctions décidées', 'Vues des annonces',
    ];

    private const TITRES_VIE_CITE = [
        'maintenance' => 'Maintenance et ordres de travail', 'departs' => 'Départs et états des lieux',
        'discipline' => 'Discipline', 'annonces' => 'Annonces',
    ];

    /** Graphiques repris dans la vue générale de « Vie résidentielle », les départs (à la demande du CROU) et les annonces n’y ont que leurs chiffres. */
    private const GRAPHIQUES_VIE_CITE = ['Suivi des interventions', 'Gravité des incidents'];

    /**
     * Vie résidentielle : une vue générale, puis un onglet par domaine consultable par l’agent (maintenance et ordres de
     * travail, départs et états des lieux, discipline, annonces). La vue générale reprend les chiffres des onglets, sans
     * les recalculer ; un domaine non installé ou non autorisé n’y figure pas. Chaque onglet réunit ses indicateurs et ses
     * graphiques (sans les graphiques vides) ; sa liste détaillée vient de VieResidentielleReportingService.
     */
    private function vieResidentielle(array $period, ?string $cite, User $user): array
    {
        $onglets = array_filter([
            'maintenance' => $user->hasPermission('hebergement.maintenance.view') ? $this->maintenance($period, $cite) : [],
            'departs' => $user->hasPermission('hebergement.departs.view') ? $this->departs($period, $cite, $user) : [],
            'discipline' => array_filter([$this->discipline($period, $cite, $user)]),
            'annonces' => array_filter([$this->annonces($period, $user)]),
        ]);
        $sections = collect($onglets)->map(fn ($liste) => collect($liste)->filter()->values())->filter->isNotEmpty()
            ->map(fn ($liste, $onglet) => [
                'tab' => $onglet, 'title' => self::TITRES_VIE_CITE[$onglet], 'note' => '',
                'unavailable' => $liste->every(fn ($section) => $section['unavailable']),
                'metrics' => $liste->flatMap(fn ($section) => $section['metrics'])->all(),
                'tables' => $liste->flatMap(fn ($section) => $section['tables'])->filter(fn ($table) => $table['rows'] !== [])->values()->all(),
            ])->values();
        if ($sections->isEmpty()) {
            return [];
        }

        return [
            ['tab' => 'overview', 'title' => 'Vue générale', 'note' => 'Synthèse des domaines de la vie résidentielle.',
                'unavailable' => $sections->every(fn ($section) => $section['unavailable']),
                'metrics' => $sections->flatMap(fn ($section) => $section['metrics'])->only(self::INDICATEURS_VIE_CITE)->all(),
                'tables' => $sections->flatMap(fn ($section) => $section['tables'])->whereIn('title', self::GRAPHIQUES_VIE_CITE)->values()->all()],
            ...$sections->all(),
        ];
    }

    private function maintenance(array $period, ?string $cite): array
    {
        $orders = fn () => $this->scope(OrdreTravail::query(), $cite)->whereNull('deleted_at')->whereBetween('created_at', $period);
        return [$this->section('Maintenance', 'Cohorte des OT ouverts pendant la période. La résolution et le coût reflètent leur état actuel ; les OT supprimés sont exclus.', [OrdreTravail::class], function () use ($orders) {
            $query = $orders();
            $total = (clone $query)->count();
            // Même distinction que dans EtudiantMaintenance : les signalements étudiants sont déjà des OT.
            $demandes = (clone $query)->whereNotNull('etudiant_id');
            $signalees = (clone $demandes)->count();
            $closed = (clone $query)->where('statut', 'termine');
            $resolved = (clone $closed)->count();
            $corrective = (clone $query)->where('type_intervention', 'corrective')->count();
            $repeated = (clone $query)->where('statut', '!=', 'annule')->toBase()
                ->get(['chambre_id', 'equipement_id', 'categorie'])
                ->filter(fn ($row) => $row->equipement_id || ($row->chambre_id && $row->categorie))
                ->groupBy(fn ($row) => $row->equipement_id ? 'equipement:'.$row->equipement_id : 'chambre:'.$row->chambre_id.':'.$row->categorie)
                ->sum(fn ($rows) => $rows->count() - 1);

            return ['metrics' => array_filter([
                'Demandes de maintenance' => $signalees,
                'Étudiants demandeurs' => (clone $demandes)->distinct()->count('etudiant_id'),
                'Demandes de maintenance ouvertes' => (clone $demandes)->whereNotIn('statut', ['termine', 'annule'])->count(),
                'Demandes de maintenance résolues' => (clone $demandes)->where('statut', 'termine')->count(),
                'Demandes de maintenance annulées' => (clone $demandes)->where('statut', 'annule')->count(),
                'OT administratifs' => $total - $signalees,
                'Interventions' => $total,
                'Interventions en retard' => (clone $query)->whereNotIn('statut', ['termine', 'annule'])->whereDate('date_echeance', '<', today())->count(),
                'Interventions ouvertes' => (clone $query)->whereNotIn('statut', ['termine', 'annule'])->count(),
                'OT résolus' => $resolved,
                'Taux d’OT résolus (%)' => $this->percent($resolved, $total),
                'Taux de maintenance corrective (%)' => $this->percent($corrective, $total),
                'Incidents récurrents (%)' => $this->percent($repeated, (clone $query)->where('statut', '!=', 'annule')->count()),
                'Délai moyen de résolution (j)' => $this->meanDays($closed, 'created_at', 'date_resolution'),
                'Coût réel (F CFA)' => (float) (clone $query)->sum('cout_reel'),
            ], fn ($value) => $value !== null), 'tables' => [
                $this->distribution($query, 'statut', 'Suivi des interventions', self::STATUTS_OT),
                $this->distribution($query, 'type_intervention', 'Types d’intervention', self::TYPES_OT),
                $this->distribution($query, 'categorie', 'Catégories d’intervention', VieResidentielleReportingService::categories()),
                $this->rythme((clone $query)->toBase()->pluck('created_at'), 'Interventions'),
            ]];
        })];
    }

    private function discipline(array $period, ?string $cite, User $user): ?array
    {
        return $this->sectionFor($user, 'hebergement.discipline.view', 'Discipline', 'Rapports selon la date d’incident ; sanctions selon la date de décision.', [DisciplinaryReport::class, Sanction::class], function () use ($period, $cite) {
            $q = $this->scope(DisciplinaryReport::query(), $cite)->whereBetween('date_incident', $period);
            $sanctions = $this->scope(Sanction::query(), $cite)->whereBetween('date_decision', $period);
            $total = (clone $q)->count();
            $graves = (clone $q)->whereIn('gravite', ['grave', 'critique'])->count();
            $decides = (clone $q)->whereIn('statut', ['decision_prise', 'cloture'])->count();
            return ['metrics' => array_filter([
                'Incidents signalés' => $total,
                'Incidents à traiter' => (clone $q)->whereIn('statut', ['transmis', 'en_cours', 'retourne'])->count(),
                'Incidents décidés' => $decides, 'Incidents décidés (%)' => $this->percent($decides, $total),
                'Incidents graves ou critiques' => $graves, 'Incidents graves ou critiques (%)' => $this->percent($graves, $total),
                'Délai moyen de décision (j)' => $this->meanDays((clone $q)->toBase(), 'transmis_at', 'decision_at'),
                'Sanctions décidées' => $sanctions->count(),
            ], fn ($value) => $value !== null), 'tables' => [$this->distribution($q, 'statut', 'Suivi des rapports', self::STATUTS_RAPPORT), $this->distribution($q, 'gravite', 'Gravité des incidents', VieResidentielleReportingService::GRAVITES), $this->fusionnerLibelles($this->distribution($q, 'nature', 'Types d’incidents', \App\Services\EtudiantIncidents::NATURES)), $this->breakdown($this->distribution($sanctions, 'type', 'Sanctions prononcées', app(\App\Http\Services\CatalogueSanctions::class)->tous()->pluck('libelle', 'code')->all()), ['Type', 'Sanctions'])]];
        });
    }

    private function annonces(array $period, User $user): ?array
    {
        return $this->sectionFor($user, 'hebergement.annonces.view', 'Annonces', 'Vue globale de toutes les audiences, non filtrée par cité. Annonces créées dans la période ; vues cumulées à ce jour.', [Annonce::class], function () use ($period) {
            $q = Annonce::query()->whereBetween('created_at', $period);
            $total = (clone $q)->count();
            // Une vue par étudiant et par annonce ouverte ; indicateur absent si les lectures ne sont pas installées.
            $vues = EtudiantAnnonces::vues((clone $q)->select('id_annonce'))?->sum();
            $canaux = (clone $q)->get(['id_annonce', 'canaux'])->flatMap(fn ($annonce) => $annonce->canaux ?? [])->countBy()->sortDesc()
                ->map(fn ($nombre, $canal) => [VieResidentielleReportingService::CANAUX[$canal] ?? $canal, $nombre])->values()->all();
            $metrics = [
                'Annonces' => $total, 'Annonces publiées' => (clone $q)->where('statut', 'publie')->count(),
                'Vues des annonces' => $vues, 'Vues par annonce' => $total && $vues !== null ? round($vues / $total, 1) : null,
            ];
            // Envois par SMS et e-mail des annonces de la période.
            if (Schema::hasTable((new AnnonceDelivery)->getTable())) {
                $envois = AnnonceDelivery::query()->whereIn('annonce_id', (clone $q)->select('id_annonce'));
                $envoyes = (clone $envois)->where('status', 'sent')->count();
                $echecs = (clone $envois)->where('status', 'failed')->count();
                $metrics += ['Envois réussis' => $envoyes, 'Envois réussis (%)' => $this->percent($envoyes, $envoyes + $echecs), 'Envois en échec' => $echecs];
            }
            return ['metrics' => array_filter($metrics, fn ($value) => $value !== null), 'tables' => [
                $this->distribution($q, 'audience', 'Audience des annonces', VieResidentielleReportingService::AUDIENCES),
                $this->table('distribution', 'Canaux de diffusion', ['Canal', 'Annonces'], $canaux),
            ]];
        });
    }

    /** Demandes de sortie, états des lieux, calendrier des sorties et (agents des paiements) décomptes. */
    private function departs(array $period, ?string $cite, User $user): array
    {
        return [
            $this->section('Demandes de sortie', 'Demandes déposées dans la période. Une demande clôturée représente un départ finalisé ; une affectation annulée n’est pas comptée comme départ.', [DepartureRequest::class, Chambre::class], function () use ($period, $cite) {
                $q = $this->byRoom(DepartureRequest::query(), $cite)->whereBetween('date_demande', $period);
                return ['metrics' => ['Demandes de sortie' => (clone $q)->count(), 'Demandes clôturées' => (clone $q)->where('statut', 'cloturee')->count()], 'tables' => []];
            }),
            $this->section('États des lieux', 'Constats établis dans la période, selon leur date d’état des lieux.', [EtatDesLieux::class], function () use ($period, $cite) {
                $q = $this->scope(EtatDesLieux::query(), $cite, 'id_cite')->whereBetween('date_etat', $period);
                // Un résident reste en attente tant qu’au moins un constat du même type n’est pas signé par le CROU.
                $bilans = (clone $q)->select('type_etat')
                    ->selectRaw('COUNT(*) AS fiches')
                    ->selectRaw("COUNT(DISTINCT NULLIF(TRIM(id_etudiant), '')) AS residents")
                    ->selectRaw("SUM(CASE WHEN NULLIF(TRIM(signature_crou), '') IS NOT NULL THEN 1 ELSE 0 END) AS signes")
                    ->selectRaw("COUNT(DISTINCT CASE WHEN NULLIF(TRIM(signature_crou), '') IS NULL THEN NULLIF(TRIM(id_etudiant), '') END) AS attente")
                    ->groupBy('type_etat')->toBase()->get()->keyBy('type_etat');
                $metrics = [];
                foreach (['entree' => 'd’entrée', 'sortie' => 'de sortie'] as $type => $libelle) {
                    $bilan = $bilans->get($type);
                    $residents = (int) ($bilan->residents ?? 0);
                    $attente = (int) ($bilan->attente ?? 0);
                    $metrics["États des lieux $libelle"] = (int) ($bilan->fiches ?? 0);
                    $metrics["Constats $libelle signés"] = (int) ($bilan->signes ?? 0);
                    $metrics["Résidents avec état des lieux $libelle"] = $residents;
                    $metrics["Résidents avec tous les constats $libelle signés"] = $residents - $attente;
                    $metrics["Résidents en attente de signature $libelle"] = $attente;
                }
                if (Schema::hasTable((new DepartureSettlement)->getTable()) && Schema::hasTable((new DepartureRequest)->getTable())) {
                    $timeline = (clone $q)->where('type_etat', 'sortie')
                        ->join('departure_settlements', 'departure_settlements.etat_des_lieux_id', '=', 'etat_des_lieux.etat_des_lieux_id')
                        ->join('departure_requests', 'departure_requests.id_demande_sortie', '=', 'departure_settlements.demande_sortie_id');
                    $delay = $this->meanDays($timeline->toBase(), 'date_decision', 'date_etat');
                    if ($delay !== null) {
                        $metrics['Délai moyen après approbation (j)'] = $delay;
                    }
                }

                return ['metrics' => $metrics, 'tables' => []];
            }),
            // Sans limite de période : la période s'arrête au jour même, une sortie à venir n'y figurerait jamais.
            $this->section('Sorties à réaliser', 'Sorties approuvées et pas encore clôturées, sans limite de période.', [DepartureRequest::class, Chambre::class], function () use ($cite) {
                $sorties = app(VieResidentielleReportingService::class)->sortiesAFaire($this->byRoom(DepartureRequest::query(), $cite));

                return ['metrics' => ['Sorties à réaliser' => (clone $sorties)->count(), 'Sorties en retard' => (clone $sorties)->whereDate('date_sortie_prevue', '<', today())->count()], 'tables' => []];
            }),
            $this->sectionFor($user, 'hebergement.paiements.view', 'Décomptes de sortie', 'Décomptes créés dans la période ; montants calculés au départ, distincts des encaissements.', [DepartureSettlement::class, Chambre::class], function () use ($period, $cite) {
                $q = $this->byRoom(DepartureSettlement::query(), $cite)->whereBetween('created_at', $period);
                $total = (clone $q)->count();

                return ['metrics' => [
                    'Décomptes' => $total,
                    'Retenues (F CFA)' => (float) (clone $q)->sum('total_retenues'),
                    'Retenues pour dégradations (F CFA)' => (float) (clone $q)->sum('total_degradations'),
                    'Solde débiteur (F CFA)' => (float) (clone $q)->sum('solde_debiteur'),
                    'Préavis non respectés' => (clone $q)->whereColumn('preavis_effectif_jours', '<', 'preavis_requis_jours')->count(),
                ], 'tables' => []];
            }),
        ];
    }

    private function audit(array $period): array
    {
        return [
            $this->section('Journal et connexions', 'Activité enregistrée par CROU sur la période, toutes cités confondues. Les opérations échouées ne sont pas comptées.', [ActivityLog::class], function () use ($period) {
                $query = ActivityLog::whereBetween('created_at', $period)->where(fn ($q) => $q->whereNull('success')->orWhere('success', true));
                $logins = (clone $query)->where('action', 'login')->whereNotNull('actor_id');
                $operations = (clone $query)->whereIn('action', ['create', 'update', 'delete']);

                return ['metrics' => ['Événements enregistrés' => (clone $query)->count(), 'Connexions enregistrées' => (clone $logins)->count(), 'Opérations enregistrées' => (clone $operations)->count()], 'tables' => [
                    $this->monthly($logins, 'created_at', 'Connexions par mois'),
                    $this->distribution($operations, 'action', 'Opérations par action', ['create' => 'Création', 'update' => 'Modification', 'delete' => 'Suppression']),
                ]];
            }),
            $this->section('Transitions de dossiers', 'Changements de statut enregistrés pendant la période. Seuls des volumes agrégés sont affichés.', [DossierTransition::class], function () use ($period) {
                $query = DossierTransition::whereBetween('created_at', $period);
                $rows = (clone $query)->selectRaw('ancien_etat, nouvel_etat, COUNT(*) as total')
                    ->groupBy('ancien_etat', 'nouvel_etat')->orderByDesc('total')->toBase()->get()->map(fn ($row) => [
                        DossierWorkflow::LABELS[$row->ancien_etat] ?? '—',
                        DossierWorkflow::LABELS[$row->nouvel_etat] ?? ($row->nouvel_etat ?: '—'),
                        (int) $row->total,
                    ])->all();

                return ['metrics' => ['Transitions' => $query->count()], 'tables' => [
                    $this->table('detail', 'Changements d’état', ['Ancien état', 'Nouvel état', 'Transitions'], $rows),
                ]];
            }),
            $this->section('Supervision technique', 'Les mesures de disponibilité, de latence, de charge serveur et de connexions simultanées nécessitent une source de télémétrie. Le journal applicatif ne fournit pas ces mesures.', [], fn () => ['metrics' => [], 'tables' => []]),
        ];
    }

    /** Unités entrées et sorties du stock central (et non nombre d'opérations) par jour : le graphique choisit sa période. */
    private function mouvementsParJour(Carbon $fin): array
    {
        return $this->table('aire', 'Entrées et sorties', ['Jour', 'Entrées', 'Sorties'],
            EquipementMouvement::query()->where('created_at', '<=', $fin->toDateTimeString())
                ->selectRaw('DATE(created_at) as jour')
                ->selectRaw("SUM(CASE WHEN type = 'entry' THEN quantity ELSE 0 END) as entrees")
                ->selectRaw("SUM(CASE WHEN type = 'exit' THEN quantity ELSE 0 END) as sorties")
                ->groupByRaw('DATE(created_at)')->orderBy('jour')->toBase()->get()
                ->map(fn ($ligne) => [(string) $ligne->jour, (float) $ligne->entrees, (float) $ligne->sorties])->all());
    }

    /** Matériel encore dans les cités, d'après affectationsParCite() : indicateurs de la vue générale et répartition par cité. */
    private function materielDesCites(array $affectations): array
    {
        $lignes = collect($affectations['rows']);
        $somme = fn (int $colonne) => $lignes->sum(fn ($ligne) => $ligne[$colonne]);
        $total = $somme(4);
        $parCite = $lignes->groupBy(fn ($ligne) => $ligne[0])->map(fn ($lots) => $lots->sum(fn ($ligne) => $ligne[4]))
            ->filter(fn ($unites) => $unites > 0)->sortDesc();
        $metrics = ['Unités dans les cités' => $total, 'Cités équipées' => $parCite->except('Cité supprimée')->count()];
        foreach (['Bon état' => 5, 'État moyen' => 6, 'Défectueux' => 7, 'Autre état' => 8] as $etat => $colonne) {
            // « Autre état » seulement s'il y en a.
            if ($etat !== 'Autre état' || $somme($colonne) > 0) {
                $metrics += [$etat => $somme($colonne), $etat.' (%)' => $this->percent($somme($colonne), $total) ?? 0];
            }
        }

        return [$metrics, $this->table('breakdown', 'Matériel par cité', ['Cité', 'Unités'],
            $parCite->map(fn ($unites, $cite) => [(string) $cite, $unites])->values()->all())];
    }

    private function affectationsParCite(?string $cite): array
    {
        $existantes = Cite::withoutGlobalScopes()->whereNull('deleted_at')->pluck('id_cite');
        $rows = EquipementAffectation::query()
            ->when($cite, fn ($query) => $query->where('cite_id', $cite))
            ->select(['cite_id', 'equipement_id'])
            ->selectRaw('SUM(quantite) as envois')
            ->selectRaw('SUM(CASE WHEN returned_at IS NOT NULL THEN quantite ELSE 0 END) as retours')
            ->selectRaw("SUM(CASE WHEN returned_at IS NULL AND etat = 'bon' THEN quantite ELSE 0 END) as bon")
            ->selectRaw("SUM(CASE WHEN returned_at IS NULL AND etat = 'moyen' THEN quantite ELSE 0 END) as moyen")
            ->selectRaw("SUM(CASE WHEN returned_at IS NULL AND etat = 'defectueux' THEN quantite ELSE 0 END) as defectueux")
            ->groupBy('cite_id', 'equipement_id')
            ->with(['cite:id_cite,name', 'equipement:equipement_id,name'])
            ->get()->map(function ($lot) use ($existantes) {
                $surPlace = (int) $lot->envois - (int) $lot->retours;
                return [
                    // Jamais l'identifiant technique : cité supprimée, ou hors du périmètre de l'agent.
                    $lot->cite?->name ?? ($existantes->contains($lot->cite_id) ? 'Autre cité' : 'Cité supprimée'),
                    $lot->equipement?->name ?? 'Équipement supprimé',
                    (int) $lot->envois, (int) $lot->retours, $surPlace,
                    (int) $lot->bon, (int) $lot->moyen, (int) $lot->defectueux,
                    $surPlace - $lot->bon - $lot->moyen - $lot->defectueux,
                ];
            })->sort()->values()->all();

        return $this->table('detail', 'Équipements par cité',
            ['Cité', 'Équipement', 'Envoyés', 'Retournés', 'Sur place', 'Bon état', 'État moyen', 'Défectueux', 'Autre état'], $rows);
    }

    private function sections(string $module, Carbon $start, Carbon $end, ?string $cite, User $user, ?string $campagne = null): array
    {
        $period = [$start->toDateString(), $end->toDateTimeString()];
        switch ($module) {
            case 'parc-immobilier':
                return app(ParkReportingService::class)->sections($start, $end, $cite, $user);
            case 'audit':
                return $this->audit($period);
            case 'equipements':
                $overview = $this->section('Stock et mouvements', 'Stock central global, sans rattachement à une cité. Stock actuel et mouvements de la période.', [Equipement::class, EquipementMouvement::class], function () use ($period, $end) {
                    $movements = EquipementMouvement::query();
                    $totals = (clone $movements)->select('equipement_id')
                        ->selectRaw("SUM(CASE WHEN type = 'entry' THEN quantity WHEN type = 'exit' THEN -quantity ELSE 0 END) as balance")
                        ->selectRaw("SUM(CASE WHEN type = 'entry' AND created_at BETWEEN ? AND ? THEN quantity ELSE 0 END) as entries", $period)
                        ->selectRaw("SUM(CASE WHEN type = 'exit' AND created_at BETWEEN ? AND ? THEN quantity ELSE 0 END) as exits", $period)
                        ->groupBy('equipement_id')->toBase()->get()->keyBy('equipement_id');
                    $types = Schema::hasTable((new TypeEquipement)->getTable())
                        ? TypeEquipement::query()->pluck('name', 'id_type_equipement') : collect();
                    $stock = Equipement::query()->whereNull('deleted_at')->toBase()->get();
                    $quantity = fn ($row) => $row->stock_actuel ?? ($totals[$row->equipement_id]->balance ?? $row->stock_initial ?? 0);
                    $rows = $stock->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)->map(function ($row) use ($quantity, $types, $totals) {
                        $current = (float) $quantity($row);
                        $movement = $totals->get($row->equipement_id);
                        return [
                            $row->name ?? $row->equipement_id, $types->get($row->type_equipement_id ?? '', 'Non renseigné'),
                            (float) $row->stock_initial, (float) ($movement->entries ?? 0), (float) ($movement->exits ?? 0),
                            $current, (float) $row->threshold,
                            $current <= 0 ? 'Rupture' : ($current <= $row->threshold ? 'Stock faible' : 'Disponible'),
                        ];
                    })->values()->all();
                    $movements->whereBetween('created_at', $period);
                    $parType = $this->table('breakdown', 'Stock central par type', ['Type', 'Unités'],
                        collect($rows)->groupBy(fn ($row) => $row[1])->map(fn ($lignes) => $lignes->sum(fn ($row) => max(0, $row[5])))
                            ->sortDesc()->map(fn ($unites, $type) => [(string) $type, $unites])->values()->all());
                    // Une carte par état de stock, avec sa part des références.
                    $niveaux = collect(['Disponible' => 'Stocks disponibles', 'Stock faible' => 'Stocks faibles', 'Rupture' => 'Stocks en rupture'])
                        ->flatMap(function ($libelle, $etat) use ($rows) {
                            $nombre = count(array_filter($rows, fn ($row) => $row[7] === $etat));

                            return [$libelle => $nombre, $libelle.' (%)' => $this->percent($nombre, count($rows)) ?? 0];
                        })->all();
                    return ['rows' => $rows, 'metrics' => $niveaux + ['Références' => $stock->count(), 'Unités en stock' => $stock->sum($quantity), 'Références au seuil d’alerte' => $stock->filter(fn ($row) => $quantity($row) <= $row->threshold)->count(), 'Unités entrées' => (float) (clone $movements)->where('type', 'entry')->sum('quantity'), 'Unités sorties' => (float) (clone $movements)->where('type', 'exit')->sum('quantity')], 'tables' => [$parType, $this->mouvementsParJour($end)]];
                });
                $sections = [['tab' => 'overview'] + \Illuminate\Support\Arr::except($overview, 'rows'), [
                    'tab' => 'equipements', 'title' => 'Inventaire',
                    'note' => 'Stock central actuel. Les entrées et sorties concernent la période sélectionnée.',
                    'unavailable' => $overview['unavailable'], 'metrics' => [],
                    'tables' => [$this->table('detail', 'Inventaire des équipements',
                        ['Équipement', 'Type', 'Stock initial', 'Entrées', 'Sorties', 'Stock actuel', 'Seuil', 'État'], $overview['rows'] ?? [])],
                ]];
                if (!$overview['unavailable'] && Schema::hasTable('equipement_affectations')) {
                    $affectations = $this->affectationsParCite($cite);
                    [$metrics, $parCite] = $this->materielDesCites($affectations);
                    $sections[0]['metrics'] += $metrics;
                    // « Stock central par type » et « Matériel par cité » côte à côte, puis les mouvements sur toute la ligne.
                    array_splice($sections[0]['tables'], 1, 0, [$parCite]);
                    $sections[] = [
                        'tab' => 'affectations', 'title' => 'Équipements par cité',
                        'note' => 'Envois et retours cumulés depuis le début ; les états concernent les équipements encore sur place.',
                        'unavailable' => false, 'metrics' => [], 'tables' => [$affectations],
                    ];
                }

                return $sections;
            case 'campagnes':
                return $this->admissions($period, $cite, $user, $campagne);
            case 'residents':
                return $this->residents($cite, $campagne);
            case 'entree-logement':
                return [
                    $this->section('Notifications', 'Messages créés dans la période, état actuel de distribution. La cité est celle de l’affectation liée au message.', [HousingEntryMessage::class, AssignationChambre::class, Chambre::class], function () use ($period, $cite) {
                        $q = HousingEntryMessage::query()->whereBetween('created_at', $period)->when($cite, fn ($q) => $q->whereIn('assignment_id', $this->assignments($cite)->select('id_assignation')));
                        return ['metrics' => ['Messages' => (clone $q)->count(), 'Messages lus' => (clone $q)->whereNotNull('read_at')->count()], 'tables' => [$this->distribution($q, 'status', 'Distribution des messages')]];
                    }),
                    $this->section('Rendez-vous d’entrée', 'Rendez-vous dont la date prévue est dans la période.', [HousingEntryAppointment::class, AssignationChambre::class, Chambre::class], function () use ($period, $cite) {
                        $q = HousingEntryAppointment::query()->whereBetween('starts_at', $period)->when($cite, fn ($q) => $q->whereIn('assignment_id', $this->assignments($cite)->select('id_assignation')));
                        return ['metrics' => ['Rendez-vous' => $q->count()], 'tables' => [$this->distribution($q, 'status', 'État des rendez-vous')]];
                    }),
                ];
            case 'vie-cite':
                return $this->vieResidentielle($period, $cite, $user);
            case 'finances':
                return $this->finances($campagne, $user);
            case 'parametrage-herb':
                return [$this->section('Référentiels de l’hébergement', 'Configuration actuelle globale. Les filtres de période et de cité ne s’appliquent pas aux référentiels.', [TypeChambre::class, TypeCite::class, TypeEquipement::class], fn () => ['metrics' => ['Types de chambre' => TypeChambre::query()->count(), 'Types de cité' => TypeCite::query()->count(), 'Types d’équipement' => TypeEquipement::query()->count()], 'tables' => []])];
        }
        return [];
    }
}
