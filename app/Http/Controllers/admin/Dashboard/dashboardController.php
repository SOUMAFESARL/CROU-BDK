<?php

namespace App\Http\Controllers\admin\Dashboard;

use App\Http\Controllers\Controller;
use App\Models\AssignationChambre;
use App\Models\Chambre;
use App\Models\Cite;
use App\Models\DemandeEtudiant;
use App\Models\Etudiant;
use App\Models\OrdreTravail;
use App\Models\Paiement;
use App\Services\AdminAccess;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Inertia\Inertia;

class dashboardController extends Controller
{
    public function index(Request $request, \App\Services\DashboardAccess $access, AdminAccess $adminAccess, \App\Services\HousingDashboardRecap $recap)
    {
        $user = \Illuminate\Support\Facades\Auth::guard('admin')->user();
        abort_unless($user, 401);
        $dashboardAccess = $access->forUser($user);
        $period = $request->string('periode')->toString();
        $period = array_key_exists($period, self::PERIODS) ? $period : self::DEFAULT_PERIOD;
        // Années de campagne proposées : lues seulement pour ce type de période et si un indicateur est visible.
        $campaignYears = $period === 'campaign' && collect($dashboardAccess)->contains(true)
            ? $this->safeQuery(fn () => $this->campaignYears(), [])
            : [];
        [$period, $start, $end, $reference] = $this->resolvePeriod($period, $request->string('repere')->toString());
        $safe = fn (callable $query, mixed $fallback = 0) => $this->safeQuery($query, $fallback);

        $students = $dashboardAccess['students'] ? $safe(fn () => Etudiant::count()) : 0;
        $rooms = $dashboardAccess['housing'] ? $safe(fn () => Chambre::query()->whereNotNull('numero_chambre')->get(['id_chambre', 'cite_id', 'capacite_max', 'etat']), collect()) : collect();
        $activeAssignments = $dashboardAccess['housing'] ? $safe(fn () => AssignationChambre::actives()->get(['id_assignation', 'chambre_id', 'date_assignation']), collect()) : collect();
        $occupiedBeds = $activeAssignments->count();
        $capacity = (int) $rooms->sum(fn ($room) => max(0, (int) $room->capacite_max));
        $availableBeds = max(0, $capacity - $occupiedBeds);
        $occupancyRate = $capacity > 0 ? round(min(100, ($occupiedBeds / $capacity) * 100), 1) : 0;

        $periodPayments = $dashboardAccess['finance'] ? $safe(fn () => Paiement::query()
            ->where('statut_paiement', 'valide')
            ->whereBetween('date_paiement', [$start, $end])
            ->get(['montant', 'date_paiement']), collect()) : collect();
        $revenue = (float) $periodPayments->sum('montant');

        // Nouvelles demandes déposées par les étudiants eux-mêmes (created_by vide) : hors brouillons et dossiers saisis par l'administration.
        $periodRequests = $dashboardAccess['admissions'] ? $safe(fn () => DemandeEtudiant::query()
            ->whereNull('created_by')
            ->where(fn ($query) => $query->whereNull('etat_dossier')->orWhere('etat_dossier', '!=', 'brouillon'))
            ->where(fn ($query) => $query->whereBetween('date_demande', [$start, $end])
                ->orWhere(fn ($q) => $q->whereNull('date_demande')->whereBetween('created_at', [$start, $end])))
            ->get(['created_at', 'date_demande']), collect()) : collect();

        // Mêmes compteurs que la page Admissions (statut_inscription synchronisé par DossierWorkflow).
        $admissionStats = $dashboardAccess['admissions']
            ? $safe(fn () => app(\App\Repositories\EtudiantRepository::class)->getStats(), [])
            : [];
        $admissionCount = fn (string $key) => (int) ($admissionStats[$key] ?? 0);
        // Dossiers attendant une décision de l'administration : onglet « Nouvelles demandes ».
        $pendingRequests = $admissionCount('nouvelles_demandes');

        $workOrders = $dashboardAccess['maintenance'] ? $safe(fn () => OrdreTravail::query()->get(['statut', 'priorite', 'titre', 'created_at', 'date_echeance']), collect()) : collect();
        $openWorkOrders = $workOrders->whereIn('statut', ['en_attente', 'en_cours', 'en_attente_pieces'])->count();
        $urgentWorkOrders = $workOrders->whereIn('statut', ['en_attente', 'en_cours', 'en_attente_pieces'])
            ->whereIn('priorite', ['urgente', 'urgent', 'critique'])->count();

        $trend = $this->buildTrend($periodRequests, $periodPayments, $start, $end, $period);
        $residences = $dashboardAccess['housing'] ? $this->buildResidences($safe(fn () => Cite::query()->get(['id_cite', 'name']), collect()), $rooms, $activeAssignments) : [];

        // Liens des raccourcis : uniquement ceux que l'utilisateur peut ouvrir.
        $link = fn (bool $visible, string $route) => $visible && $adminAccess->allows($user, $route) ? route($route) : null;

        return Inertia::render('Admin/Dashboard/Index', [
            'access' => $dashboardAccess,
            'period' => $period,
            // Canevas choisi dans le type de période (semaine du…, mois, trimestre, année) et liste des canevas proposés.
            'reference' => $reference,
            'references' => $this->periodReferences($period, $campaignYears),
            'periodLabel' => $period === 'today'
                ? $start->copy()->locale('fr')->translatedFormat('l d F Y')
                : $start->copy()->locale('fr')->translatedFormat('d M Y').' — '.$end->copy()->locale('fr')->translatedFormat('d M Y'),
            'stats' => [
                'students' => $students,
                'occupiedBeds' => $occupiedBeds,
                'capacity' => $capacity,
                'availableBeds' => $availableBeds,
                'occupancyRate' => $occupancyRate,
                'revenue' => $revenue,
                'revenueLabel' => $dashboardAccess['finance'] ? formatSystemAmount($revenue) : null,
                'pendingRequests' => $pendingRequests,
                'openWorkOrders' => $openWorkOrders,
                'urgentWorkOrders' => $urgentWorkOrders,
            ],
            'trend' => $trend,
            'residences' => $residences,
            // Récapitulatif de la gestion hébergement : uniquement les modules ouverts au rôle (permission + module actif).
            'modules' => $recap->forUser($user),
            'links' => [
                'parc' => $link($dashboardAccess['parc'], 'admin.hebergement.parc-immobilier.index'),
                'admissions' => $link($dashboardAccess['admissions'], 'admin.hebergement.campagnes_admission.admission'),
                'paiements' => $link($dashboardAccess['finance'], 'admin.hebergement.paiements.index'),
                'maintenance' => $link($dashboardAccess['maintenance'], 'admin.hebergement.maintenance.index'),
            ],
        ]);
    }

