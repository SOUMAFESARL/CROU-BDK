<?php

namespace App\Http\Controllers\admin;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Support\SimpleXlsx;
use Carbon\Carbon;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class ActivityLogController extends Controller
{
    private const ACTIONS = [
        'login' => 'Connexion',
        'logout' => 'Déconnexion',
        'create' => 'Création',
        'update' => 'Modification',
        'delete' => 'Suppression',
        'import' => 'Import',
        'export' => 'Export',
        'print' => 'Impression',
        'action' => 'Action',
    ];

    /** Filtre « utilisateur » : clé de l'adresse => [valeur de `actor_type`, libellé]. */
    private const PROFILS = [
        'administration' => ['admin', 'Administration'],
        'etudiants' => ['student', 'Étudiants'],
    ];

    /** Nombre maximal de lignes exportées (Excel) ou imprimées, pour protéger le serveur. */
    private const EXPORT_LIMIT = 10000;

    private const PRINT_LIMIT = 2000;

    public function index(Request $request): Response
    {
        [$query, $filters, $canViewAll] = $this->filteredQuery($request);

        $dateFormat = $this->dateFormat();

        $logs = $query->paginate(10)->withQueryString()->through(fn (ActivityLog $log) => [
            'id' => $log->id,
            'date' => $log->created_at?->format($dateFormat),
            'actor' => $log->actor_name ?: 'Anonyme',
            'actor_type' => $this->profil($log->actor_type),
            'action' => $log->action,
            'action_label' => $this->actionLabel($log->action),
            'description' => $log->description,
            'fields' => $log->context['champs'] ?? [],
            'ip' => $log->ip_address,
            'success' => $log->estReussie(),
            'error' => $log->context['erreur'] ?? null,
        ]);

        return Inertia::render('Admin/ActivityLogs/Index', [
            'logs' => $logs,
            'filters' => [
                'q' => $filters['q'] ?? '',
                'profil' => $canViewAll ? ($filters['profil'] ?? '') : '',
                'action' => $filters['action'] ?? '',
                'date_from' => $filters['date_from'] ?? '',
                'date_to' => $filters['date_to'] ?? '',
            ],
            'profils' => array_map(fn (array $profil) => $profil[1], self::PROFILS),
            'actions' => self::ACTIONS,
            'canViewAll' => $canViewAll,
        ]);
    }

    /** Export Excel (.xlsx) des activités correspondant aux filtres en cours. */
    public function export(Request $request): BinaryFileResponse
    {
        [$query, , $canViewAll] = $this->filteredQuery($request);
        $this->ensureExportable($query, self::EXPORT_LIMIT);

        $headers = array_merge(
            ['Date et heure'],
            $canViewAll ? ['Utilisateur', 'Type'] : [],
            ['Action', 'Détail', 'Champs modifiés', 'Méthode', 'URL', 'Adresse IP', 'Résultat', 'Motif de l’échec'],
        );
        $dateFormat = $this->dateFormat();

        $rows = (function () use ($query, $canViewAll, $dateFormat) {
            foreach ($query->cursor() as $log) {
                yield array_merge(
                    [$log->created_at?->format($dateFormat) ?? ''],
                    $canViewAll ? [$log->actor_name ?: 'Anonyme', $this->profil($log->actor_type)] : [],
                    [
                        $this->actionLabel($log->action),
                        (string) $log->description,
                        implode(', ', $log->context['champs'] ?? []),
                        (string) $log->method,
                        (string) $log->url,
                        (string) $log->ip_address,
                        $this->resultatLabel($log),
                        (string) ($log->context['erreur'] ?? ''),
                    ],
                );
            }
        })();

        return SimpleXlsx::download(
            'journal-activite-'.now()->format('Y-m-d-His').'.xlsx',
            "Journal d'activité",
            $headers,
            $rows,
        );
    }

    /** Version imprimable des activités filtrées (ouverte dans un nouvel onglet, impression automatique). */
    public function print(Request $request): View
    {
        [$query, $filters, $canViewAll] = $this->filteredQuery($request);
        $this->ensureExportable($query, self::PRINT_LIMIT);

        $dateFormat = $this->dateFormat();
        $dayFormat = systemConfig('date_format', 'd/m/Y');

        $logs = $query->get()->map(fn (ActivityLog $log) => [
            'date' => $log->created_at?->format($dateFormat),
            'actor' => $log->actor_name ?: 'Anonyme',
            'actor_type' => $this->profil($log->actor_type),
            'action' => $this->actionLabel($log->action),
            'description' => $log->description,
            'fields' => implode(', ', $log->context['champs'] ?? []),
            'ip' => $log->ip_address,
            'result' => $this->resultatLabel($log),
        ]);

        $criteria = array_filter([
            'Recherche' => $filters['q'] ?? null,
            'Utilisateurs' => $canViewAll && !empty($filters['profil']) ? self::PROFILS[$filters['profil']][1] : null,
            'Action' => !empty($filters['action']) ? self::ACTIONS[$filters['action']] : null,
            'Du' => !empty($filters['date_from']) ? Carbon::parse($filters['date_from'])->format($dayFormat) : null,
            'Au' => !empty($filters['date_to']) ? Carbon::parse($filters['date_to'])->format($dayFormat) : null,
        ]);

        return view('admin.activity-logs.print', [
            'logs' => $logs,
            'criteria' => $criteria,
            'canViewAll' => $canViewAll,
            'title' => $canViewAll ? 'Activités de tous les utilisateurs' : 'Mes activités',
            'printedAt' => now()->format($dateFormat),
        ]);
    }

    /**
     * Requête filtrée commune à la liste, à l'export et à l'impression.
     * Sans droit de consultation globale, seules les activités de l'utilisateur connecté sont visibles.
     *
     * @return array{0: Builder, 1: array<string, mixed>, 2: bool}
     */
    private function filteredQuery(Request $request): array
    {
        $user = Auth::guard('admin')->user();
        abort_unless($user, 401);

        $roleName = mb_strtolower((string) $user->role?->name);
        $canViewAll = !$user->accesCitesConfigure() && ((int) $user->role_id === 1
            || in_array($roleName, ['super administrateur', 'super admin', 'administrateur'], true)
            || str_contains($roleName, 'chef')
            || $user->hasPermission('activity.view'));

        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:150'],
            'profil' => ['nullable', 'in:'.implode(',', array_keys(self::PROFILS))],
            'action' => ['nullable', 'in:'.implode(',', array_keys(self::ACTIONS))],
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date', 'after_or_equal:date_from'],
        ]);

        $query = ActivityLog::query()->latest();

        if (!$canViewAll) {
            $query->where('actor_type', 'admin')->where('actor_id', (string) $user->getAuthIdentifier());
        } elseif (!empty($filters['profil'])) {
            $query->where('actor_type', self::PROFILS[$filters['profil']][0]);
        }

        // Chaque mot doit se trouver dans le nom, le détail de l'opération ou l'adresse IP.
        foreach (preg_split('/\s+/u', trim($filters['q'] ?? ''), -1, PREG_SPLIT_NO_EMPTY) as $mot) {
            $motif = '%'.addcslashes($mot, '%_\\').'%';
            $query->where(fn ($q) => $q->where('actor_name', 'like', $motif)
                ->orWhere('description', 'like', $motif)
                ->orWhere('ip_address', 'like', $motif));
        }

        $query
            ->when($filters['action'] ?? null, fn ($q, $action) => $q->where('action', $action))
            ->when($filters['date_from'] ?? null, fn ($q, $date) => $q->whereDate('created_at', '>=', $date))
            ->when($filters['date_to'] ?? null, fn ($q, $date) => $q->whereDate('created_at', '<=', $date));

        return [$query, $filters, $canViewAll];
    }

    private function ensureExportable(Builder $query, int $limit): void
    {
        $count = (clone $query)->count();

        if ($count === 0) {
            throw ValidationException::withMessages(['export' => 'Aucune activité à exporter pour ces critères.']);
        }

        if ($count > $limit) {
            throw ValidationException::withMessages([
                'export' => "Trop d'activités ({$count}) : affinez les filtres pour en exporter au plus {$limit}.",
            ]);
        }
    }

    private function actionLabel(?string $action): string
    {
        return self::ACTIONS[$action] ?? ucfirst((string) $action);
    }

    private function resultatLabel(ActivityLog $log): string
    {
        return match ($log->estReussie()) {
            true => 'Succès',
            false => 'Échec',
            null => '',
        };
    }

    private function profil(?string $type): string
    {
        return match ($type) {
            'admin' => 'Administration',
            'student' => 'Étudiant',
            default => 'Non connecté',
        };
    }

    private function dateFormat(): string
    {
        return systemConfig('date_format', 'd/m/Y').' H:i:s';
    }
}
