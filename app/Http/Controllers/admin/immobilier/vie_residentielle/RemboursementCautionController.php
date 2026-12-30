<?php

namespace App\Http\Controllers\admin\immobilier\vie_residentielle;

use App\Http\Controllers\Controller;
use App\Http\Services\CautionResident;
use App\Http\Services\RemboursementCautionService;
use App\Models\Chambre;
use App\Models\Cite;
use App\Models\Etudiant;
use App\Models\Paiement;
use App\Models\RemboursementCaution;
use App\Services\AdminAccess;
use App\Support\SimpleXlsx;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;

/**
 * Paiements › « Remboursement de caution » : suivi des cautions dues aux étudiants qui quittent la cité,
 * de l'état des lieux de sortie au versement. Trois onglets : étudiants ayant versé une caution, cautions remboursées,
 * demandes déposées par les étudiants (filtres, détail du dossier, validation, rejet, versement, reçu).
 */
class RemboursementCautionController extends Controller
{
    public function __construct(private RemboursementCautionService $remboursements) {}

    /** Onglets de la page : étudiants ayant versé une caution, cautions remboursées, demandes déposées par les étudiants. */
    public const ONGLETS = ['cautions', 'rembourses', 'demandes'];

    /** Onglet « Cautions encaissées » : la caution d'un étudiant est remboursée ou ne l'est pas (étapes du circuit : détail du dossier). */
    private const REMBOURSE = 'rembourse';

    private const NON_REMBOURSE = 'non_rembourse';

    private const SITUATIONS = [self::REMBOURSE => 'Remboursé', self::NON_REMBOURSE => 'Non remboursé'];

    /**
     * Statuts affichés et filtrés dans l'onglet « Demandes des étudiants » : étapes du circuit regroupées selon ce qu'il reste à faire.
     * Repris par le reporting « Loyers et paiements » (RemboursementReportingService).
     */
    public const GROUPES = [
        'en_attente' => ['label' => 'En attente', 'statuts' => [RemboursementCaution::DEMANDE, RemboursementCaution::A_CONFIRMER]],
        'a_valider' => ['label' => 'À valider', 'statuts' => [RemboursementCaution::A_VERIFIER]],
        'a_verser' => ['label' => 'À verser', 'statuts' => [RemboursementCaution::VALIDE]],
        'rembourse' => ['label' => 'Remboursé', 'statuts' => [RemboursementCaution::VERSE]],
        'clos' => ['label' => 'Clos sans remboursement', 'statuts' => [RemboursementCaution::REJETE, RemboursementCaution::SANS_OBJET, RemboursementCaution::REPORTE]],
    ];

    public function index(Request $request)
    {
        $this->remboursements->synchroniser();

        $onglet = in_array($request->query('onglet'), self::ONGLETS, true) ? (string) $request->query('onglet') : 'cautions';
        $statuts = $this->statutsOnglet($onglet);
        $filtres = $this->filtres($request, $onglet);
        $access = app(AdminAccess::class);
        $admin = $request->user('admin');
        $url = fn (string $route, mixed $parametres = []) => $access->allows($admin, $route) ? route($route, $parametres) : null;

        $etudiants = $onglet === 'cautions' ? $this->listeCautions($filtres, $url) : null;
        $remboursements = $onglet !== 'cautions' ? $this->listeDossiers($filtres, $url) : null;
        // Listes exportables : étudiants ayant versé une caution, cautions remboursées.
        $aExporter = match ($onglet) {
            'cautions' => $etudiants->total() > 0,
            'rembourses' => $remboursements->total() > 0,
            default => false,
        };

        return Inertia::render('Admin/Hebergement/Paiements/RemboursementsCaution', [
            'etudiants' => $etudiants,
            'remboursements' => $remboursements,
            'compteurs' => [
                'cautions' => $this->cautionsVersees()->distinct()->count('resident_id'),
                'rembourses' => RemboursementCaution::where('statut', RemboursementCaution::VERSE)->count(),
                'demandes' => RemboursementCaution::whereNotNull('date_demande')->count(),
            ],
            'kpis' => $this->kpis($onglet),
            'filters' => $filtres,
            'statuts' => collect($statuts)->map(fn ($label, $value) => ['value' => $value, 'label' => $label])->values(),
            'cites' => Cite::orderBy('name')->get(['id_cite', 'name'])->map(fn ($c) => ['id' => $c->id_cite, 'name' => $c->name])->values(),
            'urls' => ['index' => route('admin.hebergement.paiements.remboursements.index')],
            // Export de la liste de l'onglet ouvert avec les filtres en cours (null : rien à exporter).
            'exports' => $aExporter && $access->allows($admin, 'admin.hebergement.paiements.remboursements.export')
                ? collect(['excel', 'pdf'])->mapWithKeys(fn (string $format) => [$format => route(
                    'admin.hebergement.paiements.remboursements.export',
                    ['format' => $format, ...array_filter($onglet === 'cautions' ? Arr::except($filtres, 'onglet') : $filtres)],
                )])->all()
                : null,
        ]);
    }

