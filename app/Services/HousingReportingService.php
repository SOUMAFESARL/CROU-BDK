<?php

namespace App\Services;

use App\Http\Services\DossierWorkflow;
use App\Models\{ActivityLog, Campagne, Cite, DossierTransition, Reclamation, AssignationChambre, Chambre, DemandeEtudiant, DepartureRequest, DepartureSettlement, DisciplinaryReport, Equipement, EquipementMouvement, EtatDesLieux, HousingEntryAppointment, HousingEntryMessage, Loyer, OnlinePayment, OrdreTravail, Paiement, Sanction, StudentContractApproval, TypeChambre, TypeCite, TypeEquipement, Annonce};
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

    public function reports(string $module, Carbon $start, Carbon $end, ?string $cite, ?User $user = null): array
    {
        $user ??= auth('admin')->user();
        $reports = [];
        foreach ($this->visibleModules($user) as $key => $title) {
            if ($module !== 'synthese' && $module !== $key) continue;
            $reports[$key] = ['title' => $title, 'sections' => array_values(array_filter($this->sections($key, $start, $end, $cite, $user)))];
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

    private function admissions(array $period, ?string $cite, User $user): array
    {
        $deposits = fn () => DemandeEtudiant::query()->where('etat_dossier', '!=', 'brouillon')
            ->whereRaw('COALESCE(date_demande, created_at) BETWEEN ? AND ?', $period)
            ->when($cite, fn ($q) => $q->whereIn('assignation_id', $this->assignments($cite)->select('id_assignation')));
        $eligibleStates = ['eligible', 'confirme', 'pre_attribue', 'accepte', 'attribue_definitif', 'cloture'];

        return [
            $this->section('Dépôts et éligibilité', 'Dossiers déposés pendant la période et état actuel. Le filtre cité retient les dossiers rattachés à une affectation. Le taux d’éligibilité porte sur les dossiers recevables ou refusés.', [DemandeEtudiant::class, Campagne::class, AssignationChambre::class, Chambre::class], function () use ($deposits, $eligibleStates) {
                $query = $deposits();
                $total = (clone $query)->count();
                $eligible = (clone $query)->whereIn('etat_dossier', $eligibleStates)->count();
                $rejected = (clone $query)->where('etat_dossier', 'refuse')->count();
                $incomplete = (clone $query)->where('etat_dossier', 'incomplet')->count();
                $metrics = ['Dossiers déposés' => $total, 'Dossiers recevables ou admis' => $eligible,
                    'Dossiers refusés' => $rejected, 'Dossiers incomplets' => $incomplete,
                    'Dossiers incomplets (%)' => $this->percent($incomplete, $total),
                    'Éligibilité parmi les dossiers statués (%)' => $this->percent($eligible, $eligible + $rejected)];
                if (Schema::hasTable((new DossierTransition)->getTable())) {
                    $firstDecisions = DossierTransition::query()->whereIn('nouvel_etat', ['eligible', 'refuse'])
                        ->selectRaw('demande_id, MIN(created_at) as decision_at')->groupBy('demande_id');
                    $timeline = (clone $query)->joinSub($firstDecisions, 'decision', 'decision.demande_id', '=', 'demande.id_demande')
                        ->selectRaw('COALESCE(demande.date_demande, demande.created_at) as submitted_at, decision.decision_at');
                    $metrics['Délai moyen jusqu’à la première décision (j)'] = $this->meanDays(
                        \Illuminate\Support\Facades\DB::query()->fromSub($timeline->toBase(), 'timeline'), 'submitted_at', 'decision_at'
                    );
                }

                return ['metrics' => array_filter($metrics, fn ($value) => $value !== null), 'tables' => [
                    $this->distribution($query, 'etat_dossier', 'États du dossier', DossierWorkflow::LABELS),
                    $this->distribution($query, 'campagne_id', 'Dossiers par campagne', Campagne::pluck('libelle', 'id_campagne')->all()),
                ]];
            }),
            $this->section('Attributions', 'Attributions définitives liées aux dossiers de la période. Le délai va du dépôt à la date d’affectation.', [DemandeEtudiant::class, AssignationChambre::class, Chambre::class], function () use ($deposits, $eligibleStates, $cite) {
                $query = $deposits();
                $assignments = $this->assignments($cite)->confirmees();
                $attributed = (clone $query)->whereIn('assignation_id', (clone $assignments)->select('id_assignation'));
                $eligible = (clone $query)->whereIn('etat_dossier', $eligibleStates)->count();
                $total = (clone $attributed)->count();
                $timeline = (clone $attributed)->joinSub($assignments->select('id_assignation', 'date_assignation'), 'assignment', 'assignment.id_assignation', '=', 'demande.assignation_id')
                    ->selectRaw('COALESCE(demande.date_demande, demande.created_at) as submitted_at, assignment.date_assignation');

                return ['metrics' => array_filter([
                    'Dossiers avec attribution confirmée' => $total,
                    'Taux d’attribution (%)' => $this->percent($total, $eligible),
                    'Délai moyen d’attribution (j)' => $this->meanDays(
                        \Illuminate\Support\Facades\DB::query()->fromSub($timeline->toBase(), 'timeline'), 'submitted_at', 'date_assignation'
                    ),
                ], fn ($value) => $value !== null), 'tables' => [
                    $this->distribution($attributed, 'type_hebergement_souhaite', 'Attributions par type demandé'),
                ]];
            }),
            $this->section('Profils des demandeurs', 'Répartitions agrégées des dossiers déposés dans la période.', [DemandeEtudiant::class, AssignationChambre::class, Chambre::class], function () use ($deposits) {
                $query = $deposits();

                return ['metrics' => ['Dossiers boursiers' => (clone $query)->where('boursier', 1)->count()], 'tables' => [
                    $this->distribution($query, 'niveau_etude_actuel_code', 'Niveaux d’étude'),
                    $this->distribution($query, 'filiere_code', 'Filières'),
                ]];
            }),
            $this->section('Réadmissions', 'Campagnes ouvertes exclusivement à la réadmission. Les campagnes mixtes ne sont pas classées ici car le dossier ne conserve pas son canal de dépôt.', [DemandeEtudiant::class, Campagne::class], function () use ($deposits, $eligibleStates) {
                $query = $deposits()->whereIn('campagne_id', Campagne::where('readmission', true)->where('admission', false)->select('id_campagne'));
                $total = (clone $query)->count();
                $approved = (clone $query)->whereIn('etat_dossier', array_slice($eligibleStates, 1))->count();

                return ['metrics' => array_filter([
                    'Demandes de réadmission' => $total, 'Réadmissions validées' => $approved,
                    'Taux de réadmission (%)' => $this->percent($approved, $total),
                ], fn ($value) => $value !== null), 'tables' => [
                    $this->distribution($query, 'etat_dossier', 'État des demandes de réadmission', DossierWorkflow::LABELS),
                ]];
            }),
            $cite === null ? $this->sectionFor($user, 'hebergement.reclamations.view', 'Réclamations', 'Réclamations déposées dans la période. Une réclamation est traitée lorsque sa date de traitement est renseignée.', [Reclamation::class], function () use ($period) {
                $query = Reclamation::whereBetween('created_at', $period);
                $treated = (clone $query)->whereNotNull('traite_at')->count();

                return ['metrics' => array_filter([
                    'Réclamations déposées' => (clone $query)->count(), 'Réclamations traitées' => $treated,
                    'Délai moyen de réponse (j)' => $this->meanDays(clone $query, 'created_at', 'traite_at'),
                ], fn ($value) => $value !== null), 'tables' => [$this->distribution($query, 'statut', 'Suivi des réclamations')]];
            }) : null,
        ];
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

    private function sections(string $module, Carbon $start, Carbon $end, ?string $cite, User $user): array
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
                return [$this->section('Stock et mouvements', 'Stock central global, sans rattachement à une cité. Stock actuel ; mouvements enregistrés dans la période.', [Equipement::class, EquipementMouvement::class], function () use ($period) {
                    $movements = EquipementMouvement::query();
                    $balances = (clone $movements)->select('equipement_id')->selectRaw("SUM(CASE WHEN type = 'entry' THEN quantity WHEN type = 'exit' THEN -quantity ELSE 0 END) as balance")->groupBy('equipement_id')->pluck('balance', 'equipement_id');
                    // Query builder deliberately avoids the stock accessor which writes to the DB.
                    $stock = Equipement::query()->whereNull('deleted_at')->toBase()->get(['equipement_id', 'stock_initial', 'stock_actuel', 'threshold']);
                    $quantity = fn ($row) => $row->stock_actuel ?? ($balances[$row->equipement_id] ?? $row->stock_initial ?? 0);
                    $movements->whereBetween('created_at', $period);
                    return ['metrics' => ['Références' => $stock->count(), 'Unités en stock' => $stock->sum($quantity), 'Références au seuil d’alerte' => $stock->filter(fn ($row) => $quantity($row) <= $row->threshold)->count(), 'Unités entrées' => (float) (clone $movements)->where('type', 'entry')->sum('quantity'), 'Unités sorties' => (float) (clone $movements)->where('type', 'exit')->sum('quantity')], 'tables' => [$this->distribution($movements, 'type', 'Mouvements de la période', ['entry' => 'Entrée', 'exit' => 'Sortie'])]];
                })];
            case 'campagnes':
                return $this->admissions($period, $cite, $user);
            case 'residents':
                return [
                    $this->section('Résidents et affectations', 'Résidents actuellement logés ; nouvelles affectations confirmées dont la date de début est dans la période.', [AssignationChambre::class, Chambre::class], function () use ($period, $cite) {
                        $q = $this->assignments($cite);
                        $entries = (clone $q)->where('statut', 'confirmee')->whereBetween('date_assignation', $period);
                        return ['metrics' => ['Résidents actifs distincts' => (clone $q)->actives()->distinct()->count('etudiant_id'), 'Affectations actives' => (clone $q)->actives()->count(), 'Nouvelles affectations confirmées' => (clone $entries)->count()], 'tables' => [$this->monthly($entries, 'date_assignation', 'Entrées par mois')]];
                    }),
                    $this->section('Approbations des contrats', 'Approbations enregistrées dans la période. La cité est celle de l’affectation liée au contrat.', [StudentContractApproval::class, AssignationChambre::class, Chambre::class], function () use ($period, $cite) {
                        $q = StudentContractApproval::query()->whereBetween('approved_at', $period)->when($cite, fn ($q) => $q->whereIn('assignment_id', $this->assignments($cite)->select('id_assignation')));
                        return ['metrics' => ['Contrats approuvés' => $q->count()], 'tables' => [$this->monthly($q, 'approved_at', 'Approbations par mois')]];
                    }),
                ];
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
