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
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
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

    /** Situation d'un étudiant dont la caution n'a encore fait l'objet d'aucun dossier de remboursement. */
    private const SANS_DOSSIER = 'sans_dossier';

    public function index(Request $request)
    {
        $this->remboursements->synchroniser();

        $onglet = in_array($request->query('onglet'), self::ONGLETS, true) ? (string) $request->query('onglet') : 'cautions';
        $statuts = $this->statutsOnglet($onglet);
        $filtres = [
            'onglet' => $onglet,
            'statut' => array_key_exists((string) $request->query('statut'), $statuts) ? (string) $request->query('statut') : '',
            'cite' => (string) $request->query('cite', ''),
            'recherche' => trim((string) $request->query('recherche', '')),
        ];
        $access = app(AdminAccess::class);
        $admin = $request->user('admin');
        $url = fn (string $route, mixed $parametres = []) => $access->allows($admin, $route) ? route($route, $parametres) : null;

        return Inertia::render('Admin/Hebergement/Paiements/RemboursementsCaution', [
            'etudiants' => $onglet === 'cautions' ? $this->listeCautions($filtres, $url) : null,
            'remboursements' => $onglet !== 'cautions' ? $this->listeDossiers($filtres, $url) : null,
            'compteurs' => [
                'cautions' => $this->cautionsVersees()->distinct()->count('resident_id'),
                'rembourses' => RemboursementCaution::where('statut', RemboursementCaution::VERSE)->count(),
                'demandes' => RemboursementCaution::whereNotNull('date_demande')->count(),
            ],
            'kpis' => $this->kpis($onglet),
            'filters' => $filtres,
            'statuts' => collect($statuts)->map(fn ($label, $value) => ['value' => $value, 'label' => $label])->values(),
            'modes' => collect(RemboursementCaution::MODES)->map(fn ($label, $value) => ['value' => $value, 'label' => $label])->values(),
            'cites' => Cite::orderBy('name')->get(['id_cite', 'name'])->map(fn ($c) => ['id' => $c->id_cite, 'name' => $c->name])->values(),
            'delaiJours' => $this->remboursements->delaiJours(),
            'urls' => [
                'index' => route('admin.hebergement.paiements.remboursements.index'),
                'paiements' => $url('admin.hebergement.paiements.index'),
            ],
        ]);
    }

    /** Statuts proposés dans le filtre de l'onglet (aucun pour les cautions remboursées, toutes au même statut). */
    private function statutsOnglet(string $onglet): array
    {
        return match ($onglet) {
            'cautions' => [self::SANS_DOSSIER => 'Aucun dossier de remboursement'] + RemboursementCaution::STATUTS,
            'demandes' => RemboursementCaution::STATUTS,
            default => [],
        };
    }

    /** Paiements de caution encaissés (validés), quel que soit l'écran d'encaissement (CautionResident). */
    private function cautionsVersees(): \Illuminate\Database\Query\Builder
    {
        return DB::table('paiements')
            ->where('type_paiement', CautionResident::TYPE)
            ->where('statut_paiement', 'valide')
            ->whereNull('deleted_at')
            ->whereNotNull('resident_id');
    }

    /**
     * Onglet « Cautions versées » : un étudiant par ligne (total de ses paiements de caution) et la situation
     * de son dernier dossier de remboursement.
     */
    private function listeCautions(array $filtres, \Closure $url): LengthAwarePaginator
    {
        $page = $this->cautionsVersees()
            ->when($filtres['cite'], fn ($q, $cite) => $q->where(fn ($q) => $q->where('cite_id', $cite)
                ->orWhereIn('chambre_id', Chambre::where('cite_id', $cite)->select('id_chambre'))))
            ->when($filtres['recherche'], fn ($q, $texte) => $q->where(fn ($q) => $q
                ->whereIn('resident_id', Etudiant::where(fn ($e) => $e->where('name', 'like', "%{$texte}%")->orWhere('matricule', 'like', "%{$texte}%"))->select('id_etudiant'))
                ->orWhereIn('resident_id', RemboursementCaution::where('reference', 'like', "%{$texte}%")->select('etudiant_id'))))
            ->when($filtres['statut'] === self::SANS_DOSSIER, fn ($q) => $q->whereNotIn('resident_id', RemboursementCaution::select('etudiant_id')))
            ->when($filtres['statut'] && $filtres['statut'] !== self::SANS_DOSSIER, fn ($q) => $q->whereIn('resident_id', RemboursementCaution::where('statut', $filtres['statut'])->select('etudiant_id')))
            ->groupBy('resident_id')
            ->selectRaw('resident_id, SUM(montant) as total, COUNT(*) as nombre, MAX(COALESCE(date_paiement, created_at)) as dernier_paiement')
            ->orderByDesc('dernier_paiement')
            ->paginate(15)->withQueryString();

        $ids = $page->getCollection()->pluck('resident_id')->all();
        $etudiants = Etudiant::whereIn('id_etudiant', $ids)->get()->keyBy('id_etudiant');
        // Logement du dernier paiement de caution, à défaut de celui quitté (dossier de remboursement).
        $paiements = Paiement::with(['chambre.cite', 'chambre.batiment', 'cite'])
            ->whereIn('resident_id', $ids)->where('type_paiement', CautionResident::TYPE)->where('statut_paiement', 'valide')
            ->orderByDesc('date_paiement')->orderByDesc('created_at')
            ->get()->unique('resident_id')->keyBy('resident_id');
        $dossiers = RemboursementCaution::with(['etudiant', 'decompte', 'demandeSortie.chambre.cite', 'demandeSortie.chambre.batiment'])
            ->whereIn('etudiant_id', $ids)->latest()->get()->unique('etudiant_id')->keyBy('etudiant_id');

        return $page->through(function ($ligne) use ($etudiants, $paiements, $dossiers, $url) {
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
                'date_paiement' => $ligne->dernier_paiement ? \Illuminate\Support\Carbon::parse($ligne->dernier_paiement)->format('Y-m-d') : null,
                'situation' => $dossier ? ['code' => $dossier->statut, 'label' => $dossier->statut_label] : ['code' => self::SANS_DOSSIER, 'label' => 'Aucun dossier'],
                'dossier' => $dossier ? $this->ligne($dossier, $url) : null,
            ];
        });
    }

    /**
     * Onglets « Cautions remboursées » (dossiers versés, les plus récents d'abord) et « Demandes des étudiants »
     * (dossiers où l'étudiant a déposé sa demande ou ses coordonnées de versement, dossiers à traiter d'abord).
     */
    private function listeDossiers(array $filtres, \Closure $url): LengthAwarePaginator
    {
        $rembourses = $filtres['onglet'] === 'rembourses';

        return RemboursementCaution::query()
            ->with(['etudiant', 'decompte', 'demandeSortie.chambre.cite', 'demandeSortie.chambre.batiment'])
            ->when($rembourses, fn ($q) => $q->where('statut', RemboursementCaution::VERSE), fn ($q) => $q->whereNotNull('date_demande'))
            ->when(! $rembourses && $filtres['statut'], fn ($q) => $q->where('statut', $filtres['statut']))
            ->when($filtres['cite'], fn ($q, $cite) => $q->whereHas('demandeSortie.chambre', fn ($c) => $c->where('cite_id', $cite)))
            ->when($filtres['recherche'], fn ($q, $texte) => $q->where(fn ($q) => $q
                ->where('reference', 'like', "%{$texte}%")
                ->orWhereHas('etudiant', fn ($e) => $e->where('name', 'like', "%{$texte}%")->orWhere('matricule', 'like', "%{$texte}%"))))
            ->when(
                $rembourses,
                fn ($q) => $q->latest('date_versement'),
                fn ($q) => $q->orderByRaw("CASE statut WHEN 'a_verifier' THEN 0 WHEN 'valide' THEN 1 WHEN 'demande' THEN 2 ELSE 3 END")->latest('date_demande'),
            )
            ->paginate(15)->withQueryString()
            ->through(fn (RemboursementCaution $r) => $this->ligne($r, $url));
    }

    public function valider(Request $request, string $id): RedirectResponse
    {
        $data = $request->validate(['commentaire' => 'nullable|string|max:1000']);
        $this->remboursements->valider(RemboursementCaution::findOrFail($id), $this->auteur($request), $this->auteurId($request), $data['commentaire'] ?? null);

        return back()->with('success', 'Le remboursement est validé : le versement peut être effectué.');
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
        $data = $request->validate([
            'mode_reglement' => 'required|in:'.implode(',', array_keys(RemboursementCaution::MODES)),
            'reference_versement' => 'nullable|required_unless:mode_reglement,especes|string|max:100',
            'date_versement' => 'required|date|before_or_equal:today',
        ], [
            'mode_reglement.required' => 'Choisissez le mode de versement.',
            'reference_versement.required_unless' => 'Indiquez la référence de la transaction ou du virement.',
            'date_versement.required' => 'Indiquez la date du versement.',
            'date_versement.before_or_equal' => 'La date du versement ne peut pas être dans le futur.',
        ]);
        $this->remboursements->verser(RemboursementCaution::findOrFail($id), $data, $this->auteur($request));

        return back()->with('success', 'Le versement de la caution est enregistré. Le reçu est disponible pour l’étudiant.');
    }

    public function recu(string $id)
    {
        return $this->remboursements->recu(RemboursementCaution::findOrFail($id), false);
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
     * Onglet « Cautions versées » : montant encaissé, étudiants sans dossier de remboursement, remboursements en cours
     * et cautions déjà remboursées (en nombre d'étudiants, comme la liste).
     *
     * @return array{encaisse: float, etudiants: int, sans_dossier: int, en_cours: int, montant_du: float, rembourses: int, verse: float}
     */
    private function kpisCautions(): array
    {
        $residents = $this->cautionsVersees()->select('resident_id');
        $ouverts = RemboursementCaution::with('decompte')->whereIn('etudiant_id', $residents)
            ->whereIn('statut', [RemboursementCaution::DEMANDE, RemboursementCaution::A_VERIFIER, RemboursementCaution::VALIDE])->get();
        $verses = RemboursementCaution::whereIn('etudiant_id', $residents)->where('statut', RemboursementCaution::VERSE);

        return [
            'encaisse' => round((float) $this->cautionsVersees()->sum('montant'), 2),
            'etudiants' => $this->cautionsVersees()->distinct()->count('resident_id'),
            'sans_dossier' => $this->cautionsVersees()->whereNotIn('resident_id', RemboursementCaution::select('etudiant_id'))->distinct()->count('resident_id'),
            'en_cours' => $ouverts->unique('etudiant_id')->count(),
            'montant_du' => round($ouverts->sum(fn ($r) => (float) ($r->montantDu() ?? 0)), 2),
            'rembourses' => (clone $verses)->distinct()->count('etudiant_id'),
            'verse' => round((float) $verses->sum('montant_verse'), 2),
        ];
    }

    /**
     * Onglet « Cautions remboursées » : montant versé (total et mois en cours), retenues déduites des cautions
     * et délai moyen entre le calcul du montant et le versement.
     *
     * @return array{verse: float, nombre: int, verse_mois: float, nombre_mois: int, retenues: float, cautions: float, delai_moyen: float|null, hors_delai: int}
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
            'hors_delai' => $delais->filter(fn ($jours) => $jours > $this->remboursements->delaiJours())->count(),
        ];
    }

    /**
     * Onglet « Demandes des étudiants » (dossiers où l'étudiant a déposé sa demande) : dossiers en attente de
     * l'état des lieux, à vérifier, à verser, montant restant dû et demandes hors délai.
     *
     * @return array{en_attente_edl: int, a_traiter: int, a_verser: int, en_retard: int, montant_du: float}
     */
    private function kpisDemandes(): array
    {
        $demandes = RemboursementCaution::whereNotNull('date_demande');
        $ouverts = (clone $demandes)->with('decompte')->whereIn('statut', [RemboursementCaution::A_VERIFIER, RemboursementCaution::VALIDE])->get();

        return [
            'en_attente_edl' => (clone $demandes)->where('statut', RemboursementCaution::DEMANDE)->count(),
            'a_traiter' => $ouverts->where('statut', RemboursementCaution::A_VERIFIER)->count(),
            'a_verser' => $ouverts->where('statut', RemboursementCaution::VALIDE)->count(),
            'en_retard' => $ouverts->filter(fn ($r) => $this->remboursements->echeance($r)?->isPast())->count(),
            'montant_du' => round($ouverts->sum(fn ($r) => (float) ($r->montantDu() ?? 0)), 2),
        ];
    }

    private function ligne(RemboursementCaution $r, \Closure $url): array
    {
        $etudiant = $r->etudiant;
        $chambre = $r->demandeSortie?->chambre;
        $echeance = $this->remboursements->echeance($r);
        $ouvert = in_array($r->statut, [RemboursementCaution::A_VERIFIER, RemboursementCaution::VALIDE], true);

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
            'statut_label' => $r->statut_label,
            'date_sortie' => $r->demandeSortie?->date_sortie_prevue?->format('Y-m-d'),
            'date_demande' => ($r->date_demande ?? $r->created_at)?->format('Y-m-d H:i'),
            'echeance' => $echeance?->format('Y-m-d'),
            'en_retard' => $ouvert && $echeance?->isPast(),
            'montant' => $r->montantDu(),
            'montant_verse' => $r->montant_verse !== null ? (float) $r->montant_verse : null,
            'calcul' => $this->remboursements->calcul($r),
            'coordonnees' => [
                'mode' => $r->mode_versement,
                'mode_label' => RemboursementCaution::MODES[$r->mode_versement] ?? null,
                'telephone' => $r->telephone_versement,
                'titulaire' => $r->titulaire,
                'banque' => $r->banque,
                'rib' => $r->rib,
                'observations' => $r->observations,
            ],
            'versement' => $r->statut === RemboursementCaution::VERSE ? [
                'mode' => RemboursementCaution::MODES[$r->mode_reglement] ?? $r->mode_reglement,
                'reference' => $r->reference_versement,
                'date' => $r->date_versement?->format('Y-m-d H:i'),
            ] : null,
            'motif_rejet' => $r->motif_rejet,
            'etapes' => $this->remboursements->etapes($r),
            'historique' => collect($r->historique ?? [])->reverse()->values()->map(fn ($e, $i) => [
                'id' => (string) $i,
                'etape' => $e['etape'] ?? '',
                'date' => $e['date'] ?? null,
                'auteur' => $e['auteur'] ?? null,
                'commentaire' => $e['commentaire'] ?? null,
            ])->all(),
            'urls' => [
                'valider' => $r->statut === RemboursementCaution::A_VERIFIER ? $url('admin.hebergement.paiements.remboursements.valider', $r->getKey()) : null,
                'rejeter' => in_array($r->statut, [RemboursementCaution::DEMANDE, RemboursementCaution::A_VERIFIER, RemboursementCaution::VALIDE], true)
                    ? $url('admin.hebergement.paiements.remboursements.rejeter', $r->getKey()) : null,
                'verser' => $r->statut === RemboursementCaution::VALIDE ? $url('admin.hebergement.paiements.remboursements.verser', $r->getKey()) : null,
                'recu' => $r->statut === RemboursementCaution::VERSE ? $url('admin.hebergement.paiements.remboursements.recu', $r->getKey()) : null,
                'decompte' => $r->decompte_id ? $url('admin.hebergement.depart_etat_des_lieux.settlement.pdf', $r->demande_sortie_id) : null,
            ],
        ];
    }
}