    /**
     * Export de la liste « Étudiants ayant versé une caution », ou de celle des cautions remboursées avec
     * `onglet=rembourses` (toutes les pages, filtres de l'écran appliqués) : classeur Excel, ou PDF à imprimer
     * ouvert dans un nouvel onglet.
     */
    public function export(Request $request, string $format)
    {
        if ($request->query('onglet') === 'rembourses') {
            return $this->exportRembourses($request, $format);
        }

        $filtres = $this->filtres($request, 'cautions');
        $excel = $format === 'excel';
        $etudiants = $this->lignesCautions($this->requeteCautions($filtres)->get());
        $date = fn (?string $jour) => $jour ? Carbon::parse($jour)->format('d/m/Y') : '';
        // Excel : montants numériques ; PDF : montants mis en forme.
        $montant = fn (float $valeur) => $excel ? $valeur : formatSystemAmount($valeur);

        $entetes = ['N°', 'Matricule', 'Nom', 'Prénoms', 'Téléphone', 'Cité', 'Bâtiment', 'Chambre', 'Caution encaissée', 'Payée le', 'Statut du remboursement', 'N° de dossier', 'Montant remboursé'];
        $lignes = $etudiants->values()->map(fn (array $e, int $index) => [
            $index + 1,
            (string) $e['matricule'],
            (string) ($e['nom'] ?? $e['etudiant']),
            (string) $e['prenoms'],
            (string) $e['telephone'],
            (string) $e['residence'],
            (string) $e['batiment'],
            (string) $e['chambre'],
            $montant($e['caution']),
            $date($e['date_paiement']),
            $e['situation']['label'],
            (string) $e['dossier']?->reference,
            $e['situation']['code'] === self::REMBOURSE ? $montant((float) $e['dossier']->montant_verse) : '',
        ])->all();

        $fichier = 'cautions-encaissees-'.now()->format('Ymd');
        if ($excel) {
            return SimpleXlsx::download($fichier.'.xlsx', 'Cautions encaissées', $entetes, $lignes);
        }

        return Pdf::loadView('pdf.liste-provisoire', [
            'titre' => 'Étudiants ayant versé une caution',
            'precisions' => implode(' · ', array_filter([
                'Total encaissé : '.formatSystemAmount($etudiants->sum('caution')),
                $filtres['statut'] !== '' ? 'Statut du remboursement : '.$this->statutsOnglet('cautions')[$filtres['statut']] : null,
                $filtres['cite'] !== '' ? 'Cité : '.(Cite::find($filtres['cite'])?->name ?? '—') : null,
                $filtres['recherche'] !== '' ? 'Recherche « '.$filtres['recherche'].' »' : null,
            ])),
            'entetes' => $entetes,
            'lignes' => $lignes,
            'resume' => 'étudiant(s)',
            'vide' => 'Aucun étudiant dans cette liste.',
            'pied' => 'Cautions encaissées (paiements validés) et situation du remboursement de chaque étudiant.',
        ])->setPaper('a4', 'landscape')->stream($fichier.'.pdf');
    }