    /**
     * Types de période proposés et nombre de canevas listés pour chacun (du plus récent au plus ancien).
     * `campaign` : année de campagne (année universitaire, 1er septembre – 31 août) ; ses canevas sont les années des
     * campagnes enregistrées, plus l'année en cours.
     */
    private const PERIODS = ['campaign' => 1, 'today' => 1, 'week' => 26, 'month' => 24, 'quarter' => 8, 'year' => 5];

    /** Type de période affiché sans choix : l'année de campagne en cours. */
    private const DEFAULT_PERIOD = 'campaign';

    /**
     * Années des campagnes enregistrées (`2026-2027`), déjà commencées, de la plus récente à la plus ancienne.
     *
     * @return list<string>
     */
    private function campaignYears(): array
    {
        $current = $this->periodStart('campaign', now());

        return \App\Models\Campagne::query()->whereNotNull('annee_campagne')->distinct()->pluck('annee_campagne')
            ->map(fn ($year) => trim((string) $year))
            ->filter(fn (string $year) => ($start = $this->parseReference('campaign', $year)) !== null && $start->lte($current))
            ->values()->all();
    }

    /**
     * Période affichée : type (aujourd'hui, semaine, mois, trimestre, année) et canevas précis (`repere`).
     * Sans repère, ou avec un repère invalide ou futur, le canevas en cours est retenu.
     * La fin est bornée à la fin de la journée en cours.
     *
     * @return array{0: string, 1: Carbon, 2: Carbon, 3: string}
     */
    private function resolvePeriod(string $period, string $reference): array
    {
        $period = array_key_exists($period, self::PERIODS) ? $period : self::DEFAULT_PERIOD;
        $now = now();
        $current = $this->periodStart($period, $now);
        $start = $period === 'today' ? null : $this->parseReference($period, $reference);
        if ($start === null || $start->gt($current)) {
            $start = $current;
        }
        $end = $this->periodEnd($period, $start);
        if ($end->gt($now)) {
            $end = $now->copy()->endOfDay();
        }

        return [$period, $start, $end, $this->referenceKey($period, $start)];
    }

