<?php

namespace App\Http\Controllers\admin\Dashboard;

use App\Http\Controllers\Controller;
use App\Models\AssignationChambre;
use App\Models\Chambre;
use App\Models\Cite;
use App\Models\DemandeEtudiant;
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

        // Toutes les cartes suivent la période : ce qui a été enregistré pendant, ou la situation à sa fin (résidents, occupation).
        // Carte « Demandes enregistrées » : demandes d'hébergement déposées pendant la période, hors brouillons.
        $students = $dashboardAccess['students'] ? $safe(fn () => DemandeEtudiant::query()
            ->where(fn ($query) => $query->whereNull('etat_dossier')->orWhere('etat_dossier', '!=', 'brouillon'))
            ->deposeesEntre($start, $end)
            ->count()) : 0;
        $rooms = $dashboardAccess['housing'] ? $safe(fn () => Chambre::query()->whereNotNull('numero_chambre')->get(['id_chambre', 'cite_id', 'capacite_max', 'etat']), collect()) : collect();
        $activeAssignments = $dashboardAccess['housing'] ? $safe(fn () => AssignationChambre::query()->activesAu($end)->get(['id_assignation', 'chambre_id', 'date_assignation']), collect()) : collect();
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
            ->deposeesEntre($start, $end)
            ->get(['created_at', 'date_demande']), collect()) : collect();

        // Mêmes compteurs que la page Admissions (statut_inscription synchronisé par DossierWorkflow).
        $admissionStats = $dashboardAccess['admissions']
            ? $safe(fn () => app(\App\Repositories\EtudiantRepository::class)->getStats(), [])
            : [];
        $admissionCount = fn (string $key) => (int) ($admissionStats[$key] ?? 0);
        // Dossiers attendant une décision de l'administration : onglet « Nouvelles demandes ».
        $pendingRequests = $admissionCount('nouvelles_demandes');

        $workOrders = $dashboardAccess['maintenance'] ? $safe(fn () => OrdreTravail::query()->whereBetween('created_at', [$start, $end])->get(['statut', 'priorite', 'titre', 'created_at', 'date_echeance']), collect()) : collect();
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
            // Calculés sur la période choisie.
            'modules' => $recap->forUser($user, \Illuminate\Support\Carbon::instance($start), \Illuminate\Support\Carbon::instance($end)),
            'links' => [
                'parc' => $link($dashboardAccess['parc'], 'admin.hebergement.parc-immobilier.index'),
                'admissions' => $link($dashboardAccess['admissions'], 'admin.hebergement.campagnes_admission.admission'),
                'paiements' => $link($dashboardAccess['finance'], 'admin.hebergement.paiements.index'),
                'maintenance' => $link($dashboardAccess['maintenance'], 'admin.hebergement.maintenance.index'),
            ],
        ]);
    }

    /** Périodes du tableau de bord : voir App\Support\PeriodeAffichee (logique partagée avec le reporting). */
    private const PERIODS = \App\Support\PeriodeAffichee::PERIODS;

    private const DEFAULT_PERIOD = \App\Support\PeriodeAffichee::DEFAULT_PERIOD;

    private function periodes(): \App\Support\PeriodeAffichee
    {
        return app(\App\Support\PeriodeAffichee::class);
    }

    private function campaignYears(): array
    {
        return $this->periodes()->campaignYears();
    }

    private function resolvePeriod(string $period, string $reference): array
    {
        return $this->periodes()->resolvePeriod($period, $reference);
    }

    private function periodReferences(string $period, array $campaignYears = []): array
    {
        return $this->periodes()->periodReferences($period, $campaignYears);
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
