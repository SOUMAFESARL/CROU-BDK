<?php

namespace App\Http\Controllers\admin\immobilier\reaffectations;

use App\Http\Controllers\Controller;
use App\Http\Services\AttributionRules;
use App\Http\Services\LitService;
use App\Http\Services\ReaffectationService;
use App\Models\AssignationChambre;
use App\Models\Chambre;
use App\Models\Reaffectation;
use App\Services\AdminAccess;
use App\Services\ComparaisonChambres;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Page « Réaffectations » de la gestion hébergement (docs/notes/reaffectations.md) : demandes des étudiants à traiter,
 * réaffectations et permutations décidées par le service et historique (export CSV ou PDF).
 */
class ReaffectationController extends Controller
{
    private const ROUTE = 'admin.hebergement.reaffectations.';

    /** Statuts regroupés (indicateurs de la page et filtre `onglet`). */
    private const ONGLETS = [
        'a_traiter' => [Reaffectation::EN_ATTENTE],
        'acceptees' => [Reaffectation::VALIDEE],
        'refusees' => [Reaffectation::REJETEE, Reaffectation::REFUS_TIERS],
    ];

    public function __construct(private ReaffectationService $service, private AdminAccess $access) {}

    public function index(Request $request)
    {
        $admin = $request->user('admin');
        $filtres = $this->filtres($request);
        $base = $this->requete($filtres);
        $compteurs = (clone $base)->selectRaw('statut, count(*) as total')->groupBy('statut')->pluck('total', 'statut');
        $liste = (clone $base)->when($filtres['onglet'] !== '', fn ($q) => $q->whereIn('statut', self::ONGLETS[$filtres['onglet']]))
            ->with(['etudiant.genre', 'tiers', 'etapes', 'chambreOrigine.batiment', 'chambreOrigine.cite', 'chambreTiers.batiment', 'chambreTiers.cite',
                'chambreDestination.batiment', 'chambreDestination.cite', 'litOrigine', 'litDestination'])
            ->orderByRaw("case when statut = 'en_attente' then 0 when statut = 'attente_accord' then 1 else 2 end")
            ->orderByDesc('created_at')
            ->paginate(10)->withQueryString();
        $traiter = $this->access->allows($admin, self::ROUTE.'traiter');
        $creer = $this->access->allows($admin, self::ROUTE.'store');

        return Inertia::render('Admin/Hebergement/Reaffectations/Index', [
            'reaffectations' => $liste->through(fn (Reaffectation $r) => $this->presenter($r, $traiter)),
            'compteurs' => ['' => (int) $compteurs->sum()] + collect(self::ONGLETS)
                ->map(fn ($statuts) => (int) collect($statuts)->sum(fn ($statut) => $compteurs[$statut] ?? 0))->all(),
            'filters' => $filtres,
            'types' => Reaffectation::TYPES,
            'motifs' => Reaffectation::MOTIFS,
            'statuts' => Reaffectation::STATUTS,
            // Données des fenêtres « Traiter » et « Nouvelle réaffectation » (pré-contrôle à l'écran ; le serveur revérifie tout).
            'chambres' => $traiter || $creer ? $this->chambresLibres() : [],
            'residents' => $creer ? $this->residents() : [],
            'urls' => [
                'index' => route(self::ROUTE.'index'),
                'store' => $creer ? route(self::ROUTE.'store') : null,
                // Exports de l'historique avec les filtres en cours : CSV (tableur) ou PDF (impression).
                'export' => $this->access->allows($admin, self::ROUTE.'export') ? [
                    'csv' => route(self::ROUTE.'export', $request->query()),
                    'pdf' => route(self::ROUTE.'export', ['format' => 'pdf'] + $request->query()),
                ] : null,
            ],
        ]);
    }

