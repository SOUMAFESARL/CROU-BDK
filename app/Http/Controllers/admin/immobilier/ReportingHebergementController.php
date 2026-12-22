<?php

namespace App\Http\Controllers\admin\immobilier;

use App\Http\Controllers\Controller;
use App\Models\Cite;
use App\Services\HousingReportingService;
use App\Services\ParkReportingService;
use App\Support\SimpleXlsx;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

class ReportingHebergementController extends Controller
{
    public function index(Request $request, HousingReportingService $service, string $module = 'synthese')
    {
        abort_unless($module === 'synthese' || isset(HousingReportingService::MODULES[$module]), 404);
        $user = $request->user('admin');
        $modules = $service->visibleModules($user);
        abort_unless($module === 'synthese' || isset($modules[$module]), 403);
        $filters = $request->validate([
            'periode' => ['nullable', Rule::in(['week', 'month', 'quarter', 'year', 'custom'])],
            'debut' => ['required_if:periode,custom', 'nullable', 'date_format:Y-m-d'],
            'fin' => ['required_if:periode,custom', 'nullable', 'date_format:Y-m-d', 'after_or_equal:debut'],
            'cite' => ['nullable', 'string', Rule::exists((new Cite)->getTable(), 'id_cite')],
        ]);
        $periode = $filters['periode'] ?? 'month';
        $debut = match ($periode) {
            'week' => now()->startOfWeek(),
            'quarter' => now()->startOfQuarter(),
            'year' => now()->startOfYear(),
            'custom' => Carbon::parse($filters['debut'])->startOfDay(),
            default => now()->startOfMonth(),
        };
        $fin = $periode === 'custom' ? Carbon::parse($filters['fin'])->endOfDay() : now()->endOfDay();
        $citeId = $module === 'audit' ? null : ($filters['cite'] ?? null);
        $citeQuery = $module === 'parc-immobilier' ? app(ParkReportingService::class)->cites($user) : Cite::query();
        abort_if($module === 'parc-immobilier' && $citeId && !(clone $citeQuery)->whereKey($citeId)->exists(), 403);
        $cites = $citeQuery->orderBy('name')->get(['id_cite', 'name']);
        $query = array_filter(['periode' => $filters['periode'] ?? null, 'debut' => $filters['debut'] ?? null, 'fin' => $filters['fin'] ?? null, 'cite' => $citeId]);
        // Onglet « Chambres » du parc : liste paginée et filtrée. Les props sont des fonctions : un filtre de la liste
        // ne recharge qu'elle (`only`), sans recalculer le rapport.
        $parc = $module === 'parc-immobilier' ? app(ParkReportingService::class) : null;

        return Inertia::render('Admin/Hebergement/Reporting/Index', [
            // The entry page lets users choose a module without loading every report.
            'reports' => fn () => $module === 'synthese' ? [] : array_values($service->reports($module, $debut, $fin, $citeId, $user)),
            'chambres' => function () use ($parc, $user, $request) {
                if (!$parc) {
                    return null;
                }
                // Filtres en cascade : un choix qui n'est plus proposé (bâtiment d'une autre cité…) est abandonné.
                ['filtres' => $filtres, 'options' => $options] = $parc->filtresEtOptions($user, $request->query());

                return [
                    'liste' => $parc->listeChambres($user, $filtres),
                    'filtres' => $filtres,
                    'options' => $options,
                    'exports' => [
                        'excel' => route('admin.hebergement.reporting.chambres.excel', array_filter($filtres)),
                        'pdf' => route('admin.hebergement.reporting.chambres.pdf', array_filter($filtres)),
                    ],
                ];
            },
            'module' => $module,
            'modules' => collect($modules)->map(fn ($label, $key) => [
                'key' => $key,
                'label' => $label,
                'href' => route('admin.hebergement.reporting.module', ['module' => $key] + $query),
            ])->values(),
            'filters' => ['periode' => $periode, 'debut' => $debut->toDateString(), 'fin' => $fin->toDateString(), 'cite' => $citeId],
            'cites' => $cites->map(fn ($cite) => ['id' => $cite->id_cite, 'name' => $cite->name])->values(),
            'synthese' => route('admin.hebergement.reporting.index', $query),
            'canExport' => (bool) $user?->hasPermission('hebergement.reporting.export'),
            'generatedAt' => now()->format('d/m/Y à H:i'),
        ])->toResponse($request)->header('Cache-Control', 'private, no-store');
    }

    public function chambresExcel(Request $request, HousingReportingService $service, ParkReportingService $parc)
    {
        return $this->exporterChambres($request, $service, $parc, 'excel');
    }

    public function chambresPdf(Request $request, HousingReportingService $service, ParkReportingService $parc)
    {
        return $this->exporterChambres($request, $service, $parc, 'pdf');
    }

    /**
     * Liste des chambres de l'onglet « Chambres » avec les mêmes filtres : classeur Excel téléchargé, ou PDF
     * à imprimer ouvert dans le navigateur (vue `pdf.liste-provisoire`, A4 paysage).
     */
    private function exporterChambres(Request $request, HousingReportingService $service, ParkReportingService $parc, string $format)
    {
        $user = $request->user('admin');
        abort_unless(isset($service->visibleModules($user)['parc-immobilier']), 403);
        ['filtres' => $filtres, 'options' => $options] = $parc->filtresEtOptions($user, $request->query());
        ['entetes' => $entetes, 'lignes' => $lignes] = $parc->exportChambres($user, $filtres);
        $fichier = 'chambres-'.now()->format('Y-m-d');

        if ($format === 'excel') {
            $classeur = SimpleXlsx::download($fichier.'.xlsx', 'Chambres', $entetes, $lignes);
            $classeur->headers->set('Cache-Control', 'private, no-store');

            return $classeur;
        }

        $nom = fn (string $liste, string $id) => collect($options[$liste])->firstWhere('id', $id)['name'] ?? null;

        return Pdf::loadView('pdf.liste-provisoire', [
            'titre' => 'Liste des chambres',
            'campagne' => null,
            'resume' => 'chambre(s)',
            'precisions' => implode(' · ', array_filter([
                $filtres['residence'] ? $nom('cites', $filtres['residence']) : null,
                $filtres['batiment'] ? $nom('batiments', $filtres['batiment']) : null,
                $filtres['type'] ? $nom('types', $filtres['type']) : null,
                $filtres['etat'] ? $nom('etats', $filtres['etat']) : null,
                $filtres['genre'] ? 'Genre admis : '.$nom('genres', $filtres['genre']) : null,
                $filtres['pmr'] ? $nom('pmr', $filtres['pmr']) : null,
                $filtres['recherche'] !== '' ? 'Recherche « '.$filtres['recherche'].' »' : null,
            ])),
            // Première colonne : rang de la ligne.
            'entetes' => ['N°', ...$entetes],
            'lignes' => array_map(fn (array $ligne, int $index) => [$index + 1, ...$ligne], $lignes, array_keys($lignes)),
            'par_page' => 25,
            'largeurs' => [4, 14, 14, 8, 16, 9, 8, 8, 8, 11],
            'vide' => 'Aucune chambre pour les filtres sélectionnés.',
            'pied' => 'Places libres : nombre de lits moins les places occupées ou réservées, pour une chambre attribuable seulement.',
        ])->setPaper('a4', 'landscape')->stream($fichier.'.pdf')->header('Cache-Control', 'private, no-store');
    }
}