    private function periodStart(string $period, Carbon $date): Carbon
    {
        return match ($period) {
            'today' => $date->copy()->startOfDay(),
            // L'année universitaire commence en septembre (comme getAnneeUniversitaire()).
            'campaign' => Carbon::create($date->month >= 9 ? $date->year : $date->year - 1, 9, 1)->startOfDay(),
            'week' => $date->copy()->startOfWeek(Carbon::MONDAY),
            'quarter' => $date->copy()->startOfQuarter(),
            'year' => $date->copy()->startOfYear(),
            default => $date->copy()->startOfMonth(),
        };
    }

    private function periodEnd(string $period, Carbon $start): Carbon
    {
        return match ($period) {
            'today' => $start->copy()->endOfDay(),
            'campaign' => $start->copy()->addYear()->subDay()->endOfDay(),
            'week' => $start->copy()->endOfWeek(Carbon::SUNDAY),
            'quarter' => $start->copy()->endOfQuarter(),
            'year' => $start->copy()->endOfYear(),
            default => $start->copy()->endOfMonth(),
        };
    }

    /**
     * Clé d'un canevas : lundi de la semaine (`2026-12-14`), mois (`2026-12`), trimestre (`2026-T4`), année (`2026`),
     * année de campagne (`2026-2027`).
     */
    private function referenceKey(string $period, Carbon $start): string
    {
        return match ($period) {
            'today', 'week' => $start->format('Y-m-d'),
            'campaign' => $start->year.'-'.($start->year + 1),
            'quarter' => $start->format('Y').'-T'.$start->quarter,
            'year' => $start->format('Y'),
            default => $start->format('Y-m'),
        };
    }

    private function parseReference(string $period, string $reference): ?Carbon
    {
        $pattern = match ($period) {
            'week' => '/^(\d{4})-(\d{2})-(\d{2})$/',
            'campaign' => '/^(\d{4})-(\d{4})$/',
            'month' => '/^(\d{4})-(\d{2})$/',
            'quarter' => '/^(\d{4})-T([1-4])$/',
            'year' => '/^(\d{4})$/',
            default => null,
        };
        if ($pattern === null || ! preg_match($pattern, $reference, $m)) {
            return null;
        }
        $year = (int) $m[1];
        if ($year < 2000) {
            return null;
        }

        return match ($period) {
            'campaign' => (int) $m[2] === $year + 1 ? Carbon::create($year, 9, 1)->startOfDay() : null,
            'week' => checkdate((int) $m[2], (int) $m[3], $year)
                ? Carbon::create($year, (int) $m[2], (int) $m[3])->startOfWeek(Carbon::MONDAY)
                : null,
            'month' => (int) $m[2] >= 1 && (int) $m[2] <= 12 ? Carbon::create($year, (int) $m[2], 1)->startOfDay() : null,
            'quarter' => Carbon::create($year, ((int) $m[2] - 1) * 3 + 1, 1)->startOfDay(),
            default => Carbon::create($year, 1, 1)->startOfDay(),
        };
    }