    /** Export de la liste « Cautions remboursées » (dossiers versés, les plus récents d'abord). */
    private function exportRembourses(Request $request, string $format)
    {
        $filtres = $this->filtres($request, 'rembourses');
        $excel = $format === 'excel';
        $dossiers = $this->requeteDossiers($filtres)->get();
        // Excel : montants numériques ; PDF : montants mis en forme.
        $montant = fn (?float $valeur) => $valeur === null ? '' : ($excel ? $valeur : formatSystemAmount($valeur));

        $entetes = ['N°', 'N° de dossier', 'Matricule', 'Nom', 'Prénoms', 'Téléphone', 'Cité', 'Bâtiment', 'Chambre', 'Montant remboursé', 'Mode de versement', 'Référence du versement', 'Versé le'];
        $lignes = $dossiers->values()->map(function (RemboursementCaution $r, int $index) use ($montant) {
            $etudiant = $r->etudiant;
            $chambre = $r->demandeSortie?->chambre;
            $nom = $etudiant?->nomPrenoms() ?? ['nom' => null, 'prenoms' => null];

            return [
                $index + 1,
                (string) $r->reference,
                (string) $etudiant?->matricule,
                (string) ($nom['nom'] ?? $etudiant?->name),
                (string) $nom['prenoms'],
                (string) $etudiant?->telephone1,
                (string) $chambre?->cite?->name,
                (string) $chambre?->batiment?->name,
                (string) $chambre?->numero_chambre,
                $montant($r->montant_verse !== null ? (float) $r->montant_verse : null),
                (string) (RemboursementCaution::MODES[$r->mode_reglement] ?? $r->mode_reglement),
                (string) $r->reference_versement,
                (string) $r->date_versement?->format('d/m/Y'),
            ];
        })->all();

        $fichier = 'cautions-remboursees-'.now()->format('Ymd');
        if ($excel) {
            return SimpleXlsx::download($fichier.'.xlsx', 'Cautions remboursées', $entetes, $lignes);
        }

        return Pdf::loadView('pdf.liste-provisoire', [
            'titre' => 'Cautions remboursées',
            'precisions' => implode(' · ', array_filter([
                'Total remboursé : '.formatSystemAmount((float) $dossiers->sum('montant_verse')),
                $filtres['cite'] !== '' ? 'Cité : '.(Cite::find($filtres['cite'])?->name ?? '—') : null,
                $filtres['recherche'] !== '' ? 'Recherche « '.$filtres['recherche'].' »' : null,
            ])),
            'entetes' => $entetes,
            'lignes' => $lignes,
            'resume' => 'remboursement(s)',
            'vide' => 'Aucune caution remboursée dans cette liste.',
            'pied' => 'Dossiers de remboursement de caution versés aux étudiants, les plus récents d’abord.',
        ])->setPaper('a4', 'landscape')->stream($fichier.'.pdf');
    }

    /** Filtres de l'écran et de l'export ; un statut inconnu dans l'onglet est ignoré. */
    private function filtres(Request $request, string $onglet): array
    {
        $statut = (string) $request->query('statut');

        return [
            'onglet' => $onglet,
            'statut' => array_key_exists($statut, $this->statutsOnglet($onglet)) ? $statut : '',
            'cite' => (string) $request->query('cite', ''),
            'recherche' => trim((string) $request->query('recherche', '')),
        ];
    }

    /** Statuts proposés dans le filtre de l'onglet (aucun pour les cautions remboursées, toutes au même statut). */
    private function statutsOnglet(string $onglet): array
    {
        return match ($onglet) {
            'cautions' => self::SITUATIONS,
            'demandes' => array_map(fn (array $groupe) => $groupe['label'], self::GROUPES),
            default => [],
        };
    }

    /** Paiements de caution encaissés (validés), quel que soit l'écran d'encaissement (CautionResident). */
    private function cautionsVersees(): \Illuminate\Database\Query\Builder
    {
        return app(\App\Services\AccesCitesAdministrateur::class)->table('paiements')
            ->where('type_paiement', CautionResident::TYPE)
            ->where('statut_paiement', 'valide')
            ->whereNull('deleted_at')
            ->whereNotNull('resident_id');
    }

