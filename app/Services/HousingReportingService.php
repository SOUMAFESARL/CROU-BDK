<?php

namespace App\Services;

use App\Http\Services\DossierWorkflow;
use App\Models\{ActivityLog, AdmissionDerogation, Campagne, Cite, DossierTransition, Reclamation, AssignationChambre, Chambre, DemandeEtudiant, DepartureRequest, DepartureSettlement, DisciplinaryReport, Equipement, EquipementAffectation, EquipementMouvement, EtatDesLieux, HousingEntryAppointment, HousingEntryMessage, Loyer, OnlinePayment, OrdreTravail, Paiement, Sanction, TypeChambre, TypeCite, TypeEquipement, Annonce};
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
        'vie-cite' => ['hebergement.maintenance.view', 'hebergement.discipline.view', 'hebergement.annonces.view'],
        'departs' => ['hebergement.departs.view'],
        'finances' => ['hebergement.paiements.view'],
        'parametrage-herb' => ['hebergement.parametrage.view'],
        'maintenance' => ['hebergement.maintenance.view'],
        'direction' => ['dashboard.view'],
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
        'departs' => 'Départs et états des lieux',
        'finances' => 'Loyers et paiements',
        'parametrage-herb' => 'Paramétrage de l’hébergement',
        'maintenance' => 'Maintenance et ordres de travail',
        'direction' => 'Synthèse de direction',
        'audit' => 'Supervision et audit',
    ];

    /** Valeur du choix « Campagne affichée » (module campagnes) qui retient les dossiers de toutes les campagnes. */
    public const TOUTES_CAMPAGNES = 'toutes';

    /**
     * @param  string|null  $campagne  module campagnes : identifiant de la campagne affichée, TOUTES_CAMPAGNES, ou null
     *                                  pour les dossiers déposés pendant la période (synthèse de direction).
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
     * Indicateurs groupés par thème côté React (DISPOSITIONS['campagnes'] de kpi-groupes.tsx), puis quatre graphiques sur
     * deux colonnes : « États du dossier » | « Niveaux d’étude », puis « Attributions par type demandé » | « Dossiers par
     * campagne » (« Dépôts par mois » quand une seule campagne est affichée). Les clés « Taux d’attribution (%) » et
     * « Taux de réadmission (%) » sont reprises par la synthèse de direction.
     *
     * $campagne : la campagne choisie (tous ses dossiers, sans limite de période), TOUTES_CAMPAGNES (tous les dossiers),
     * ou null : dossiers déposés pendant la période (synthèse de direction).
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
        $note = 'Dossiers de la campagne affichée (ou déposés pendant la période) et leur état actuel. Le taux d’attribution porte sur les dossiers recevables ou admis.';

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
            // de chaque étudiant de la campagne affichée. Pas de sens hors du choix d'une campagne (synthèse de direction).
            if ($campagne !== null) {
                $irrecevables = $this->irrecevables($uneCampagne ? $campagne : null);
                $metrics += ['Dossiers irrecevables' => $irrecevables, 'Dossiers irrecevables (%)' => $this->percent($irrecevables, $total)];
            }
            // Demandes d'admission ou de réadmission, recevables, non recevables (refusées) et dérogées, chacune avec ses
            // hommes et ses femmes (« Incomplets » et « Délai de première décision » retirés à la demande du CROU).
            $metrics += $this->genresAdmissions($query, $eligibleStates);

            // Attributions définitives liées aux dossiers de la période ; délai du dépôt à la date d’affectation.
            $assignments = $this->assignments($cite)->confirmees();
            $attributed = (clone $query)->whereIn('assignation_id', (clone $assignments)->select('id_assignation'));
            $attributions = (clone $attributed)->count();
            $timeline = (clone $attributed)->joinSub($assignments->select('id_assignation', 'date_assignation'), 'assignment', 'assignment.id_assignation', '=', 'demande.assignation_id')
                ->selectRaw('COALESCE(demande.date_demande, demande.created_at) as submitted_at, assignment.date_assignation');
            $metrics += [
                'Dossiers avec attribution confirmée' => $attributions,
                'Taux d’attribution (%)' => $this->percent($attributions, $eligible),
                'Délai moyen d’attribution (j)' => $this->meanDays(
                    \Illuminate\Support\Facades\DB::query()->fromSub($timeline->toBase(), 'timeline'), 'submitted_at', 'date_assignation'
                ),
            ];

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
                $this->etatsParEtape($query, $campagne),
                $this->niveauxParGenre($query),
                $this->distribution($attributed, 'type_hebergement_souhaite', 'Attributions par type demandé', self::TYPES_HEBERGEMENT),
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

    /** Types d'hébergement demandés (`DemandeEtudiant::getTypeHebergementFormatteAttribute`). */
    private const TYPES_HEBERGEMENT = [
        'chambre_individuelle' => 'Chambre individuelle', 'chambre_partagee' => 'Chambre partagée', 'studio' => 'Studio', 'appartement' => 'Appartement',
    ];

    /**
     * Étapes du graphique « États du dossier », dans l'ordre du parcours : en instruction, retenus, écartés. Les dossiers
     * soumis d'une campagne prennent leur état réel (AdmissionReportingService::SOUS_ETATS), comme la page Admissions.
     */
    private const ETAPES_ETATS = [
        'instruction' => ['en_examen', 'recevable', 'en_attente', 'soumis', 'en_etude', 'incomplet'],
        'retenus' => ['eligible', 'confirme', 'pre_attribue', 'accepte', 'attribue_definitif', 'cloture'],
        'ecartes' => ['irrecevable', 'refuse', 'annule', 'expire'],
    ];

    /**
     * « États du dossier » en parcours (`kind` pipeline) : lignes [libellé, dossiers, étape] dans l'ordre du parcours,
     * sans les états vides ; un état inconnu va en fin d'instruction.
     */
    private function etatsParEtape($query, ?string $campagne): array
    {
        $sousEtats = $campagne === null ? [] : app(AdmissionReportingService::class)->sousEtats($campagne);
        $compteurs = [];
        foreach ((clone $query)->toBase()->get(['id_demande', 'etat_dossier']) as $demande) {
            $cle = $sousEtats[(string) $demande->id_demande] ?? ((string) $demande->etat_dossier ?: 'non_renseigne');
            $compteurs[$cle] = ($compteurs[$cle] ?? 0) + 1;
        }
        $libelles = AdmissionReportingService::SOUS_ETATS + AdmissionReportingService::libellesEtats() + ['non_renseigne' => 'Non renseigné'];
        $rows = [];
        foreach (self::ETAPES_ETATS as $etape => $etats) {
            foreach ($etats as $etat) {
                if (isset($compteurs[$etat])) {
                    $rows[] = [$libelles[$etat] ?? $etat, $compteurs[$etat], $etape];
                    unset($compteurs[$etat]);
                }
            }
            if ($etape === 'instruction') {
                foreach ($compteurs as $etat => $total) {
                    if (! in_array($etat, array_merge(...array_values(self::ETAPES_ETATS)), true)) {
                        $rows[] = [$libelles[$etat] ?? $etat, $total, 'instruction'];
                        unset($compteurs[$etat]);
                    }
                }
            }
        }

        return ['kind' => 'pipeline', 'title' => 'États du dossier', 'headers' => ['État', 'Dossiers', 'Étape'], 'rows' => $rows];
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
        return $this->rythme((clone $query)->selectRaw('COALESCE(date_demande, created_at) as depot')->toBase()->pluck('depot'), 'Dépôts');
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
     * quatre graphiques sur deux colonnes : « Résidents par cité » | « Niveaux d’étude », puis « Résidents par type de
     * chambre » | « Entrées par jour / semaine / mois ». Onglet « Détail des résidents » (liste, filtres, exports).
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
                $this->rythme($residents->pluck('entree'), 'Entrées'),
            ]];
        });

        return [
            ['tab' => 'overview'] + $section,
            ['tab' => 'residents'] + $this->section('Détail des résidents', 'Étudiants résidents de la campagne affichée.', [], fn () => ['metrics' => [], 'tables' => []]),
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
     * « · Non renseigné » s'il y en a), plus « Nombre de dérogations », « Réadmissions validées » et « Taux de réadmission (%) ».
     * Le volet (admission ou réadmission) suit `CriteresCampagne::voletsDemandes`, comme les listes de demandes : celui de la
     * campagne si elle n'en ouvre qu'un, sinon réadmission pour un ancien résident. Non recevable = refusé ; dérogé = dossier
     * ayant une dérogation approuvée (bouton « Déroger » ou demande par dérogation). Le sexe est celui de l'étudiant.
     */
    private function genresAdmissions($query, array $eligibleStates): array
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

        $compteurs = [];
        $validees = 0;
        foreach ($demandes as $demande) {
            $volet = $volets[$demande->campagne_id][(string) $demande->etudiant_id] ?? 'admission';
            $categories = [$volet === 'readmission' ? 'readmission' : 'admission'];
            if (in_array($demande->etat_dossier, $eligibleStates, true)) {
                $categories[] = 'recevables';
            } elseif ($demande->etat_dossier === 'refuse') {
                $categories[] = 'non_recevables';
            }
            if ($deroges?->has((string) $demande->getKey())) {
                $categories[] = 'deroges';
            }
            $validees += $volet === 'readmission' && in_array($demande->etat_dossier, array_slice($eligibleStates, 1), true) ? 1 : 0;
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
        $readmissions = $metrics['Demandes de réadmission'];

        return $metrics + ['Réadmissions validées' => $validees, 'Taux de réadmission (%)' => $this->percent($validees, $readmissions)];
    }

    /** Répartition affichée en anneau et tableau (modèle « Campagnes & admission » du tableau de bord). */
    private function breakdown(array $distribution, array $headers): array
    {
        return ['kind' => 'breakdown', 'headers' => $headers] + $distribution;
    }

    private function maintenance(array $period, ?string $cite, bool $details = false): array
    {
        $orders = fn () => $this->scope(OrdreTravail::query(), $cite)->whereNull('deleted_at')->whereBetween('created_at', $period);
        $overview = $this->section('Maintenance', 'Cohorte des OT ouverts pendant la période. La résolution et le coût reflètent leur état actuel ; les OT supprimés sont exclus.', [OrdreTravail::class], function () use ($orders) {
            $query = $orders();
            $total = (clone $query)->count();
            $closed = (clone $query)->where('statut', 'termine');
            $resolved = (clone $closed)->count();
            $corrective = (clone $query)->where('type_intervention', 'corrective')->count();
            $repeated = (clone $query)->where('statut', '!=', 'annule')->toBase()
                ->get(['chambre_id', 'equipement_id', 'categorie'])
                ->filter(fn ($row) => $row->equipement_id || ($row->chambre_id && $row->categorie))
                ->groupBy(fn ($row) => $row->equipement_id ? 'equipement:'.$row->equipement_id : 'chambre:'.$row->chambre_id.':'.$row->categorie)
                ->sum(fn ($rows) => $rows->count() - 1);

            return ['metrics' => array_filter([
                'Interventions' => $total,
                'Interventions ouvertes' => (clone $query)->whereNotIn('statut', ['termine', 'annule'])->count(),
                'OT résolus' => $resolved,
                'Taux d’OT résolus (%)' => $this->percent($resolved, $total),
                'Taux de maintenance corrective (%)' => $this->percent($corrective, $total),
                'Incidents récurrents (%)' => $this->percent($repeated, (clone $query)->where('statut', '!=', 'annule')->count()),
                'Délai moyen de résolution (j)' => $this->meanDays($closed, 'created_at', 'date_resolution'),
                'Coût réel (F CFA)' => (float) (clone $query)->sum('cout_reel'),
            ], fn ($value) => $value !== null), 'tables' => [
                $this->distribution($query, 'statut', 'Suivi des interventions'),
                $this->distribution($query, 'type_intervention', 'Types d’intervention'),
                $this->distribution($query, 'categorie', 'Catégories'),
                $this->monthly($query, 'created_at', 'Interventions par mois'),
            ]];
        });

        if (!$details) {
            return [$overview];
        }

        return [
            ['tab' => 'overview'] + $overview,
            $this->section('Historique des réparations', 'Derniers 100 OT correctifs ou urgents de la période, avec la chambre ou le matériel concerné.', [OrdreTravail::class, Chambre::class, Equipement::class, Cite::class], function () use ($orders) {
                $rows = $orders()->whereIn('type_intervention', ['corrective', 'urgente'])->with(['residence', 'chambre', 'equipement'])
                    ->latest('created_at')->limit(100)->get()->map(fn ($ot) => [
                        $ot->created_at?->format('d/m/Y') ?? '—', $ot->numero_ot ?? '—', $ot->residence?->name ?? '—',
                        $ot->chambre?->numero_chambre ?? '—', $ot->equipement?->name ?? '—', $ot->titre ?? '—',
                        $ot->statut_label ?? '—', $ot->cout_reel === null ? '—' : (float) $ot->cout_reel,
                    ])->all();

                return ['metrics' => [], 'tables' => [$this->table('detail', 'Ordres de travail', ['Créé le', 'OT', 'Résidence', 'Chambre', 'Équipement', 'Intervention', 'Statut', 'Coût (F CFA)'], $rows)]];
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

    private function direction(Carbon $start, Carbon $end, ?string $cite, User $user): array
    {
        $kpis = [
            'parc-immobilier' => ['Occupation / lits exploitables (%)', 'Chambres hors service'],
            'campagnes' => ['Taux d’attribution (%)', 'Taux de réadmission (%)'],
            'vie-cite' => ['Interventions', 'Délai moyen de résolution (j)', 'Incidents signalés'],
            'departs' => ['Demandes clôturées', 'Retenues pour dégradations (F CFA)'],
            'finances' => ['Taux d’impayés échus (%)', 'Recettes locatives cumulées (F CFA)', 'Dont loyers (F CFA)'],
        ];
        $visible = $this->visibleModules($user);
        $sections = [];
        foreach ($kpis as $module => $keys) {
            if (!isset($visible[$module])) {
                continue;
            }
            $source = collect($this->sections($module, $start, $end, $cite, $user))->filter();
            $metrics = $source->flatMap(fn ($section) => $section['metrics'])->only($keys)->all();
            if ($metrics !== []) {
                $tables = $source->flatMap(fn ($section) => $section['tables'])
                    ->filter(fn ($table) => in_array($table['kind'], ['monthly', 'comparison'], true))->take(1)->values()->all();
                $sections[] = $this->section($visible[$module], 'Indicateurs issus du rapport correspondant.', [], fn () => ['metrics' => $metrics, 'tables' => $tables]);
            }
        }

        $sections[] = $this->section('Indice global de performance', 'Le calcul du score composite nécessite des pondérations validées par le CROU.', [], fn () => ['metrics' => [], 'tables' => []]);

        return $sections;
    }

    private function affectationsParCite(?string $cite): array
    {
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
            ->get()->map(function ($lot) {
                $surPlace = (int) $lot->envois - (int) $lot->retours;
                return [
                    $lot->cite?->name ?? $lot->cite_id, $lot->equipement?->name ?? $lot->equipement_id,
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
            case 'direction':
                return $this->direction($start, $end, $cite, $user);
            case 'audit':
                return $this->audit($period);
            case 'maintenance':
                return $this->maintenance($period, $cite, true);
            case 'equipements':
                $overview = $this->section('Stock et mouvements', 'Stock central global, sans rattachement à une cité. Stock actuel et mouvements de la période.', [Equipement::class, EquipementMouvement::class], function () use ($period) {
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
                    return ['rows' => $rows, 'metrics' => ['Références' => $stock->count(), 'Unités en stock' => $stock->sum($quantity), 'Références au seuil d’alerte' => $stock->filter(fn ($row) => $quantity($row) <= $row->threshold)->count(), 'Unités entrées' => (float) (clone $movements)->where('type', 'entry')->sum('quantity'), 'Unités sorties' => (float) (clone $movements)->where('type', 'exit')->sum('quantity')], 'tables' => [$this->distribution($movements, 'type', 'Mouvements de la période', ['entry' => 'Entrée', 'exit' => 'Sortie'])]];
                });
                $detail = [
                    'tab' => 'equipements', 'title' => 'Détail des équipements',
                    'note' => 'Stock central actuel. Les entrées et sorties concernent la période sélectionnée.',
                    'unavailable' => $overview['unavailable'], 'metrics' => [],
                    'tables' => [$this->table('detail', 'Inventaire des équipements',
                        ['Équipement', 'Type', 'Stock initial', 'Entrées', 'Sorties', 'Stock actuel', 'Seuil', 'État'], $overview['rows'] ?? [])],
                ];
                if (!$overview['unavailable']) {
                    $overview['tables'][] = $this->table('detail', 'Disponibilités en stock central',
                        ['Équipement', 'Type', 'Quantité disponible'],
                        array_map(fn ($row) => [$row[0], $row[1], $row[5]], $overview['rows']));
                    if (Schema::hasTable('equipement_affectations')) {
                        $affectations = $this->affectationsParCite($cite);
                        $detail['tables'][] = $affectations;
                        // La colonne « Sur place » déduit déjà les retours de chaque équipement.
                        $parCite = collect($affectations['rows'])->groupBy(fn ($row) => $row[0])
                            ->map(fn ($lots) => $lots->sum(fn ($row) => $row[4]))
                            ->filter(fn ($total) => $total > 0)
                            ->sortDesc()
                            ->map(fn ($total, $nom) => [(string) $nom, $total])->values()->all();
                        $overview['tables'][] = $this->table('pie', 'Stock sur place par cité',
                            ['Cité', 'Équipements sur place'], $parCite);
                    }
                }
                unset($overview['rows']);
                return [['tab' => 'overview'] + $overview, $detail];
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
                return [
                    ...($user->hasPermission('hebergement.maintenance.view') ? $this->maintenance($period, $cite) : []),
                    $this->sectionFor($user, 'hebergement.discipline.view', 'Discipline', 'Rapports selon la date d’incident ; sanctions selon la date de décision.', [DisciplinaryReport::class, Sanction::class], function () use ($period, $cite) {
                        $q = $this->scope(DisciplinaryReport::query(), $cite)->whereBetween('date_incident', $period);
                        $sanctions = $this->scope(Sanction::query(), $cite)->whereBetween('date_decision', $period);
                        return ['metrics' => ['Incidents signalés' => (clone $q)->count(), 'Sanctions décidées' => $sanctions->count()], 'tables' => [$this->distribution($q, 'statut', 'Suivi des rapports'), $this->distribution($q, 'gravite', 'Gravité des incidents'), $this->distribution($q, 'nature', 'Types d’incidents'), $this->distribution($sanctions, 'type', 'Sanctions prononcées')]];
                    }),
                    $this->sectionFor($user, 'hebergement.annonces.view', 'Annonces', 'Vue globale de toutes les audiences, non filtrée par cité. Annonces créées dans la période ; vues cumulées à ce jour.', [Annonce::class], function () use ($period) {
                        $q = Annonce::query()->whereBetween('created_at', $period);
                        return ['metrics' => ['Annonces' => (clone $q)->count(), 'Vues cumulées' => (int) (clone $q)->sum('vues')], 'tables' => [$this->distribution($q, 'statut', 'Publication')]];
                    }),
                ];
            case 'departs':
                return [
                    $this->section('Demandes de sortie', 'Demandes déposées dans la période. Une demande clôturée représente un départ finalisé ; une affectation annulée n’est pas comptée comme départ.', [DepartureRequest::class, Chambre::class], function () use ($period, $cite) {
                        $q = $this->byRoom(DepartureRequest::query(), $cite)->whereBetween('date_demande', $period);
                        return ['metrics' => ['Demandes de sortie' => (clone $q)->count(), 'Demandes clôturées' => (clone $q)->where('statut', 'cloturee')->count()], 'tables' => [$this->distribution($q, 'statut', 'Suivi des départs'), $this->distribution($q, 'motif', 'Motifs de sortie')]];
                    }),
                    $this->section('États des lieux', 'Constats établis dans la période, selon leur date d’état des lieux.', [EtatDesLieux::class], function () use ($period, $cite) {
                        $q = $this->scope(EtatDesLieux::query(), $cite, 'id_cite')->whereBetween('date_etat', $period);
                        $metrics = ['Entrées' => (clone $q)->where('type_etat', 'entree')->count(), 'Sorties' => (clone $q)->where('type_etat', 'sortie')->count()];
                        if (Schema::hasTable((new DepartureSettlement)->getTable()) && Schema::hasTable((new DepartureRequest)->getTable())) {
                            $timeline = (clone $q)->where('type_etat', 'sortie')
                                ->join('departure_settlements', 'departure_settlements.etat_des_lieux_id', '=', 'etat_des_lieux.etat_des_lieux_id')
                                ->join('departure_requests', 'departure_requests.id_demande_sortie', '=', 'departure_settlements.demande_sortie_id');
                            $delay = $this->meanDays($timeline->toBase(), 'date_decision', 'date_etat');
                            if ($delay !== null) {
                                $metrics['Délai moyen après approbation (j)'] = $delay;
                            }
                        }

                        return ['metrics' => $metrics, 'tables' => [$this->monthly($q, 'date_etat', 'Constats par mois')]];
                    }),
                    $this->section('Calendrier des sorties', 'Sorties approuvées dont la date prévue est dans la période sélectionnée.', [DepartureRequest::class, Chambre::class, Cite::class], function () use ($period, $cite) {
                        $rows = $this->byRoom(DepartureRequest::query(), $cite)->where('decision', 'approuvee')
                            ->whereNotIn('statut', ['cloturee', 'annulee'])->whereBetween('date_sortie_prevue', $period)
                            ->with('chambre.cite')->orderBy('date_sortie_prevue')->get()->map(fn ($departure) => [
                                $departure->date_sortie_prevue->format('d/m/Y'), $departure->chambre?->cite?->name ?? '—',
                                $departure->chambre?->numero_chambre ?? '—', $departure->sanction_id ? 'Disciplinaire' : 'Volontaire',
                            ])->all();

                        return ['metrics' => ['Sorties prévues' => count($rows)], 'tables' => [
                            $this->table('detail', 'Sorties programmées', ['Date', 'Résidence', 'Chambre', 'Type de sortie'], $rows),
                        ]];
                    }),
                    $this->sectionFor($user, 'hebergement.paiements.view', 'Décomptes de sortie', 'Décomptes créés dans la période ; montants calculés au départ, distincts des encaissements.', [DepartureSettlement::class, Chambre::class], function () use ($period, $cite) {
                        $q = $this->byRoom(DepartureSettlement::query(), $cite)->whereBetween('created_at', $period);
                        $total = (clone $q)->count();
                        $settled = (clone $q)->where('caution_disponible', '>', 0)
                            ->where(fn ($query) => $query->whereNotNull('date_restitution')->orWhere('caution_a_restituer', 0));
                        $fullyRefunded = (clone $settled)->whereColumn('caution_restituee', '>=', 'caution_disponible')->count();

                        return ['metrics' => array_filter([
                            'Décomptes' => $total,
                            'Retenues (F CFA)' => (float) (clone $q)->sum('total_retenues'),
                            'Retenues pour dégradations (F CFA)' => (float) (clone $q)->sum('total_degradations'),
                            'Solde débiteur (F CFA)' => (float) (clone $q)->sum('solde_debiteur'),
                            'Préavis non respectés' => (clone $q)->whereColumn('preavis_effectif_jours', '<', 'preavis_requis_jours')->count(),
                            'Restitution intégrale des cautions soldées (%)' => $this->percent($fullyRefunded, (clone $settled)->count()),
                        ], fn ($value) => $value !== null), 'tables' => [
                            $this->table('distribution', 'Soldes de sortie', ['Solde', 'Décomptes'], [
                                ['Créditeur', (clone $q)->where('caution_a_restituer', '>', 0)->count()],
                                ['Nul', (clone $q)->where('caution_a_restituer', 0)->where('solde_debiteur', 0)->count()],
                                ['Débiteur', (clone $q)->where('solde_debiteur', '>', 0)->count()],
                            ]),
                        ]];
                    }),
                ];
            case 'finances':
                return [
                    $this->section('Loyers et encaissements', 'Loyers non annulés à échéance dans la période ; solde restant actuel. Paiements selon leur date de paiement. Les deux cohortes sont distinctes : aucun taux de recouvrement ne les mélange.', [Loyer::class, Paiement::class], function () use ($period, $cite) {
                        $rents = $this->scope(Loyer::query(), $cite)->where('statut', '!=', 'annule')->whereBetween('date_limit_paiement', $period);
                        $payments = $this->scope(Paiement::query(), $cite)->whereBetween('date_paiement', $period);
                        $valid = (clone $payments)->where('statut_paiement', 'valide');
                        $billed = (float) (clone $rents)->sum('montant_total');
                        $balance = (float) (clone $rents)->where('solde_restant', '>', 0)->sum('solde_restant');
                        return ['metrics' => ['Loyers facturés (F CFA)' => $billed, 'Reste à recouvrer (F CFA)' => $balance, 'Part restant due (%)' => $billed > 0 ? round(100 * $balance / $billed, 1) : 0, 'Encaissements validés (F CFA)' => (float) (clone $valid)->sum('montant'), 'Dont loyers (F CFA)' => (float) (clone $valid)->where('type_paiement', 'loyer')->sum('montant'), 'Paiements remboursés (F CFA)' => (float) (clone $payments)->where('statut_paiement', 'rembourse')->sum('montant')], 'tables' => [$this->distribution($payments, 'statut_paiement', 'Statuts des paiements'), $this->distribution($valid, 'type_paiement', 'Nature des encaissements'), $this->monthly($valid, 'date_paiement', 'Encaissements mensuels', 'montant')]];
                    }),
                    $this->section('Recettes locatives et impayés', 'Recettes locatives validées, par date de paiement. Le taux d’impayés compare le solde échu au total facturé échu, pénalités comprises.', [Loyer::class, Paiement::class, Cite::class], function () use ($period, $start, $end, $cite) {
                        $asOf = $end->min(now());
                        $due = $this->scope(Loyer::query(), $cite)->where('statut', '!=', 'annule')
                            ->whereBetween('date_limit_paiement', [$period[0], $asOf->toDateTimeString()]);
                        $rents = fn () => $this->scope(Paiement::query(), $cite)->where('statut_paiement', 'valide')->where('type_paiement', 'loyer');
                        $collected = $rents()->whereBetween('date_paiement', $period);
                        $byCite = (clone $collected)->selectRaw('cite_id, SUM(montant) as total')->groupBy('cite_id')->toBase()->get();
                        $names = Cite::pluck('name', 'id_cite');
                        $penalties = (float) (clone $due)->sum('total_penalites');
                        $billed = (float) (clone $due)->sum('montant_total') + $penalties;
                        $unpaid = (float) (clone $due)->where('solde_restant', '>', 0)->sum('solde_restant');

                        return ['metrics' => array_filter([
                            'Impayés échus (F CFA)' => $unpaid,
                            'Pénalités sur échéances échues (F CFA)' => $penalties,
                            'Taux d’impayés échus (%)' => $this->percent($unpaid, $billed),
                            'Taux de recouvrement des échéances (%)' => $this->percent(max(0, $billed - $unpaid), $billed),
                            'Recettes locatives (F CFA)' => (float) (clone $collected)->sum('montant'),
                            'Recettes locatives cumulées (F CFA)' => (float) $rents()->whereBetween('date_paiement', [$end->copy()->startOfYear(), $asOf])->sum('montant'),
                        ], fn ($value) => $value !== null), 'tables' => [
                            $this->table('comparison', 'Recettes par résidence', ['Résidence', 'Loyers encaissés (F CFA)'], $byCite
                                ->map(fn ($row) => [$names[$row->cite_id] ?? 'Non renseignée', (float) $row->total])->all()),
                            $this->monthly($collected, 'date_paiement', 'Recettes locatives par mois', 'montant'),
                        ]];
                    }),
                    $this->section('Canaux et mouvements de cautions', 'Paiements validés pendant la période. Les restitutions sont comptées à leur date effective.', [Paiement::class, DepartureSettlement::class, Chambre::class], function () use ($period, $cite) {
                        $payments = $this->scope(Paiement::query(), $cite)->where('statut_paiement', 'valide')->whereBetween('date_paiement', $period);
                        $refunds = $this->byRoom(DepartureSettlement::query(), $cite)->whereBetween('date_restitution', $period);
                        $channels = (clone $payments)->selectRaw('methode_paiement, SUM(montant) as total')->groupBy('methode_paiement')
                            ->toBase()->get()->map(fn ($row) => [$row->methode_paiement ?: 'Non renseigné', (float) $row->total])->all();

                        return ['metrics' => [
                            'Cautions encaissées (F CFA)' => (float) (clone $payments)->where('type_paiement', 'caution')->sum('montant'),
                            'Cautions restituées (F CFA)' => (float) (clone $refunds)->sum('caution_restituee'),
                            'Pénalités encaissées (F CFA)' => (float) (clone $payments)->where('type_paiement', 'penalite')->sum('montant'),
                        ], 'tables' => [
                            $this->table('comparison', 'Montants par canal de paiement', ['Canal', 'Montant (F CFA)'], $channels),
                        ]];
                    }),
                    $this->section('Paiements en ligne', 'Transactions créées dans la période, état actuel. Les réussites sont déjà comptabilisées dans les paiements : ne pas additionner les montants.', [OnlinePayment::class, Loyer::class], function () use ($period, $cite) {
                        $q = OnlinePayment::query()->whereBetween('created_at', $period)->when($cite, fn ($q) => $q->whereIn('loyer_id', $this->scope(Loyer::query(), $cite)->select('id_loyer')));
                        return ['metrics' => ['Transactions' => (clone $q)->count(), 'Transactions réussies' => (clone $q)->where('status', 'succeeded')->count(), 'À vérifier' => (clone $q)->where('status', 'review')->count()], 'tables' => [$this->distribution($q, 'status', 'Statuts en ligne'), $this->distribution($q, 'provider_code', 'Réseaux utilisés')]];
                    }),
                ];
            case 'parametrage-herb':
                return [$this->section('Référentiels de l’hébergement', 'Configuration actuelle globale. Les filtres de période et de cité ne s’appliquent pas aux référentiels.', [TypeChambre::class, TypeCite::class, TypeEquipement::class], fn () => ['metrics' => ['Types de chambre' => TypeChambre::query()->count(), 'Types de cité' => TypeCite::query()->count(), 'Types d’équipement' => TypeEquipement::query()->count()], 'tables' => []])];
        }
        return [];
    }
}