    /**
     * Canevas proposés pour un type de période, du plus récent (en cours) au plus ancien.
     * Année de campagne : l'année en cours et celles des campagnes enregistrées (`$campaignYears`).
     *
     * @param  list<string>  $campaignYears
     * @return list<array{value: string, label: string}>
     */
    private function periodReferences(string $period, array $campaignYears = []): array
    {
        if ($period === 'today') {
            return [];
        }
        if ($period === 'campaign') {
            $current = $this->referenceKey('campaign', $this->periodStart('campaign', now()));

            return collect([$current, ...$campaignYears])->unique()->sortDesc()->values()
                ->map(fn (string $year) => ['value' => $year, 'label' => $year === $current ? 'Année en cours · '.$year : $year])
                ->all();
        }
        $cursor = $this->periodStart($period, now());
        $references = [];
        for ($index = 0; $index < self::PERIODS[$period]; $index++) {
            $references[] = [
                'value' => $this->referenceKey($period, $cursor),
                'label' => $this->referenceLabel($period, $cursor, $index === 0),
            ];
            $cursor = match ($period) {
                'week' => $cursor->copy()->subWeek(),
                'quarter' => $cursor->copy()->subQuarter(),
                'year' => $cursor->copy()->subYear(),
                default => $cursor->copy()->subMonthNoOverflow(),
            };
        }

        return $references;
    }

    private function referenceLabel(string $period, Carbon $start, bool $current): string
    {
        $start = $start->copy()->locale('fr');
        $end = $this->periodEnd($period, $start)->locale('fr');
        $label = match ($period) {
            'week' => 'Semaine du '.($start->month === $end->month
                ? $start->format('j').' au '.$end->translatedFormat('j M Y')
                : ($start->year === $end->year
                    ? $start->translatedFormat('j M').' au '.$end->translatedFormat('j M Y')
                    : $start->translatedFormat('j M Y').' au '.$end->translatedFormat('j M Y'))),
            'quarter' => 'T'.$start->quarter.' '.$start->year.' ('.$start->translatedFormat('M').' – '.$end->translatedFormat('M').')',
            'year' => (string) $start->year,
            default => ucfirst($start->translatedFormat('F Y')),
        };
        if (! $current) {
            return $label;
        }

        return match ($period) {
            'week' => 'Cette semaine · '.mb_substr($label, 11),
            'quarter' => 'Ce trimestre · '.$label,
            'year' => 'Cette année · '.$label,
            default => 'Ce mois · '.$label,
        };
    }

    private function buildTrend(Collection $requests, Collection $payments, Carbon $start, Carbon $end, string $period): array
    {
        // Aujourd'hui : par heure ; semaine et mois : par jour ; trimestre et année : par mois.
        [$format, $label, $step] = match ($period) {
            'today' => ['Y-m-d H', 'H\h', 'addHour'],
            'week', 'month' => ['Y-m-d', 'd M', 'addDay'],
            default => ['Y-m', 'M Y', 'addMonth'],
        };
        $cursor = $start->copy()->locale('fr');
        $labels = $requestValues = $paymentValues = [];

        while ($cursor->lte($end)) {
            $key = $cursor->format($format);
            $labels[] = $cursor->translatedFormat($label);
            $requestValues[] = $requests->filter(fn ($item) => optional($item->date_demande ?? $item->created_at)->format($format) === $key)->count();
            $paymentValues[] = round((float) $payments->filter(fn ($item) => optional($item->date_paiement)->format($format) === $key)->sum('montant'));
            $cursor = $cursor->{$step}();
        }

        return ['labels' => $labels, 'requests' => $requestValues, 'payments' => $paymentValues];
    }

    private function buildResidences(Collection $cites, Collection $rooms, Collection $assignments): array
    {
        $occupiedByRoom = $assignments->countBy('chambre_id');

        return $cites->map(function ($cite) use ($rooms, $occupiedByRoom) {
            $citeRooms = $rooms->where('cite_id', $cite->id_cite);
            $capacity = (int) $citeRooms->sum('capacite_max');
            $occupied = (int) $citeRooms->sum(fn ($room) => $occupiedByRoom->get($room->id_chambre, 0));

            return [
                'name' => $cite->name ?: 'Cité sans nom',
                'capacity' => $capacity,
                'occupied' => $occupied,
                'rate' => $capacity ? min(100, round(($occupied / $capacity) * 100)) : 0,
            ];
        })->sortByDesc('rate')->take(6)->values()->all();
    }

    private function safeQuery(callable $query, mixed $fallback): mixed
    {
        try {
            return $query();
        } catch (\Throwable $exception) {
            Log::warning('Donnée indisponible sur le tableau de bord', ['message' => $exception->getMessage()]);

            return $fallback;
        }
    }

    public function restauration()
    {
        return view('admin.dashboard.restauration', ['moduleActif' => 'restauration']);
    }
}
