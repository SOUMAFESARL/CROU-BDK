<?php

namespace App\Http\Controllers\admin\immobilier\absences;

use App\Http\Controllers\Controller;
use App\Http\Services\AbsenceService;
use App\Models\AbsenceEtudiant;
use App\Models\Cite;
use App\Services\AdminAccess;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Page « Autorisations d'absence » de la gestion hébergement (docs/notes/absences-etudiants.md) : demandes d'autorisation d'absence
 * des résidents, décision signée, fiche PDF, suppression et export (CSV ou PDF).
 */
class AbsenceController extends Controller
{
    private const ROUTE = 'admin.hebergement.absences.';

    public function __construct(private AbsenceService $service, private AdminAccess $access) {}

    public function index(Request $request)
    {
        $admin = $request->user('admin');
        $filtres = $this->filtres($request);
        // Indicateurs : mêmes filtres que la liste, sauf le statut (chaque indicateur en est un).
        $compteurs = $this->requete(['statut' => ''] + $filtres)
            ->selectRaw('statut, count(*) as total')->groupBy('statut')->pluck('total', 'statut');
        $absences = $this->requete($filtres)->with(['etudiant.demandes', 'chambre.batiment', 'cite', 'assignation.lit'])
            ->orderByRaw("case when statut = 'en_attente' then 0 else 1 end")
            ->orderByDesc('created_at')
            ->paginate(10)->withQueryString();
        $citesGerees = $this->service->citesGerees($admin);
        $supprimer = $this->access->allows($admin, self::ROUTE.'destroy');

        return Inertia::render('Admin/Hebergement/Absences/Index', [
            'absences' => $absences->through(fn (AbsenceEtudiant $absence) => [
                'id' => (string) $absence->getKey(),
                'numero' => $absence->numero,
                'date' => $absence->created_at?->toDateTimeString(),
                'etudiant' => $absence->etudiant?->name,
                ...AbsenceService::identifiants($absence->etudiant),
                'telephone' => $absence->etudiant?->telephone1,
                'chambre' => $absence->chambre?->numero_chambre,
                'batiment' => $absence->chambre?->batiment?->name,
                'lit' => $absence->numeroLit(),
                'cite' => $absence->cite?->name,
                'type' => $absence->type,
                'depart' => $absence->date_depart->format('d/m/Y à H:i'),
                'retour' => $absence->date_retour->format('d/m/Y à H:i'),
                'duree' => $absence->duree(),
                'motif' => $absence->motif,
                'statut' => AbsenceService::statut($absence->statut),
                'decideur' => $absence->decideur_nom,
                'decidee_le' => $absence->decide_at?->toDateTimeString(),
                'commentaire' => $absence->commentaire_decision,
                'urls' => [
                    'fiche' => route(self::ROUTE.'fiche', $absence->getKey()),
                    'traiter' => $absence->statut === AbsenceEtudiant::EN_ATTENTE && $this->service->peutDecider($admin, $absence, $citesGerees)
                        ? route(self::ROUTE.'traiter', $absence->getKey()) : null,
                    'supprimer' => $supprimer ? route(self::ROUTE.'destroy', $absence->getKey()) : null,
                ],
            ]),
            'compteurs' => ['' => (int) $compteurs->sum()]
                + collect(AbsenceEtudiant::STATUTS)->map(fn ($libelle, $statut) => (int) ($compteurs[$statut] ?? 0))->all(),
            'filters' => $filtres,
            'types' => AbsenceEtudiant::TYPES,
            'decideurs' => AbsenceEtudiant::DECIDEURS,
            'cites' => Cite::orderBy('name')->pluck('name', 'id_cite'),
            'urls' => [
                'index' => route(self::ROUTE.'index'),
                'export' => $this->access->allows($admin, self::ROUTE.'export') ? [
                    'csv' => route(self::ROUTE.'export', $request->query()),
                    'pdf' => route(self::ROUTE.'export', ['format' => 'pdf'] + $request->query()),
                ] : null,
            ],
        ]);
    }