    /**
     * Onglet « Cautions encaissées » : un étudiant par ligne (total de ses paiements de caution) et la situation
     * de son dernier dossier de remboursement.
     */
    private function listeCautions(array $filtres, \Closure $url): LengthAwarePaginator
    {
        $page = $this->requeteCautions($filtres)->paginate(15)->withQueryString();

        return $page->setCollection($this->lignesCautions($page->getCollection())
            ->map(fn (array $e) => [...$e, 'dossier' => $e['dossier'] ? $this->ligne($e['dossier'], $url) : null]));
    }

    /** Étudiants ayant versé une caution, filtrés : total, nombre et date du dernier paiement (liste et export). */
    private function requeteCautions(array $filtres): \Illuminate\Database\Query\Builder
    {
        return $this->cautionsVersees()
            ->when($filtres['cite'], fn ($q, $cite) => $q->where(fn ($q) => $q->where('cite_id', $cite)
                ->orWhereIn('chambre_id', Chambre::where('cite_id', $cite)->select('id_chambre'))))
            ->when($filtres['recherche'], fn ($q, $texte) => $q->where(fn ($q) => $q
                ->whereIn('resident_id', Etudiant::where(fn ($e) => $e->where('name', 'like', "%{$texte}%")->orWhere('matricule', 'like', "%{$texte}%"))->select('id_etudiant'))
                ->orWhereIn('resident_id', RemboursementCaution::where('reference', 'like', "%{$texte}%")->select('etudiant_id'))))
            ->when($filtres['statut'] === self::REMBOURSE, fn ($q) => $q->whereIn('resident_id', $this->etudiantsRembourses()))
            ->when($filtres['statut'] === self::NON_REMBOURSE, fn ($q) => $q->whereNotIn('resident_id', $this->etudiantsRembourses()))
            ->groupBy('resident_id')
            ->selectRaw('resident_id, SUM(montant) as total, COUNT(*) as nombre, MAX(COALESCE(date_paiement, created_at)) as dernier_paiement')
            ->orderByDesc('dernier_paiement')
            ->orderBy('resident_id');
    }

    /**
     * Étudiants dont la caution est remboursée : dernier dossier versé, sans nouvelle caution payée depuis
     * (réadmission après remboursement : le CROU détient de nouveau une caution).
     */
    private function etudiantsRembourses(): \Illuminate\Database\Query\Builder
    {
        return app(\App\Services\AccesCitesAdministrateur::class)->table('remboursements_caution', 'dossier')
            ->where('dossier.statut', RemboursementCaution::VERSE)
            ->whereNotExists(fn ($q) => $q->from('remboursements_caution as suivant')
                ->whereColumn('suivant.etudiant_id', 'dossier.etudiant_id')
                ->where(fn ($q) => $q->whereColumn('suivant.created_at', '>', 'dossier.created_at')
                    ->orWhere(fn ($q) => $q->whereColumn('suivant.created_at', 'dossier.created_at')
                        ->whereColumn('suivant.id_remboursement', '>', 'dossier.id_remboursement'))))
            ->whereNotExists(fn ($q) => $q->from('paiements as nouvelle')
                ->whereColumn('nouvelle.resident_id', 'dossier.etudiant_id')
                ->where('nouvelle.type_paiement', CautionResident::TYPE)
                ->where('nouvelle.statut_paiement', 'valide')
                ->whereNull('nouvelle.deleted_at')
                ->whereRaw('COALESCE(nouvelle.date_paiement, nouvelle.created_at) > dossier.date_versement'))
            ->select('dossier.etudiant_id');
    }

