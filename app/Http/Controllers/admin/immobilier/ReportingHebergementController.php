<?php

namespace App\Http\Controllers\admin\immobilier;

use App\Http\Controllers\Controller;
use App\Models\Campagne;
use App\Models\Cite;
use App\Services\AdmissionReportingService;
use App\Services\FinanceReportingService;
use App\Services\HousingReportingService;
use App\Services\ParkReportingService;
use App\Services\RemboursementReportingService;
use App\Services\ResidentReportingService;
use App\Services\VieResidentielleReportingService;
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
        // « Maintenance » et « Départs » sont des onglets de « Vie résidentielle » : les anciennes adresses y mènent.
        if ($onglet = HousingReportingService::ONGLETS_VIE_CITE[$module] ?? null) {
            return redirect()->route('admin.hebergement.reporting.module', ['module' => 'vie-cite', 'onglet' => $onglet] + $request->query());
        }
        abort_unless($module === 'synthese' || isset(HousingReportingService::MODULES[$module]), 404);
        $user = $request->user('admin');
        $modules = $service->visibleModules($user);
        abort_unless($module === 'synthese' || isset($modules[$module]), 403);
        ['filters' => $filters, 'periode' => $periode, 'debut' => $debut, 'fin' => $fin] = $this->periode($request);
        $citeId = $module === 'audit' ? null : ($filters['cite'] ?? null);
        $citeQuery = $module === 'parc-immobilier' ? app(ParkReportingService::class)->cites($user) : Cite::query();
        abort_if($module === 'parc-immobilier' && $citeId && !(clone $citeQuery)->whereKey($citeId)->exists(), 403);
        $cites = $citeQuery->orderBy('name')->get(['id_cite', 'name']);
        $query = array_filter(['periode' => $filters['periode'] ?? null, 'debut' => $filters['debut'] ?? null, 'fin' => $filters['fin'] ?? null, 'cite' => $citeId]);
        // Onglet « Chambres » du parc : liste paginée et filtrée. Les props sont des fonctions : un filtre de la liste
        // ne recharge qu'elle (`only`), sans recalculer le rapport.
        $parc = $module === 'parc-immobilier' ? app(ParkReportingService::class) : null;
        // Campagnes et admissions : choix « Campagne affichée » (`?campagne=<id>` ou `toutes`) ; par défaut (ou identifiant
        // inconnu), la campagne active, sinon la plus récente.
        // Même choix pour Résidents et contrats (résidents de la campagne affichée) et Loyers et paiements.
        $parCampagne = in_array($module, ['campagnes', 'residents', 'finances'], true);
        $campagnes = $parCampagne
            ? Campagne::query()->orderByDesc('created_at')->get(['id_campagne', 'libelle', 'annee_campagne', 'statut'])
            : collect();
        $campagne = $parCampagne ? $this->campagneChoisie((string) $request->query('campagne', ''), $campagnes) : null;

        $peutExporter = (bool) $user?->hasPermission('hebergement.reporting.export');

        return Inertia::render('Admin/Hebergement/Reporting/Index', [
            // The entry page lets users choose a module without loading every report.
            'reports' => fn () => $module === 'synthese' ? [] : array_values($service->reports($module, $debut, $fin, $citeId, $user, $campagne)),
            'exportsEquipements' => $peutExporter && $module === 'equipements' ? collect(['excel', 'pdf'])->mapWithKeys(fn ($format) => [
                $format => route('admin.hebergement.reporting.equipements.export', [
                    'format' => $format, 'debut' => $debut->toDateString(), 'fin' => $fin->toDateString(), 'cite' => $citeId,
                ]),
            ]) : null,
            'chambres' => function () use ($parc, $user, $request, $peutExporter) {
                if (!$parc) {
                    return null;
                }
                // Filtres en cascade : un choix qui n'est plus proposé (bâtiment d'une autre cité…) est abandonné.
                ['filtres' => $filtres, 'options' => $options] = $parc->filtresEtOptions($user, $request->query());

                return [
                    'liste' => $parc->listeChambres($user, $filtres),
                    'filtres' => $filtres,
                    'options' => $options,
                    'exports' => ! $peutExporter ? null : [
                        'excel' => route('admin.hebergement.reporting.chambres.excel', array_filter($filtres)),
                        'pdf' => route('admin.hebergement.reporting.chambres.pdf', array_filter($filtres)),
                    ],
                ];
            },
            // Onglet « Détail des demandes » des campagnes : liste paginée et filtrée, rechargée seule (`only`).
            'demandes' => function () use ($module, $campagne, $user, $request, $peutExporter) {
                if ($module !== 'campagnes' || $campagne === null) {
                    return null;
                }
                $service = app(AdmissionReportingService::class);
                ['filtres' => $filtres, 'options' => $options] = $service->filtresEtOptions($request->query(), $campagne);
                $parametres = array_filter(\Illuminate\Support\Arr::except($filtres, ['depot_debut', 'depot_fin'])) + ['campagne' => $campagne];

                return [
                    'liste' => $service->liste($campagne, $filtres, $user),
                    'filtres' => $filtres,
                    'options' => $options,
                    'toutes' => $campagne === HousingReportingService::TOUTES_CAMPAGNES,
                    'exports' => ! $peutExporter ? null : [
                        'excel' => route('admin.hebergement.reporting.demandes.excel', $parametres),
                        'pdf' => route('admin.hebergement.reporting.demandes.pdf', $parametres),
                    ],
                ];
            },
            // Onglet « Détail des résidents » : liste paginée et filtrée, rechargée seule (`only`).
            'residents' => function () use ($module, $campagne, $request, $peutExporter) {
                if ($module !== 'residents' || $campagne === null) {
                    return null;
                }
                $service = app(ResidentReportingService::class);
                ['filtres' => $filtres, 'options' => $options] = $service->filtresEtOptions($request->query(), $campagne);
                $parametres = array_filter($filtres) + ['campagne' => $campagne];

                return [
                    'liste' => $service->liste($campagne, $filtres, max(1, $request->integer('page', 1))),
                    'filtres' => $filtres,
                    'options' => $options,
                    'toutes' => $campagne === HousingReportingService::TOUTES_CAMPAGNES,
                    'exports' => ! $peutExporter ? null : [
                        'excel' => route('admin.hebergement.reporting.residents.excel', $parametres),
                        'pdf' => route('admin.hebergement.reporting.residents.pdf', $parametres),
                    ],
                ];
            },
            // Onglet « Détail des paiements » des loyers et paiements : liste paginée et filtrée, rechargée seule (`only`).
            'paiements' => function () use ($module, $campagne, $request, $peutExporter) {
                if ($module !== 'finances' || $campagne === null) {
                    return null;
                }
                $service = app(FinanceReportingService::class);
                ['filtres' => $filtres, 'options' => $options] = $service->filtresEtOptions($request->query(), $campagne);
                $parametres = array_filter(\Illuminate\Support\Arr::except($filtres, ['date_debut', 'date_fin'])) + ['campagne' => $campagne];

                return [
                    'liste' => $service->liste($campagne, $filtres),
                    'filtres' => \Illuminate\Support\Arr::except($filtres, ['date_debut', 'date_fin']),
                    'options' => $options,
                    'exports' => ! $peutExporter ? null : [
                        'excel' => route('admin.hebergement.reporting.paiements.excel', $parametres),
                        'pdf' => route('admin.hebergement.reporting.paiements.pdf', $parametres),
                    ],
                ];
            },
            // Vue générale des loyers et paiements : étudiants de la campagne ayant des impayés.
            'etudiantsImpayes' => fn () => $module === 'finances' && $campagne !== null
                ? app(FinanceReportingService::class)->etudiantsImpayes($campagne) : null,
            // Graphique « Encaissements » de la même vue : montants validés par jour.
            'encaissements' => fn () => $module === 'finances' && $campagne !== null
                ? app(FinanceReportingService::class)->encaissementsParJour($campagne) : null,
            // Onglet « Détail des remboursements » des loyers et paiements (agents qui consultent les remboursements de caution).
            'remboursements' => function () use ($module, $campagne, $request, $user, $peutExporter) {
                $service = app(RemboursementReportingService::class);
                if ($module !== 'finances' || $campagne === null || !$service->disponible($user)) {
                    return null;
                }
                ['filtres' => $filtres, 'options' => $options] = $service->filtresEtOptions($request->query(), $campagne);
                $parametres = $service->parametres($filtres) + ['campagne' => $campagne];

                return [
                    'liste' => $service->liste($campagne, $filtres),
                    'filtres' => $filtres,
                    'options' => $options,
                    'exports' => ! $peutExporter ? null : [
                        'excel' => route('admin.hebergement.reporting.remboursements.excel', $parametres),
                        'pdf' => route('admin.hebergement.reporting.remboursements.pdf', $parametres),
                    ],
                ];
            },
            // Listes détaillées des onglets de « Vie résidentielle » (seulement ceux que l'agent peut consulter).
            'listesVieCite' => function () use ($module, $user, $request, $debut, $fin, $citeId, $query) {
                if ($module !== 'vie-cite') {
                    return null;
                }
                $service = app(VieResidentielleReportingService::class);

                return collect(array_keys(VieResidentielleReportingService::DROITS))->filter(fn ($onglet) => $service->disponible($onglet, $user))
                    ->mapWithKeys(fn ($onglet) => [$onglet => $service->props($onglet, $request->query(), [$debut->toDateString(), $fin->toDateTimeString()], $citeId, $user, $query)])->all();
            },
            'module' => $module,
            'modules' => collect($modules)->except($module === 'synthese' ? ['audit', 'parametrage-herb', 'entree-logement'] : [])->map(fn ($label, $key) => [
                'key' => $key,
                'label' => $label,
                'href' => route('admin.hebergement.reporting.module', ['module' => $key] + $query),
            ])->values(),
            'filters' => ['periode' => $periode, 'debut' => $debut->toDateString(), 'fin' => $fin->toDateString(), 'cite' => $citeId, 'campagne' => $campagne],
            'campagnes' => $campagnes->map(fn (Campagne $option) => [
                'id' => (string) $option->id_campagne,
                'libelle' => $option->libelle ?: $option->annee_campagne,
                'annee' => $option->annee_campagne,
                'active' => $option->statut === 'active',
            ])->values(),
            'cites' => $cites->map(fn ($cite) => ['id' => $cite->id_cite, 'name' => $cite->name])->values(),
            'synthese' => route('admin.hebergement.reporting.index', $query),
            'generatedAt' => now()->format('d/m/Y à H:i'),
        ])->toResponse($request)->header('Cache-Control', 'private, no-store');
    }

    /** Période (mois en cours par défaut) et cité du rapport, lues dans la requête. */
    private function periode(Request $request): array
    {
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

        return compact('filters', 'periode', 'debut', 'fin');
    }

    /** Liste d'un onglet de « Vie résidentielle », avec sa période et ses filtres : Excel téléchargé ou PDF à imprimer. */
    public function exporterVieCite(Request $request, HousingReportingService $service, VieResidentielleReportingService $listes, string $onglet, string $format)
    {
        $user = $request->user('admin');
        abort_unless(isset($service->visibleModules($user)['vie-cite']) && $listes->disponible($onglet, $user), 403);
        ['filters' => $filters, 'debut' => $debut, 'fin' => $fin] = $this->periode($request);
        $export = $listes->export($onglet, $request->query(), [$debut->toDateString(), $fin->toDateTimeString()], $filters['cite'] ?? null, $user);
        $fichier = $onglet.'-'.now()->format('Y-m-d');

        if ($format === 'excel') {
            $classeur = SimpleXlsx::download($fichier.'.xlsx', ucfirst($onglet), $export['entetes'], $export['lignes']);
            $classeur->headers->set('Cache-Control', 'private, no-store');

            return $classeur;
        }

        return Pdf::loadView('pdf.liste-provisoire', [
            'titre' => $export['titre'], 'campagne' => null, 'resume' => 'ligne(s)',
            'precisions' => implode(' · ', array_filter(['Du '.$debut->format('d/m/Y').' au '.$fin->format('d/m/Y'), $export['precisions']])),
            'entetes' => ['N°', ...$export['entetes']],
            'lignes' => array_map(fn (array $ligne, int $index) => [$index + 1, ...array_map(fn ($valeur) => is_float($valeur) ? number_format($valeur, 0, ',', ' ') : $valeur, $ligne)],
                $export['lignes'], array_keys($export['lignes'])),
            'par_page' => 25, 'largeurs' => [4, ...$export['largeurs']],
            'vide' => 'Aucune ligne pour les filtres sélectionnés.',
            'pied' => $onglet === 'departs' ? 'Demandes de la période et sorties approuvées restant à réaliser ; situation à la date d’édition.' : 'États à la date d’édition.',
        ])->setPaper('a4', 'landscape')->stream($fichier.'.pdf')->header('Cache-Control', 'private, no-store');
    }

    public function exporterEquipements(Request $request, HousingReportingService $service, string $format)
    {
        $user = $request->user('admin');
        abort_unless(isset($service->visibleModules($user)['equipements']), 403);
        $filtres = $request->validate([
            'liste' => ['required', Rule::in(['inventaire', 'affectations'])],
            'debut' => ['required', 'date_format:Y-m-d'],
            'fin' => ['required', 'date_format:Y-m-d', 'after_or_equal:debut'],
            'cite' => ['nullable', 'string'],
            'residence' => ['nullable', 'string'],
            'equipement' => ['nullable', 'string'],
            'recherche' => ['nullable', 'string'],
            'type' => ['nullable', 'string'],
            'etat' => ['nullable', 'string'],
        ]);
        $debut = Carbon::parse($filtres['debut'])->startOfDay();
        $fin = Carbon::parse($filtres['fin'])->endOfDay();
        $rapport = $service->reports('equipements', $debut, $fin, $filtres['cite'] ?? null, $user);
        $affectations = $filtres['liste'] === 'affectations';
        $table = $rapport['equipements']['sections'][$affectations ? 2 : 1]['tables'][0] ?? null;
        abort_if(!$table, 404);

        $colonnes = $affectations ? ['residence' => 0, 'equipement' => 1] : ['type' => 1, 'etat' => 7];
        $normaliser = fn ($texte) => mb_strtolower(\Illuminate\Support\Str::ascii($texte));
        $recherche = $affectations ? '' : ($filtres['recherche'] ?? '');
        $lignes = collect($table['rows'])->filter(function ($ligne) use ($colonnes, $filtres, $normaliser, $recherche) {
            foreach ($colonnes as $cle => $index) {
                if (isset($filtres[$cle]) && $ligne[$index] !== $filtres[$cle]) {
                    return false;
                }
            }
            return $recherche === '' || str_contains($normaliser($ligne[0]), $normaliser($recherche));
        })->values()->all();
        $fichier = 'equipements-'.$filtres['liste'].'-'.now()->format('Y-m-d');
        if ($format === 'excel') {
            $classeur = SimpleXlsx::download($fichier.'.xlsx', 'Équipements', $table['headers'], $lignes);
            $classeur->headers->set('Cache-Control', 'private, no-store');
            return $classeur;
        }

        $precisions = array_intersect_key($filtres, $colonnes);
        if ($recherche !== '') {
            $precisions[] = 'Recherche « '.$recherche.' »';
        }
        if ($affectations && count($lignes) > 1) {
            $lignes[] = ['Total', '', ...array_map(fn ($i) => array_sum(array_column($lignes, $i)), range(2, 8))];
        }
        return Pdf::loadView('pdf.liste-provisoire', [
            'titre' => $table['title'], 'campagne' => null, 'resume' => 'ligne(s)',
            'precisions' => implode(' · ', array_filter($precisions)),
            'entetes' => $table['headers'], 'lignes' => $lignes, 'par_page' => 25,
            'largeurs' => $affectations ? [17, 20, 8, 9, 8, 9, 9, 11, 9] : [22, 16, 10, 9, 9, 10, 8, 16],
            'vide' => 'Aucun équipement pour les filtres sélectionnés.',
            'pied' => $affectations ? 'Envois et retours cumulés. Les états concernent les équipements sur place.'
                : 'Stock central actuel. Mouvements du '.$debut->format('d/m/Y').' au '.$fin->format('d/m/Y').'.',
        ])->setPaper('a4', 'landscape')->stream($fichier.'.pdf')->header('Cache-Control', 'private, no-store');
    }

    /** Identifiant de la campagne affichée, ou `toutes` (aussi quand il n'existe aucune campagne). */
    private function campagneChoisie(string $id, \Illuminate\Support\Collection $campagnes): string
    {
        if ($id === HousingReportingService::TOUTES_CAMPAGNES) {
            return $id;
        }
        $choisie = ($id !== '' ? $campagnes->first(fn (Campagne $campagne) => (string) $campagne->id_campagne === $id) : null)
            ?? $campagnes->first(fn (Campagne $campagne) => $campagne->statut === 'active')
            ?? $campagnes->first();

        return $choisie ? (string) $choisie->id_campagne : HousingReportingService::TOUTES_CAMPAGNES;
    }

    public function demandesExcel(Request $request, HousingReportingService $service, AdmissionReportingService $demandes)
    {
        return $this->exporterDemandes($request, $service, $demandes, 'excel');
    }

    public function demandesPdf(Request $request, HousingReportingService $service, AdmissionReportingService $demandes)
    {
        return $this->exporterDemandes($request, $service, $demandes, 'pdf');
    }

    /**
     * Liste des demandes de l'onglet « Détail des demandes » avec les mêmes filtres et la même campagne : classeur Excel
     * téléchargé, ou PDF à imprimer ouvert dans le navigateur (vue `pdf.liste-provisoire`, A4 paysage).
     */
    private function exporterDemandes(Request $request, HousingReportingService $service, AdmissionReportingService $demandes, string $format)
    {
        $user = $request->user('admin');
        abort_unless(isset($service->visibleModules($user)['campagnes']), 403);
        $campagnes = Campagne::query()->orderByDesc('created_at')->get(['id_campagne', 'libelle', 'annee_campagne', 'statut']);
        $campagne = $this->campagneChoisie((string) $request->query('campagne', ''), $campagnes);
        ['filtres' => $filtres, 'options' => $options] = $demandes->filtresEtOptions($request->query(), $campagne);
        ['entetes' => $entetes, 'lignes' => $lignes] = $demandes->export($campagne, $filtres, $user);
        $fichier = 'demandes-'.now()->format('Y-m-d');

        if ($format === 'excel') {
            $classeur = SimpleXlsx::download($fichier.'.xlsx', 'Demandes', $entetes, $lignes);
            $classeur->headers->set('Cache-Control', 'private, no-store');

            return $classeur;
        }

        $nom = fn (string $liste, string $id) => collect($options[$liste])->firstWhere('id', $id)['name'] ?? null;
        $choisie = $campagnes->first(fn (Campagne $item) => (string) $item->id_campagne === $campagne);
        $toutes = $campagne === HousingReportingService::TOUTES_CAMPAGNES;

        return Pdf::loadView('pdf.liste-provisoire', [
            'titre' => 'Liste des demandes',
            'campagne' => $choisie ? ($choisie->libelle ?: $choisie->annee_campagne) : null,
            'resume' => 'demande(s)',
            'precisions' => implode(' · ', array_filter([
                $toutes ? 'Toutes les campagnes' : null,
                $options['depot_libelle'] ? 'Déposées : '.$options['depot_libelle'] : null,
                $filtres['etat'] ? $nom('etats', $filtres['etat']) : null,
                $filtres['volet'] ? 'Type de demande : '.$nom('volets', $filtres['volet']) : null,
                $filtres['genre'] ? 'Genre : '.$nom('genres', $filtres['genre']) : null,
                $filtres['niveau'] ? 'Niveau : '.$nom('niveaux', $filtres['niveau']) : null,
                $filtres['filiere'] ? 'Filière : '.$nom('filieres', $filtres['filiere']) : null,
                $filtres['groupe_sanguin'] ? 'Groupe sanguin : '.$nom('groupes_sanguins', $filtres['groupe_sanguin']) : null,
                $filtres['boursier'] ? $nom('bourses', $filtres['boursier']) : null,
                $filtres['derogation'] ? $nom('derogations', $filtres['derogation']) : null,
                $filtres['recherche'] !== '' ? 'Recherche « '.$filtres['recherche'].' »' : null,
            ])),
            'entetes' => ['N°', ...$entetes],
            'lignes' => array_map(fn (array $ligne, int $index) => [$index + 1, ...$ligne], $lignes, array_keys($lignes)),
            'par_page' => 25,
            'largeurs' => $toutes ? [4, 11, 10, 17, 9, 6, 8, 7, 8, 12, 8] : [4, 11, 20, 10, 7, 9, 8, 8, 13, 10],
            'vide' => 'Aucune demande pour les filtres sélectionnés.',
            'pied' => 'Demandes déposées (hors brouillons) ; état du dossier à la date d’édition.',
        ])->setPaper('a4', 'landscape')->stream($fichier.'.pdf')->header('Cache-Control', 'private, no-store');
    }

    public function residentsExcel(Request $request, HousingReportingService $service, ResidentReportingService $residents)
    {
        return $this->exporterResidents($request, $service, $residents, 'excel');
    }

    public function residentsPdf(Request $request, HousingReportingService $service, ResidentReportingService $residents)
    {
        return $this->exporterResidents($request, $service, $residents, 'pdf');
    }

    /**
     * Liste de l'onglet « Détail des résidents » avec les mêmes filtres et la même campagne : classeur Excel téléchargé,
     * ou PDF à imprimer ouvert dans le navigateur (vue `pdf.liste-provisoire`, A4 paysage).
     */
    private function exporterResidents(Request $request, HousingReportingService $service, ResidentReportingService $residents, string $format)
    {
        $user = $request->user('admin');
        abort_unless(isset($service->visibleModules($user)['residents']), 403);
        $campagnes = Campagne::query()->orderByDesc('created_at')->get(['id_campagne', 'libelle', 'annee_campagne', 'statut']);
        $campagne = $this->campagneChoisie((string) $request->query('campagne', ''), $campagnes);
        ['filtres' => $filtres, 'options' => $options] = $residents->filtresEtOptions($request->query(), $campagne);
        ['entetes' => $entetes, 'lignes' => $lignes] = $residents->export($campagne, $filtres);
        $fichier = 'residents-'.now()->format('Y-m-d');

        if ($format === 'excel') {
            $classeur = SimpleXlsx::download($fichier.'.xlsx', 'Résidents', $entetes, $lignes);
            $classeur->headers->set('Cache-Control', 'private, no-store');

            return $classeur;
        }

        $nom = fn (string $liste, string $id) => collect($options[$liste])->firstWhere('id', $id)['name'] ?? null;
        $choisie = $campagnes->first(fn (Campagne $item) => (string) $item->id_campagne === $campagne);
        $toutes = $campagne === HousingReportingService::TOUTES_CAMPAGNES;

        return Pdf::loadView('pdf.liste-provisoire', [
            'titre' => 'Liste des résidents',
            'campagne' => $choisie ? ($choisie->libelle ?: $choisie->annee_campagne) : null,
            'resume' => 'résident(s)',
            'precisions' => implode(' · ', array_filter([
                $toutes ? 'Toutes les campagnes' : null,
                $filtres['residence'] ? $nom('cites', $filtres['residence']) : null,
                $filtres['batiment'] ? $nom('batiments', $filtres['batiment']) : null,
                $filtres['type'] ? 'Type de chambre : '.$nom('types', $filtres['type']) : null,
                $filtres['genre'] ? 'Genre : '.$nom('genres', $filtres['genre']) : null,
                $filtres['volet'] ? 'Type de demande : '.$nom('volets', $filtres['volet']) : null,
                $filtres['niveau'] ? 'Niveau : '.$nom('niveaux', $filtres['niveau']) : null,
                $filtres['filiere'] ? 'Filière : '.$nom('filieres', $filtres['filiere']) : null,
                $filtres['boursier'] ? $nom('bourses', $filtres['boursier']) : null,
                $filtres['pmr'] ? 'PMR confirmé : '.$nom('pmr', $filtres['pmr']) : null,
                $filtres['groupe_sanguin'] ? 'Groupe sanguin : '.$nom('groupes_sanguins', $filtres['groupe_sanguin']) : null,
                $filtres['contrat'] ? $nom('contrats', $filtres['contrat']) : null,
                $filtres['recherche'] !== '' ? 'Recherche « '.$filtres['recherche'].' »' : null,
            ])),
            'entetes' => ['N°', ...$entetes],
            'lignes' => array_map(fn (array $ligne, int $index) => [$index + 1, ...$ligne], $lignes, array_keys($lignes)),
            'par_page' => 25,
            'largeurs' => $toutes ? [4, 8, 12, 8, 5, 8, 6, 8, 8, 8, 7, 7, 11] : [4, 14, 9, 6, 9, 7, 9, 9, 9, 7, 7, 10],
            'vide' => 'Aucun résident pour les filtres sélectionnés.',
            'pied' => 'Étudiants résidents ; logement et contrat de l’affectation en cours à la date d’édition.',
        ])->setPaper('a4', 'landscape')->stream($fichier.'.pdf')->header('Cache-Control', 'private, no-store');
    }

    public function paiementsExcel(Request $request, HousingReportingService $service, FinanceReportingService $paiements)
    {
        return $this->exporterPaiements($request, $service, $paiements, 'excel');
    }

    public function paiementsPdf(Request $request, HousingReportingService $service, FinanceReportingService $paiements)
    {
        return $this->exporterPaiements($request, $service, $paiements, 'pdf');
    }

    /**
     * Liste de l'onglet « Détail des paiements » avec les mêmes filtres et la même campagne : classeur Excel téléchargé,
     * ou PDF à imprimer ouvert dans le navigateur (vue `pdf.liste-provisoire`, A4 paysage).
     */
    private function exporterPaiements(Request $request, HousingReportingService $service, FinanceReportingService $paiements, string $format)
    {
        $user = $request->user('admin');
        abort_unless(isset($service->visibleModules($user)['finances']), 403);
        $campagnes = Campagne::query()->orderByDesc('created_at')->get(['id_campagne', 'libelle', 'annee_campagne', 'statut']);
        $campagne = $this->campagneChoisie((string) $request->query('campagne', ''), $campagnes);
        ['filtres' => $filtres, 'options' => $options] = $paiements->filtresEtOptions($request->query(), $campagne);
        ['entetes' => $entetes, 'lignes' => $lignes] = $paiements->export($campagne, $filtres);
        $fichier = 'paiements-'.now()->format('Y-m-d');

        if ($format === 'excel') {
            $classeur = SimpleXlsx::download($fichier.'.xlsx', 'Paiements', $entetes, $lignes);
            $classeur->headers->set('Cache-Control', 'private, no-store');

            return $classeur;
        }

        $nom = fn (string $liste, string $id) => collect($options[$liste])->firstWhere('id', $id)['name'] ?? null;
        $choisie = $campagnes->first(fn (Campagne $item) => (string) $item->id_campagne === $campagne);
        $montant = fn ($valeur) => number_format((float) $valeur, 0, ',', ' ');

        return Pdf::loadView('pdf.liste-provisoire', [
            'titre' => 'Liste des paiements',
            'campagne' => $choisie ? ($choisie->libelle ?: $choisie->annee_campagne) : null,
            'resume' => 'paiement(s)',
            'precisions' => implode(' · ', array_filter([
                $campagne === HousingReportingService::TOUTES_CAMPAGNES ? 'Toutes les campagnes' : null,
                $options['date_libelle'] ? 'Payés : '.$options['date_libelle'] : null,
                $filtres['residence'] ? $nom('cites', $filtres['residence']) : null,
                $filtres['batiment'] ? $nom('batiments', $filtres['batiment']) : null,
                $filtres['statut'] ? 'Statut : '.$nom('statuts', $filtres['statut']) : null,
                $filtres['type'] ? 'Type : '.$nom('types', $filtres['type']) : null,
                $filtres['canal'] ? 'Moyen de paiement : '.$nom('canaux', $filtres['canal']) : null,
                $filtres['recherche'] !== '' ? 'Recherche « '.$filtres['recherche'].' »' : null,
            ])),
            'entetes' => ['N°', ...$entetes],
            // Montants lisibles à l'impression (« 25 000 ») ; l'Excel garde des nombres.
            'lignes' => array_map(fn (array $ligne, int $index) => [$index + 1, ...array_slice($ligne, 0, 9), $montant($ligne[9])], $lignes, array_keys($lignes)),
            'par_page' => 25,
            'largeurs' => [4, 8, 11, 15, 9, 10, 11, 8, 10, 9, 9],
            'vide' => 'Aucun paiement pour les filtres sélectionnés.',
            'pied' => 'Paiements de la campagne affichée. Montants en F CFA.',
        ])->setPaper('a4', 'landscape')->stream($fichier.'.pdf')->header('Cache-Control', 'private, no-store');
    }

    public function remboursementsExcel(Request $request, HousingReportingService $service, RemboursementReportingService $remboursements)
    {
        return $this->exporterRemboursements($request, $service, $remboursements, 'excel');
    }

    public function remboursementsPdf(Request $request, HousingReportingService $service, RemboursementReportingService $remboursements)
    {
        return $this->exporterRemboursements($request, $service, $remboursements, 'pdf');
    }

    /**
     * Liste de l'onglet « Détail des remboursements » avec les mêmes filtres et la même campagne : classeur Excel
     * téléchargé, ou PDF à imprimer ouvert dans le navigateur (vue `pdf.liste-provisoire`, A4 paysage).
     */
    private function exporterRemboursements(Request $request, HousingReportingService $service, RemboursementReportingService $remboursements, string $format)
    {
        $user = $request->user('admin');
        abort_unless(isset($service->visibleModules($user)['finances']) && $remboursements->disponible($user), 403);
        $campagnes = Campagne::query()->orderByDesc('created_at')->get(['id_campagne', 'libelle', 'annee_campagne', 'statut']);
        $campagne = $this->campagneChoisie((string) $request->query('campagne', ''), $campagnes);
        ['filtres' => $filtres, 'options' => $options] = $remboursements->filtresEtOptions($request->query(), $campagne);
        ['entetes' => $entetes, 'lignes' => $lignes] = $remboursements->export($campagne, $filtres);
        $fichier = 'remboursements-caution-'.now()->format('Y-m-d');

        if ($format === 'excel') {
            $classeur = SimpleXlsx::download($fichier.'.xlsx', 'Remboursements', $entetes, $lignes);
            $classeur->headers->set('Cache-Control', 'private, no-store');

            return $classeur;
        }

        $nom = fn (string $liste, string $id) => collect($options[$liste])->firstWhere('id', $id)['name'] ?? null;
        $choisie = $campagnes->first(fn (Campagne $item) => (string) $item->id_campagne === $campagne);
        // Montants lisibles à l'impression (« 25 000 », « — » s'il n'est pas encore connu) ; l'Excel garde des nombres.
        $montant = fn ($valeur) => $valeur === null ? '—' : number_format((float) $valeur, 0, ',', ' ');

        return Pdf::loadView('pdf.liste-provisoire', [
            'titre' => 'Liste des remboursements de caution',
            'campagne' => $choisie ? ($choisie->libelle ?: $choisie->annee_campagne) : null,
            'resume' => 'dossier(s)',
            'precisions' => implode(' · ', array_filter([
                $campagne === HousingReportingService::TOUTES_CAMPAGNES ? 'Toutes les campagnes' : null,
                $filtres['residence'] ? $nom('cites', $filtres['residence']) : null,
                $filtres['batiment'] ? $nom('batiments', $filtres['batiment']) : null,
                $filtres['etape'] ? 'Étape : '.$nom('etapes', $filtres['etape']) : null,
                $filtres['recherche'] !== '' ? 'Recherche « '.$filtres['recherche'].' »' : null,
            ])),
            'entetes' => ['N°', ...$entetes],
            'lignes' => array_map(fn (array $ligne, int $index) => [$index + 1, ...array_slice($ligne, 0, 6), ...array_map($montant, array_slice($ligne, 6, 4)), $ligne[10], $ligne[11]], $lignes, array_keys($lignes)),
            'par_page' => 25,
            'largeurs' => [4, 8, 10, 13, 8, 9, 8, 8, 8, 8, 8, 8, 10],
            'vide' => 'Aucun remboursement pour les filtres sélectionnés.',
            'pied' => 'Remboursements de caution de la campagne affichée ; étapes à la date d’édition. Montants en F CFA.',
        ])->setPaper('a4', 'landscape')->stream($fichier.'.pdf')->header('Cache-Control', 'private, no-store');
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