    /**
     * Conformité des deux chambres d'une demande à traiter (JSON, fenêtre « Traiter ») : chambres des deux résidents
     * pour une permutation, chambre actuelle et chambre choisie (`chambre_id`) pour une réaffectation.
     */
    public function comparaison(Request $request, Reaffectation $reaffectation, ComparaisonChambres $comparaison): JsonResponse
    {
        $donnees = $request->validate(['chambre_id' => ['nullable', 'string', 'max:150']]);

        return response()->json($comparaison->pour($reaffectation, $donnees['chambre_id'] ?? null));
    }

    /** Validation (exécution) ou rejet d'une demande d'étudiant. */
    public function traiter(Request $request, Reaffectation $reaffectation): RedirectResponse
    {
        $donnees = $request->validate([
            'decision' => ['required', Rule::in(['valider', 'rejeter'])],
            'commentaire' => ['nullable', 'required_if:decision,rejeter', 'string'],
            'chambre_id' => ['nullable', 'string', 'max:150'],
            'numero_lit' => ['nullable', 'integer', 'min:1'],
        ], [
            'decision.required' => 'Choisissez la décision.',
            'decision.in' => 'La décision choisie n’est pas valide.',
            'commentaire.required_if' => 'Indiquez le motif du rejet : il sera communiqué à l’étudiant.',
            'commentaire.max' => 'Le commentaire ne doit pas dépasser 2 000 caractères.',
            'numero_lit.integer' => 'Le lit choisi n’est pas valide.',
        ]);
        $reaffectation = $this->service->traiter($reaffectation, $donnees, $request->user('admin'));

        return back()->with('success', $reaffectation->statut === Reaffectation::VALIDEE
            ? "Demande {$reaffectation->numero} validée : ".mb_strtolower(Reaffectation::TYPES[$reaffectation->type]).' exécutée.'
            : "Demande {$reaffectation->numero} rejetée.");
    }

    /** Réaffectation ou permutation décidée par le service, exécutée aussitôt. */
    public function store(Request $request): RedirectResponse
    {
        $donnees = $request->validate([
            'type' => ['required', Rule::in(array_keys(Reaffectation::TYPES))],
            'motif' => ['required', Rule::in(array_keys(Reaffectation::MOTIFS))],
            'motif_precision' => ['nullable', 'required_if:motif,autre', 'string', 'max:150'],
            'details' => ['required', 'string'],
            'etudiant_id' => ['required', 'string', 'max:150'],
            'etudiant_tiers_id' => ['nullable', 'required_if:type,'.Reaffectation::PERMUTATION, 'string', 'max:150'],
            'chambre_id' => ['nullable', 'required_if:type,'.Reaffectation::REAFFECTATION, 'string', 'max:150'],
            'numero_lit' => ['nullable', 'integer', 'min:1'],
        ], [
            'type.required' => 'Choisissez le type d’opération.',
            'motif.required' => 'Choisissez le motif.',
            'motif_precision.required_if' => 'Précisez le motif de la demande.',
            'motif_precision.max' => 'La précision du motif ne doit pas dépasser 150 caractères.',
            'details.required' => 'Décrivez la situation : elle sera gardée dans l’historique.',
            'details.min' => 'Décrivez la situation en au moins 10 caractères.',
            'details.max' => 'La description ne doit pas dépasser 2 000 caractères.',
            'etudiant_id.required' => 'Choisissez le résident.',
            'etudiant_tiers_id.required_if' => 'Choisissez le second résident.',
            'chambre_id.required_if' => 'Choisissez la nouvelle chambre.',
            'numero_lit.integer' => 'Le lit choisi n’est pas valide.',
        ]);
        $reaffectation = $this->service->creerParAdmin($donnees, $request->user('admin'));

        return back()->with('success', Reaffectation::TYPES[$reaffectation->type]." {$reaffectation->numero} exécutée.");
    }