    /**
     * Lignes de la liste : étudiant, logement, caution et dernier dossier de remboursement (modèle, ou null).
     *
     * @param  Collection<int, object>  $groupes  résultat de requeteCautions()
     * @return Collection<int, array<string, mixed>>
     */
    private function lignesCautions(Collection $groupes): Collection
    {
        $ids = $groupes->pluck('resident_id')->all();
        $etudiants = Etudiant::whereIn('id_etudiant', $ids)->get()->keyBy('id_etudiant');
        // Logement du dernier paiement de caution, à défaut de celui quitté (dossier de remboursement).
        $paiements = Paiement::with(['chambre.cite', 'chambre.batiment', 'cite'])
            ->whereIn('resident_id', $ids)->where('type_paiement', CautionResident::TYPE)->where('statut_paiement', 'valide')
            ->orderByDesc('date_paiement')->orderByDesc('created_at')
            ->get()->unique('resident_id')->keyBy('resident_id');
        $dossiers = RemboursementCaution::with(['etudiant', 'decompte', 'demandeSortie.chambre.cite', 'demandeSortie.chambre.batiment'])
            ->whereIn('etudiant_id', $ids)->latest()->latest('id_remboursement')->get()->unique('etudiant_id')->keyBy('etudiant_id');

        $rembourses = $this->etudiantsRembourses()->whereIn('dossier.etudiant_id', $ids)->pluck('etudiant_id')->flip();

        return $groupes->map(function ($ligne) use ($etudiants, $paiements, $dossiers, $rembourses) {
            $situation = $rembourses->has($ligne->resident_id) ? self::REMBOURSE : self::NON_REMBOURSE;
            $etudiant = $etudiants->get($ligne->resident_id);
            $dossier = $dossiers->get($ligne->resident_id);
            $chambre = $dossier?->demandeSortie?->chambre ?? $paiements->get($ligne->resident_id)?->chambre;

            return [
                'id' => (string) $ligne->resident_id,
                'etudiant' => $etudiant?->name,
                ...($etudiant?->nomPrenoms() ?? ['nom' => null, 'prenoms' => null]),
                'matricule' => $etudiant?->matricule,
                'telephone' => $etudiant?->telephone1,
                'residence' => $chambre?->cite?->name ?? $paiements->get($ligne->resident_id)?->cite?->name,
                'batiment' => $chambre?->batiment?->name,
                'chambre' => $chambre?->numero_chambre,
                'caution' => round((float) $ligne->total, 2),
                'nombre_paiements' => (int) $ligne->nombre,
                'date_paiement' => $ligne->dernier_paiement ? Carbon::parse($ligne->dernier_paiement)->format('Y-m-d') : null,
                'situation' => ['code' => $situation, 'label' => self::SITUATIONS[$situation]],
                'dossier' => $dossier,
            ];
        });
    }

    /**
     * Onglets « Cautions remboursées » (dossiers versés, les plus récents d'abord) et « Demandes des étudiants »
     * (dossiers où l'étudiant a déposé sa demande ou ses coordonnées de versement, dossiers à traiter d'abord).
     */
    private function listeDossiers(array $filtres, \Closure $url): LengthAwarePaginator
    {
        return $this->requeteDossiers($filtres)
            ->paginate(15)->withQueryString()
            ->through(fn (RemboursementCaution $r) => $this->ligne($r, $url));
    }

    /** Dossiers de l'onglet « Cautions remboursées » ou « Demandes des étudiants », filtrés et triés (liste et export). */
    private function requeteDossiers(array $filtres): \Illuminate\Database\Eloquent\Builder
    {
        $rembourses = $filtres['onglet'] === 'rembourses';

        return RemboursementCaution::query()
            ->with(['etudiant', 'decompte', 'demandeSortie.chambre.cite', 'demandeSortie.chambre.batiment'])
            ->when($rembourses, fn ($q) => $q->where('statut', RemboursementCaution::VERSE), fn ($q) => $q->whereNotNull('date_demande'))
            ->when(! $rembourses && $filtres['statut'], fn ($q) => $q->whereIn('statut', self::GROUPES[$filtres['statut']]['statuts']))
            ->when($filtres['cite'], fn ($q, $cite) => $q->whereHas('demandeSortie.chambre', fn ($c) => $c->where('cite_id', $cite)))
            ->when($filtres['recherche'], fn ($q, $texte) => $q->where(fn ($q) => $q
                ->where('reference', 'like', "%{$texte}%")
                ->orWhereHas('etudiant', fn ($e) => $e->where('name', 'like', "%{$texte}%")->orWhere('matricule', 'like', "%{$texte}%"))))
            ->when(
                $rembourses,
                fn ($q) => $q->latest('date_versement'),
                fn ($q) => $q->orderByRaw("CASE statut WHEN 'a_verifier' THEN 0 WHEN 'valide' THEN 1 WHEN 'a_confirmer' THEN 2 WHEN 'demande' THEN 3 ELSE 4 END")->latest('date_demande'),
            );
    }