    /** Accord signé ou rejet motivé ; le service contrôle le droit propre au type d'absence. */
    public function traiter(Request $request, AbsenceEtudiant $absence): RedirectResponse
    {
        $donnees = $request->validate([
            'decision' => ['required', Rule::in(['accorder', 'rejeter'])],
            'commentaire' => ['nullable', 'required_if:decision,rejeter', 'string'],
            'signature' => ['nullable', 'required_if:decision,accorder', 'string'],
        ], [
            'decision.required' => 'Choisissez la décision.',
            'decision.in' => 'La décision choisie n’est pas valide.',
            'commentaire.required_if' => 'Indiquez le motif du rejet : il figurera sur la fiche de l’étudiant.',
            'signature.required_if' => 'Signez pour accorder l’autorisation d’absence.',
        ]);
        $absence = $this->service->traiter($absence, $donnees, $request->user('admin'));

        return back()->with('success', $absence->statut === AbsenceEtudiant::ACCORDEE
            ? "Absence {$absence->numero} accordée et signée."
            : "Demande {$absence->numero} rejetée.");
    }

    /** Fiche de demande : affichée pour l'aperçu, enregistrée avec `?telecharger=1`. */
    public function fiche(Request $request, AbsenceEtudiant $absence): Response
    {
        return $this->service->fiche($absence, $request->boolean('telecharger'));
    }

    /** Suppression motivée. */
    public function destroy(Request $request, AbsenceEtudiant $absence): RedirectResponse
    {
        $donnees = $request->validate(['motif' => ['required', 'string']], [
            'motif.required' => 'Indiquez le motif de la suppression.',
            'motif.string' => 'Le motif de la suppression n’est pas valide.',
        ]);
        $this->service->supprimer($absence, $request->user('admin'), $donnees['motif']);

        return back()->with('success', "Demande {$absence->numero} supprimée.");
    }

    /** Liste filtrée (mêmes filtres que la page) : CSV par défaut, PDF imprimable avec `?format=pdf`. */
    public function export(Request $request): StreamedResponse|Response
    {
        $filtres = $this->filtres($request);
        $absences = $this->requete($filtres)->with(['etudiant.demandes', 'chambre', 'cite'])->orderByDesc('date_depart')->get();

        return $request->query('format') === 'pdf' ? $this->exportPdf($absences, $filtres) : $this->exportCsv($absences);
    }