    /** Historique filtré (mêmes filtres que la liste) : CSV par défaut, PDF imprimable avec `?format=pdf`. */
    public function export(Request $request): StreamedResponse|Response
    {
        $filtres = $this->filtres($request);
        $lignes = $this->requete($filtres)
            ->when($filtres['onglet'] !== '', fn ($q) => $q->whereIn('statut', self::ONGLETS[$filtres['onglet']]))
            ->with(['etudiant', 'tiers', 'chambreOrigine.cite', 'chambreDestination.cite', 'citeOrigine'])
            ->orderByDesc('created_at')->get();

        if ($request->query('format') === 'pdf') {
            return $this->exportPdf($lignes, $filtres);
        }

        return response()->streamDownload(function () use ($lignes) {
            $flux = fopen('php://output', 'w');
            fwrite($flux, "\xEF\xBB\xBF");
            fputcsv($flux, ['Numéro', 'Date de la demande', 'Type', 'Motif', 'Origine', 'Prise en charge souhaitée', 'Statut', 'Étudiant', 'Matricule',
                'Chambre de départ', 'Cité de départ', 'Chambre d’arrivée', 'Cité d’arrivée', 'Second étudiant', 'Matricule du second étudiant',
                'Date d’exécution', 'Traitée par', 'Commentaire'], ';');
            foreach ($lignes as $r) {
                fputcsv($flux, [
                    $r->numero, $r->created_at?->format('d/m/Y'), Reaffectation::TYPES[$r->type] ?? $r->type,
                    ReaffectationService::libelleMotif($r), $r->origine === 'admin' ? 'Service' : 'Étudiant', ReaffectationService::libellePriseEnCharge($r),
                    Reaffectation::STATUTS[$r->statut] ?? $r->statut, $r->etudiant?->name, $r->etudiant?->matricule,
                    $r->chambreOrigine?->numero_chambre, $r->citeOrigine?->name ?? $r->chambreOrigine?->cite?->name,
                    $r->chambreDestination?->numero_chambre, $r->chambreDestination?->cite?->name,
                    $r->tiers?->name, $r->tiers?->matricule, $r->execute_at?->format('d/m/Y'), $r->traite_par, $r->commentaire_decision,
                ], ';');
            }
            fclose($flux);
        }, 'reaffectations-'.now()->format('Y-m-d').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /**
     * Liste imprimable (s'ouvre dans le navigateur : impression ou enregistrement en PDF).
     *
     * @param  \Illuminate\Support\Collection<int, Reaffectation>  $reaffectations
     */
    private function exportPdf($reaffectations, array $filtres): Response
    {
        $entetes = ['N°', 'Demande', 'Date', 'Type', 'Motif', 'Statut', 'Étudiant', 'Matricule', 'Départ', 'Arrivée ou second étudiant', 'Exécution'];
        $lignes = $reaffectations->values()->map(fn (Reaffectation $r, int $index) => [
            $index + 1,
            $r->numero,
            $r->created_at?->format('d/m/Y'),
            Reaffectation::TYPES[$r->type] ?? $r->type,
            ReaffectationService::libelleMotif($r),
            Reaffectation::STATUTS[$r->statut] ?? $r->statut,
            $r->etudiant?->name,
            $r->etudiant?->matricule,
            trim(($r->chambreOrigine?->numero_chambre ?? '').' · '.($r->citeOrigine?->name ?? $r->chambreOrigine?->cite?->name ?? ''), ' ·'),
            $r->tiers
                ? trim($r->tiers->name.' ('.$r->tiers->matricule.')')
                : trim(($r->chambreDestination?->numero_chambre ?? '').' · '.($r->chambreDestination?->cite?->name ?? ''), ' ·'),
            $r->execute_at?->format('d/m/Y'),
        ])->all();

        return Pdf::loadView('pdf.liste-provisoire', [
            'titre' => 'Réaffectations et permutations',
            'precisions' => implode(' · ', array_filter([
                ['a_traiter' => 'À traiter', 'acceptees' => 'Demandes acceptées', 'refusees' => 'Demandes refusées'][$filtres['onglet']] ?? null,
                $filtres['type'] !== '' ? Reaffectation::TYPES[$filtres['type']] : null,
                $filtres['statut'] !== '' ? Reaffectation::STATUTS[$filtres['statut']] : null,
                $filtres['q'] !== '' ? 'Recherche « '.$filtres['q'].' »' : null,
            ])),
            'entetes' => $entetes,
            'lignes' => $lignes,
            'resume' => 'demande(s)',
            'vide' => 'Aucune réaffectation ni permutation pour ces critères.',
            'pied' => 'Historique des réaffectations et permutations enregistrées par le service de l’hébergement.',
        ])->setPaper('a4', 'landscape')->stream('reaffectations-'.now()->format('Y-m-d').'.pdf');
    }

    /** @return array{onglet: string, type: string, statut: string, motif: string, cite: string, annee: int|null, q: string} */
    private function filtres(Request $request): array
    {
        $onglet = (string) $request->query('onglet', '');
        $type = (string) $request->query('type', '');
        $statut = (string) $request->query('statut', '');
        $motif = (string) $request->query('motif', '');
        $annee = (int) $request->query('annee', 0);

        return [
            'onglet' => array_key_exists($onglet, self::ONGLETS) ? $onglet : '',
            'type' => array_key_exists($type, Reaffectation::TYPES) ? $type : '',
            'statut' => array_key_exists($statut, Reaffectation::STATUTS) ? $statut : '',
            'motif' => array_key_exists($motif, Reaffectation::MOTIFS) ? $motif : '',
            'cite' => (string) $request->query('cite', ''),
            'annee' => $annee >= 2000 && $annee <= 2100 ? $annee : null,
            'q' => trim((string) $request->query('q', '')),
        ];
    }

    private function requete(array $filtres): Builder
    {
        return Reaffectation::query()
            ->when($filtres['type'] !== '', fn ($q) => $q->where('type', $filtres['type']))
            ->when($filtres['statut'] !== '', fn ($q) => $q->where('statut', $filtres['statut']))
            ->when($filtres['motif'] !== '', fn ($q) => $q->where('motif', $filtres['motif']))
            ->when($filtres['cite'] !== '', fn ($q) => $q->where('cite_origine_id', $filtres['cite']))
            ->when($filtres['annee'], fn ($q, $annee) => $q->whereBetween('created_at', [now()->setDate($annee, 1, 1)->startOfDay(), now()->setDate($annee, 12, 31)->endOfDay()]))
            ->when($filtres['q'] !== '', function ($q) use ($filtres) {
                $terme = '%'.addcslashes($filtres['q'], '%_\\').'%';
                $etudiant = fn ($e) => $e->where('name', 'like', $terme)->orWhere('matricule', 'like', $terme);
                $q->where(fn ($w) => $w->where('numero', 'like', $terme)->orWhereHas('etudiant', $etudiant)->orWhereHas('tiers', $etudiant));
            });
    }

    private function presenter(Reaffectation $r, bool $traiter): array
    {
        $regles = app(AttributionRules::class);

        return [
            'id' => (string) $r->getKey(),
            'numero' => $r->numero,
            'date' => $r->created_at?->toDateTimeString(),
            'type' => $r->type,
            'motif' => $r->motif,
            'motif_precision' => $r->motif_precision,
            'prise_en_charge' => ReaffectationService::libellePriseEnCharge($r),
            'details' => $r->details,
            'origine' => $r->origine,
            'statut' => ReaffectationService::statut($r->statut),
            'etudiant' => $this->etudiant($r->etudiant, $regles),
            'tiers' => $r->tiers ? $this->etudiant($r->tiers, $regles) : null,
            'chambre_origine' => $this->service->libelleChambre($r->chambreOrigine),
            'cite_origine_id' => (string) $r->cite_origine_id,
            'lit_origine' => $r->litOrigine?->numero,
            'chambre_origine_id' => (string) $r->chambre_origine_id,
            'chambre_tiers' => $this->service->libelleChambre($r->chambreTiers),
            'chambre_destination' => $this->service->libelleChambre($r->chambreDestination),
            // Numéros seuls, pour la colonne « Chambres » de la liste.
            'numero_chambre_origine' => $r->chambreOrigine?->numero_chambre,
            'numero_chambre_tiers' => $r->chambreTiers?->numero_chambre,
            'numero_chambre_destination' => $r->chambreDestination?->numero_chambre,
            'lit_destination' => $r->litDestination?->numero,
            'commentaire_decision' => $r->commentaire_decision,
            'traite_par' => $r->traite_par,
            'traite_at' => $r->traite_at?->toDateTimeString(),
            'execute_at' => $r->execute_at?->toDateTimeString(),
            'etapes' => $this->service->etapes($r),
            'url_comparaison' => $traiter && $r->statut === Reaffectation::EN_ATTENTE ? route(self::ROUTE.'comparaison', $r->getKey()) : null,
            'url_traiter' => $traiter && $r->statut === Reaffectation::EN_ATTENTE ? route(self::ROUTE.'traiter', $r->getKey()) : null,
        ];
    }

    private function etudiant($etudiant, AttributionRules $regles): ?array
    {
        return $etudiant ? [
            'id' => (string) $etudiant->getKey(),
            'nom' => $etudiant->name,
            'matricule' => $etudiant->matricule,
            'sexe' => $regles->sexeEtudiant($etudiant),
            'pmr' => (bool) $etudiant->pmr_confirme,
        ] : null;
    }

    /** Chambres en service avec au moins un lit libre, pour le choix de la nouvelle chambre. */
    private function chambresLibres(): array
    {
        $regles = app(AttributionRules::class);
        $lits = app(LitService::class);

        return Chambre::query()->with(['batiment.typeOccupation', 'cite.typeCite', 'typeOccupation', 'typeChambre',
            'assignations' => fn ($q) => $q->mobilisantPlace()->with(['etudiant.genre', 'lit'])])
            ->where('statut', 'actif')->where('etat', 'disponible')->whereNotNull('numero_chambre')
            ->orderBy('cite_id')->orderBy('batiment_id')->orderBy('numero_chambre')->get()
            ->filter(fn (Chambre $chambre) => $chambre->estActivePourAttribution())
            ->map(fn (Chambre $chambre) => [
                'id' => (string) $chambre->getKey(),
                'numero' => $chambre->numero_chambre,
                'lieu' => collect([$chambre->batiment?->name, $chambre->cite?->name])->filter()->implode(' · '),
                'cite_id' => (string) $chambre->cite_id,
                'type' => $chambre->typeChambre?->name ? ucfirst($chambre->typeChambre->name) : null,
                'pmr' => (bool) $chambre->pmr,
                'sexe' => $regles->sexeRequis($chambre),
                'sexeOccupants' => $chambre->assignations->isEmpty() ? null : $regles->sexeOccupants($chambre->assignations),
                'lits' => array_values(array_map('intval', $lits->disponibles($chambre, $chambre->assignations))),
            ])
            ->filter(fn (array $chambre) => $chambre['lits'] !== [])
            ->values()->all();
    }

    /** Résidents qui occupent une chambre, pour une décision directe du service. */
    private function residents(): array
    {
        $regles = app(AttributionRules::class);

        return AssignationChambre::query()->actives()
            ->with(['etudiant.genre', 'chambre.batiment', 'chambre.cite', 'lit'])
            ->get()
            ->filter(fn (AssignationChambre $a) => $a->etudiant && $a->chambre)
            ->sortBy(fn (AssignationChambre $a) => $a->etudiant->name)
            ->map(fn (AssignationChambre $a) => [
                'id' => (string) $a->etudiant_id,
                'nom' => $a->etudiant->name,
                'matricule' => $a->etudiant->matricule,
                'sexe' => $regles->sexeEtudiant($a->etudiant),
                'pmr' => (bool) $a->etudiant->pmr_confirme,
                'chambre_id' => (string) $a->chambre_id,
                'chambre' => $this->service->libelleChambre($a->chambre),
                'lit' => $a->lit?->numero,
            ])->values()->all();
    }
}