    public function valider(Request $request, string $id): RedirectResponse
    {
        $data = $request->validate(['commentaire' => 'nullable|string|max:1000']);
        $this->remboursements->valider(RemboursementCaution::findOrFail($id), $this->auteur($request), $this->auteurId($request), $data['commentaire'] ?? null);

        return back()->with('success', 'Le remboursement est validé : l’étudiant doit maintenant le valider depuis son espace avant le versement.');
    }

    /** Correction des retenues du décompte (contestation, loyer déjà payé…), justification obligatoire ; l'étudiant répond ensuite au nouveau montant. */
    public function corriger(Request $request, string $id): RedirectResponse
    {
        $data = $request->validate([
            'degradations' => 'nullable|array',
            'degradations.*' => 'required|numeric|min:0',
            'loyers' => 'nullable|array',
            'loyers.*' => 'required|numeric|min:0',
            'justification' => 'required|string|max:1000',
        ], [
            'degradations.*' => 'Indiquez un montant positif ou nul pour chaque retenue.',
            'loyers.*' => 'Indiquez un montant positif ou nul pour chaque retenue.',
            'justification.required' => 'Justifiez la correction : elle est conservée dans l’historique du dossier.',
            'justification.max' => 'La justification ne peut pas dépasser 1 000 caractères.',
        ]);
        $dossier = $this->remboursements->corriger(RemboursementCaution::findOrFail($id), Arr::only($data, ['degradations', 'loyers']), $data['justification'], $this->auteur($request), $this->auteurId($request));

        return back()->with('success', $dossier->statut === RemboursementCaution::SANS_OBJET
            ? 'Les retenues sont corrigées : elles couvrent toute la caution, aucun montant n’est à rembourser.'
            : 'Les retenues sont corrigées : l’étudiant doit maintenant valider ou refuser le nouveau montant depuis son espace.');
    }

    public function rejeter(Request $request, string $id): RedirectResponse
    {
        $data = $request->validate(
            ['motif_rejet' => 'required|string|max:1000'],
            ['motif_rejet.required' => 'Indiquez le motif du rejet : il est communiqué à l’étudiant.'],
        );
        $this->remboursements->rejeter(RemboursementCaution::findOrFail($id), $this->auteur($request), $this->auteurId($request), $data['motif_rejet']);

        return back()->with('success', 'La demande de remboursement est rejetée.');
    }

    public function verser(Request $request, string $id): RedirectResponse
    {
        // Versement toujours en espèces (RemboursementCaution::MODE_VERSEMENT) : seuls le n° de bordereau et la date sont saisis.
        $data = $request->validate([
            'reference_versement' => 'nullable|string|max:100',
            'date_versement' => 'required|date|before_or_equal:today',
        ], [
            'date_versement.required' => 'Indiquez la date du versement.',
            'date_versement.before_or_equal' => 'La date du versement ne peut pas être dans le futur.',
        ]);
        $this->remboursements->verser(RemboursementCaution::findOrFail($id), $data, $this->auteur($request));

        return back()->with('success', 'Le versement de la caution est enregistré et le compte de l’étudiant est suspendu. Remettez-lui son reçu.');
    }

    public function recu(string $id)
    {
        return $this->remboursements->recu(RemboursementCaution::toutesCitesAutorisees()->findOrFail($id), false);
    }

    private function auteur(Request $request): ?string
    {
        return $request->user('admin')?->name ?? 'Administration';
    }

    private function auteurId(Request $request): ?string
    {
        return getInfoAdmin()->users->id_user ?? ($request->user('admin')?->getKey() !== null ? (string) $request->user('admin')->getKey() : null);
    }

    /** Indicateurs propres à l'onglet ouvert (cartes KPI en tête de page). */
    private function kpis(string $onglet): array
    {
        return match ($onglet) {
            'rembourses' => $this->kpisRembourses(),
            'demandes' => $this->kpisDemandes(),
            default => $this->kpisCautions(),
        };
    }