    /** @param  Collection<int, AbsenceEtudiant>  $absences */
    private function exportCsv(Collection $absences): StreamedResponse
    {
        // Textes saisis par les utilisateurs : une valeur qui commence comme une formule n'est pas interprétée par le tableur.
        $texte = fn (?string $valeur) => preg_match('/^[=+\-@\t\r]/', (string) $valeur) ? "'".$valeur : $valeur;

        return response()->streamDownload(function () use ($absences, $texte) {
            $flux = fopen('php://output', 'w');
            fwrite($flux, "\xEF\xBB\xBF");
            fputcsv($flux, ['Numéro', 'Date de la demande', 'Étudiant', 'Matricule / N° de table', 'Chambre', 'Cité', 'Type', 'Départ', 'Retour', 'Durée',
                'Motif', 'Statut', 'Décision par', 'Date de la décision', 'Commentaire'], ';', escape: '');
            foreach ($absences as $absence) {
                fputcsv($flux, [
                    $absence->numero, $absence->created_at?->format('d/m/Y'), $texte($absence->etudiant?->name), $texte($this->identifiant($absence)),
                    $absence->chambre?->numero_chambre, $absence->cite?->name, AbsenceEtudiant::TYPES[$absence->type],
                    $absence->date_depart->format('d/m/Y H:i'), $absence->date_retour->format('d/m/Y H:i'), $absence->duree(),
                    $texte($absence->motif), AbsenceEtudiant::STATUTS[$absence->statut], $absence->decideur_nom,
                    $absence->decide_at?->format('d/m/Y H:i'), $texte($absence->commentaire_decision),
                ], ';', escape: '');
            }
            fclose($flux);
        }, 'absences-'.now()->format('Y-m-d').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /** @param  Collection<int, AbsenceEtudiant>  $absences */
    private function exportPdf(Collection $absences, array $filtres): Response
    {
        return Pdf::loadView('pdf.liste-provisoire', [
            'titre' => 'Autorisations d’absence',
            'precisions' => implode(' · ', array_filter([
                AbsenceEtudiant::STATUTS[$filtres['statut']] ?? null,
                AbsenceEtudiant::TYPES[$filtres['type']] ?? null,
                $filtres['cite'] !== '' ? Cite::whereKey($filtres['cite'])->value('name') : null,
                $filtres['q'] !== '' ? 'Recherche « '.$filtres['q'].' »' : null,
            ])),
            'entetes' => ['N°', 'Demande', 'Étudiant', 'Matricule / N° de table', 'Logement', 'Départ', 'Retour', 'Durée', 'Motif', 'Statut', 'Décision par'],
            'lignes' => $absences->values()->map(fn (AbsenceEtudiant $absence, int $index) => [
                $index + 1, $absence->numero, $absence->etudiant?->name, $this->identifiant($absence),
                collect([$absence->chambre?->numero_chambre, $absence->cite?->name])->filter()->implode(' · '),
                $absence->date_depart->format('d/m/Y H:i'), $absence->date_retour->format('d/m/Y H:i'), $absence->duree(),
                $absence->motif, AbsenceEtudiant::STATUTS[$absence->statut], $absence->decideur_nom,
            ])->all(),
            'resume' => 'demande(s)',
            'vide' => 'Aucune demande d’absence pour ces critères.',
            'pied' => 'Demandes d’autorisation d’absence hors de Bondoukou enregistrées par le service de l’hébergement.',
        ])->setPaper('a4', 'landscape')->stream('absences-'.now()->format('Y-m-d').'.pdf');
    }

    /** Matricule ou numéro de table, pour les exports. */
    private function identifiant(AbsenceEtudiant $absence): ?string
    {
        return collect(AbsenceService::identifiants($absence->etudiant))->filter()->first();
    }

    /** @return array{statut: string, type: string, cite: string, q: string} */
    private function filtres(Request $request): array
    {
        $statut = (string) $request->query('statut', '');
        $type = (string) $request->query('type', '');

        return [
            'statut' => array_key_exists($statut, AbsenceEtudiant::STATUTS) ? $statut : '',
            'type' => array_key_exists($type, AbsenceEtudiant::TYPES) ? $type : '',
            'cite' => (string) $request->query('cite', ''),
            'q' => trim((string) $request->query('q', '')),
        ];
    }

    private function requete(array $filtres): Builder
    {
        return AbsenceEtudiant::query()
            ->when($filtres['statut'] !== '', fn ($q) => $q->where('statut', $filtres['statut']))
            ->when($filtres['type'] !== '', fn ($q) => $q->where('type', $filtres['type']))
            ->when($filtres['cite'] !== '', fn ($q) => $q->where('cite_id', $filtres['cite']))
            ->when($filtres['q'] !== '', function ($q) use ($filtres) {
                $terme = '%'.addcslashes($filtres['q'], '%_\\').'%';
                $q->where(fn ($w) => $w->where('numero', 'like', $terme)
                    ->orWhereHas('etudiant', fn ($e) => $e->where(fn ($n) => $n->where('name', 'like', $terme)->orWhere('matricule', 'like', $terme)
                        ->orWhereHas('demandes', fn ($d) => $d->where('num_table_bac', 'like', $terme)))));
            });
    }
}