    /**
     * Onglet « Cautions encaissées » : montant encaissé, étudiants sans dossier de remboursement, remboursements en cours
     * et cautions déjà remboursées (en nombre d'étudiants, comme la liste).
     *
     * @return array{encaisse: float, etudiants: int, sans_dossier: int, en_cours: int, montant_du: float, rembourses: int, verse: float}
     */
    private function kpisCautions(): array
    {
        $residents = $this->cautionsVersees()->select('resident_id');
        $ouverts = RemboursementCaution::with('decompte')->whereIn('etudiant_id', $residents)
            ->whereIn('statut', [RemboursementCaution::DEMANDE, ...RemboursementCaution::OUVERTS])->get();
        $verses = RemboursementCaution::whereIn('etudiant_id', $residents)->where('statut', RemboursementCaution::VERSE);

        return [
            'encaisse' => round((float) $this->cautionsVersees()->sum('montant'), 2),
            'etudiants' => $this->cautionsVersees()->distinct()->count('resident_id'),
            'sans_dossier' => $this->cautionsVersees()->whereNotIn('resident_id', RemboursementCaution::select('etudiant_id'))->distinct()->count('resident_id'),
            'en_cours' => $ouverts->unique('etudiant_id')->count(),
            'montant_du' => round($ouverts->sum(fn ($r) => (float) ($r->montantDu() ?? 0)), 2),
            'rembourses' => $this->cautionsVersees()->whereIn('resident_id', $this->etudiantsRembourses())->distinct()->count('resident_id'),
            'verse' => round((float) $verses->sum('montant_verse'), 2),
        ];
    }

    /**
     * Onglet « Cautions remboursées » : montant versé (total et mois en cours), retenues déduites des cautions
     * et délai moyen entre le calcul du montant et le versement.
     *
     * @return array{verse: float, nombre: int, verse_mois: float, nombre_mois: int, retenues: float, cautions: float, delai_moyen: float|null}
     */
    private function kpisRembourses(): array
    {
        $verses = RemboursementCaution::with('decompte')->where('statut', RemboursementCaution::VERSE)->get();
        $mois = $verses->filter(fn ($r) => $r->date_versement?->isSameMonth(now()));
        $delais = $verses->filter(fn ($r) => $r->date_calcul && $r->date_versement)
            ->map(fn ($r) => $r->date_calcul->diffInDays($r->date_versement));

        return [
            'verse' => round((float) $verses->sum('montant_verse'), 2),
            'nombre' => $verses->count(),
            'verse_mois' => round((float) $mois->sum('montant_verse'), 2),
            'nombre_mois' => $mois->count(),
            'retenues' => round($verses->sum(fn ($r) => (float) ($r->decompte?->impute_caution ?? 0)), 2),
            'cautions' => round($verses->sum(fn ($r) => (float) ($r->decompte?->caution_disponible ?? 0)), 2),
            'delai_moyen' => $delais->isNotEmpty() ? round((float) $delais->avg(), 1) : null,
        ];
    }

    /**
     * Onglet « Demandes des étudiants » (dossiers où l'étudiant a déposé sa demande) : dossiers en attente de
     * l'état des lieux, à vérifier, en attente de l'étudiant, à verser et montant restant dû.
     *
     * @return array{en_attente_edl: int, a_traiter: int, a_confirmer: int, a_verser: int, montant_du: float}
     */
    private function kpisDemandes(): array
    {
        $demandes = RemboursementCaution::whereNotNull('date_demande');
        $ouverts = (clone $demandes)->with('decompte')->whereIn('statut', RemboursementCaution::OUVERTS)->get();

        return [
            'en_attente_edl' => (clone $demandes)->where('statut', RemboursementCaution::DEMANDE)->count(),
            'a_traiter' => $ouverts->where('statut', RemboursementCaution::A_VERIFIER)->count(),
            'a_confirmer' => $ouverts->where('statut', RemboursementCaution::A_CONFIRMER)->count(),
            'a_verser' => $ouverts->where('statut', RemboursementCaution::VALIDE)->count(),
            'montant_du' => round($ouverts->sum(fn ($r) => (float) ($r->montantDu() ?? 0)), 2),
        ];
    }

    /**
     * Statut affiché d'un dossier ; l'étape exacte n'est précisée que si le groupe en réunit plusieurs.
     *
     * @return array{code: string, label: string, precision: string|null}
     */
    private function groupe(RemboursementCaution $r): array
    {
        $refuse = $r->statut === RemboursementCaution::A_VERIFIER && $r->refusEtudiant() ? 'Montant refusé par l’étudiant' : null;
        foreach (self::GROUPES as $code => $groupe) {
            if (in_array($r->statut, $groupe['statuts'], true)) {
                return ['code' => $code, 'label' => $groupe['label'], 'precision' => $refuse ?? (count($groupe['statuts']) > 1 ? $r->statut_label : null)];
            }
        }

        return ['code' => $r->statut, 'label' => $r->statut_label, 'precision' => null];
    }

    private function ligne(RemboursementCaution $r, \Closure $url): array
    {
        $etudiant = $r->etudiant;
        $chambre = $r->demandeSortie?->chambre;

        return [
            'id' => $r->id_remboursement,
            'reference' => $r->reference,
            'etudiant' => $etudiant?->name,
            ...($etudiant?->nomPrenoms() ?? ['nom' => null, 'prenoms' => null]),
            'matricule' => $etudiant?->matricule,
            'telephone' => $etudiant?->telephone1,
            'residence' => $chambre?->cite?->name,
            'batiment' => $chambre?->batiment?->name,
            'chambre' => $chambre?->numero_chambre,
            'origine' => $r->origine,
            'statut' => $r->statut,
            'groupe' => $this->groupe($r),
            'date_sortie' => $r->demandeSortie?->date_sortie_prevue?->format('Y-m-d'),
            'date_demande' => ($r->date_demande ?? $r->created_at)?->format('Y-m-d H:i'),
            'montant' => $r->montantDu(),
            'montant_verse' => $r->montant_verse !== null ? (float) $r->montant_verse : null,
            'calcul' => $this->remboursements->calcul($r),
            // Lignes modifiables par « Corriger les retenues ».
            'retenues' => $this->remboursements->corrigeable($r) ? $this->remboursements->retenues($r->decompte) : [],
            // Remarques de l'étudiant (le versement se fait en espèces : aucune coordonnée n'est demandée).
            'observations' => $r->observations,
            'versement' => $r->statut === RemboursementCaution::VERSE ? [
                'mode' => RemboursementCaution::MODES[$r->mode_reglement] ?? $r->mode_reglement,
                'reference' => $r->reference_versement,
                'date' => $r->date_versement?->format('Y-m-d H:i'),
            ] : null,
            'motif_rejet' => $r->motif_rejet,
            // Montant refusé par l'étudiant : motif, et réponse du service une fois le montant de nouveau validé.
            'refus' => $r->refusEtudiant(),
            'etapes' => $this->remboursements->etapes($r),
            'historique' => collect($r->historique ?? [])->reverse()->values()->map(fn ($e, $i) => [
                'id' => (string) $i,
                'etape' => $e['etape'] ?? '',
                'date' => $e['date'] ?? null,
                'auteur' => $e['auteur'] ?? null,
                'commentaire' => $e['commentaire'] ?? null,
                'correction' => ($e['etape'] ?? null) === 'correction' ? $this->remboursements->detailCorrection($e['commentaire'] ?? null) : null,
            ])->all(),
            'urls' => [
                'valider' => $r->statut === RemboursementCaution::A_VERIFIER ? $url('admin.hebergement.paiements.remboursements.valider', $r->getKey()) : null,
                'corriger' => $this->remboursements->corrigeable($r) ? $url('admin.hebergement.paiements.remboursements.corriger', $r->getKey()) : null,
                'rejeter' => in_array($r->statut, [RemboursementCaution::DEMANDE, ...RemboursementCaution::OUVERTS], true)
                    ? $url('admin.hebergement.paiements.remboursements.rejeter', $r->getKey()) : null,
                'verser' => $r->statut === RemboursementCaution::VALIDE ? $url('admin.hebergement.paiements.remboursements.verser', $r->getKey()) : null,
                'recu' => $r->statut === RemboursementCaution::VERSE ? $url('admin.hebergement.paiements.remboursements.recu', $r->getKey()) : null,
                'decompte' => $r->decompte_id ? $url('admin.hebergement.depart_etat_des_lieux.settlement.pdf', $r->demande_sortie_id) : null,
            ],
        ];
    }
}
