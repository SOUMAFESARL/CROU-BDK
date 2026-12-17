<?php

namespace App\Http\Controllers\admin\immobilier\vie_residentielle;

use App\Http\Controllers\Controller;
use App\Http\Services\DossierWorkflow;
use App\Models\Etudiant;
use App\Models\User;
use App\Services\AdminAccess;
use App\Services\AdminViewAccess;
use App\Services\DossierEtudiant;
use App\Services\DossierEtudiantPdf;
use App\Support\SimpleXlsx;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as Etudiants;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Inertia\Inertia;

/**
 * Vie résidentielle › Vie étudiante (docs/notes/vie-etudiante.md) : recherche d'un étudiant, puis son dossier complet
 * depuis sa première demande. Consultation seule.
 */
class VieEtudianteController extends Controller
{
    private const ROUTE = 'admin.hebergement.vie_residentielle.etudiants.';

    /** Nombre maximal d'étudiants dans le PDF (environ 220 Mo de mémoire) ; le classeur Excel n'a pas de limite. */
    public const LIMITE_PDF = 1000;

    private const MEMOIRE_PDF = '512M';

    public function __construct(private AdminViewAccess $vues, private AdminAccess $access) {}

    /** Tous les étudiants connus du système, logés ou non, quelle que soit la suite donnée à leur demande. */
    public function index(Request $request)
    {
        $admin = $request->user('admin');
        $historique = $this->vues->allows($admin, 'admissions.history');
        $filtres = $this->filtres($request, $historique);
        $etudiants = $this->requete($filtres, $admin);
        // Indicateurs : mêmes recherche et statut que la liste ; chacun est un filtre de situation.
        $compter = fn (string $cle) => DossierEtudiant::filtrerSituation(clone $etudiants, $cle)->count();

        $page = DossierEtudiant::filtrerSituation(clone $etudiants, $filtres['situation'])
            ->orderByDesc('created_at')->orderByDesc('id_etudiant')
            ->paginate(10)->withQueryString();
        $total = $page->total();

        return Inertia::render('Admin/Hebergement/VieEtudiante/Index', [
            'etudiants' => $page->setCollection($this->lignes($page->getCollection(), $historique)),
            'compteurs' => ['' => $compter('')] + collect(DossierEtudiant::SITUATIONS)->map(fn ($badge, $cle) => $compter($cle))->all(),
            'filters' => $filtres,
            // Statuts proposés pour la dernière demande ; vide sans le droit de consulter l'historique des admissions.
            'statuts' => $historique ? collect(DossierEtudiant::STATUTS_DEMANDE)->map(fn ($badge, $cle) => ['value' => $cle, 'label' => $badge[0]])->values() : [],
            // Colonnes des demandes : droit de consulter l'historique des admissions.
            'historique' => $historique,
            // Liste à télécharger, filtres en cours appliqués ; null sans étudiant ou sans le droit, `pdf` null au-delà de la limite.
            'exports' => $total > 0 && $this->access->allows($admin, self::ROUTE.'export') ? [
                'excel' => route(self::ROUTE.'export', ['format' => 'excel', ...array_filter($filtres)]),
                'pdf' => $total <= self::LIMITE_PDF ? route(self::ROUTE.'export', ['format' => 'pdf', ...array_filter($filtres)]) : null,
                'limite_pdf' => self::LIMITE_PDF,
            ] : null,
            'urls' => [
                'index' => route(self::ROUTE.'index'),
            ],
        ]);
    }

    /**
     * Liste des étudiants (toutes les pages, filtres de l'écran appliqués), par ordre alphabétique : classeur Excel, ou PDF à
     * imprimer ouvert dans un nouvel onglet. Mêmes colonnes que l'écran, selon les mêmes droits.
     */
    public function export(Request $request, string $format)
    {
        $admin = $request->user('admin');
        $historique = $this->vues->allows($admin, 'admissions.history');
        $filtres = $this->filtres($request, $historique);
        $requete = DossierEtudiant::filtrerSituation($this->requete($filtres, $admin), $filtres['situation'])->orderBy('name')->orderBy('id_etudiant');
        $nombre = (clone $requete)->count();
        $erreur = match (true) {
            $nombre === 0 => 'Aucun étudiant à exporter pour ces critères.',
            $format === 'pdf' && $nombre > self::LIMITE_PDF => "Trop d’étudiants ({$nombre}) pour un PDF : affinez les filtres (".self::LIMITE_PDF.' au plus) ou choisissez Excel.',
            default => null,
        };
        if ($erreur !== null) {
            return redirect()->route(self::ROUTE.'index', array_filter($filtres))->with('error', $erreur);
        }

        $date = fn (?string $jour) => $jour ? Carbon::parse($jour)->format('d/m/Y') : '';
        $lignes = [];
        $requete->chunk(500, function (Etudiants $etudiants) use (&$lignes, $historique, $date) {
            foreach ($this->lignes($etudiants, $historique) as $e) {
                $derniere = $e['derniere_demande'];
                $lignes[] = [
                    count($lignes) + 1, (string) $e['nom'], (string) $e['prenoms'], (string) $e['identifiant'],
                    ...($historique ? [
                        $date($e['premiere_demande']), $e['nombre_demandes'], (string) ($derniere['campagne'] ?? ''),
                        match (true) {
                            $derniere === null => 'Aucune demande',
                            $derniere['statut'] !== null => $derniere['statut']['libelle'],
                            $derniere['etat'] === 'soumis' => 'Sans décision',
                            default => DossierWorkflow::LABELS[$derniere['etat']] ?? 'À vérifier',
                        },
                    ] : []),
                    $e['situation']['libelle'],
                ];
            }
        });
        $entetes = ['N°', 'Nom', 'Prénoms', $historique ? 'Matricule ou n° de table au bac' : 'Matricule',
            ...($historique ? ['Première demande', 'Demandes', 'Campagne de la dernière demande', 'Statut de la dernière demande'] : []), 'Situation'];

        $fichier = 'vie-etudiante-'.now()->format('Ymd');
        if ($format === 'excel') {
            return SimpleXlsx::download($fichier.'.xlsx', 'Vie étudiante', $entetes, $lignes);
        }

        $memoire = ini_parse_quantity((string) ini_get('memory_limit'));
        if ($memoire > 0 && $memoire < ini_parse_quantity(self::MEMOIRE_PDF)) {
            ini_set('memory_limit', self::MEMOIRE_PDF);
        }

        return Pdf::loadView('pdf.liste-provisoire', [
            'titre' => 'Vie étudiante — liste des étudiants',
            'precisions' => implode(' · ', array_filter([
                $filtres['situation'] !== '' ? 'Situation : '.DossierEtudiant::SITUATIONS[$filtres['situation']][0] : null,
                $filtres['statut'] !== '' ? 'Statut de la dernière demande : '.DossierEtudiant::STATUTS_DEMANDE[$filtres['statut']][0] : null,
                $filtres['recherche'] !== '' ? 'Recherche « '.$filtres['recherche'].' »' : null,
            ])),
            'entetes' => $entetes,
            'lignes' => $lignes,
            'par_page' => 25,
            'largeurs' => $historique ? [4, 13, 20, 13, 9, 7, 11, 13, 10] : [5, 25, 35, 18, 17],
            'resume' => 'étudiant(s)',
            'vide' => 'Aucun étudiant dans cette liste.',
            'pied' => 'Document confidentiel à usage interne.',
        ])->setPaper('a4', 'landscape')->stream($fichier.'.pdf')->header('Cache-Control', 'private, no-store');
    }

    /**
     * Filtres de l'écran et des exports ; une valeur inconnue est ignorée, comme le statut de la dernière demande sans le
     * droit de consulter l'historique des admissions.
     *
     * @return array{recherche: string, situation: string, statut: string}
     */
    private function filtres(Request $request, bool $historique): array
    {
        $lire = fn (string $cle): string => is_string($valeur = $request->query($cle)) ? trim($valeur) : '';
        $parmi = fn (string $cle, array $choix): string => array_key_exists($lire($cle), $choix) ? $lire($cle) : '';

        return [
            'recherche' => mb_substr($lire('recherche'), 0, 100),
            'situation' => $parmi('situation', DossierEtudiant::SITUATIONS),
            'statut' => $historique ? $parmi('statut', DossierEtudiant::STATUTS_DEMANDE) : '',
        ];
    }

    /** Étudiants de la recherche et du statut choisis, toutes situations confondues. */
    private function requete(array $filtres, ?User $admin): Builder
    {
        $historique = $this->vues->allows($admin, 'admissions.history');
        $personnel = $this->vues->allows($admin, 'admissions.personal');

        // Chaque mot saisi doit se trouver dans le nom, le matricule ou, avec le droit correspondant, le téléphone ou un n° de demande.
        $etudiants = Etudiant::query();
        foreach (preg_split('/\s+/u', $filtres['recherche'], -1, PREG_SPLIT_NO_EMPTY) ?: [] as $mot) {
            $motif = '%'.addcslashes($mot, '%_\\').'%';
            $etudiants->where(fn ($q) => $q->where('name', 'like', $motif)->orWhere('matricule', 'like', $motif)
                ->when($personnel, fn ($q) => $q->orWhere('telephone1', 'like', $motif))
                ->when($historique, fn ($q) => $q->orWhereHas('demandes', fn ($d) => $d->where(
                    fn ($n) => $n->where('numero_demande', 'like', $motif)->orWhere('num_table_bac', 'like', $motif)))));
        }

        return DossierEtudiant::filtrerStatutDemande($etudiants, $filtres['statut']);
    }

    /** Lignes de la liste, à l'écran et dans les exports ; les demandes ne sont lues qu'avec le droit `$historique`. */
    private function lignes(Etudiants $etudiants, bool $historique): Collection
    {
        if ($historique) {
            $etudiants->load('demandes.campagne');
        }
        // Même départage que `Etudiant::derniereDemande` pour des demandes déposées au même instant.
        $demandes = $etudiants->mapWithKeys(fn (Etudiant $etudiant) => [(string) $etudiant->getKey() => $historique
            ? $etudiant->demandes->sortBy([['created_at', 'desc'], ['id_demande', 'desc']])->values() : collect()]);
        $statuts = DossierEtudiant::statutsDemandes($demandes->map(fn ($liste) => $liste->first()?->getKey())->filter()->values()->all());
        $situations = DossierEtudiant::situations($etudiants->modelKeys());

        return $etudiants->map(function (Etudiant $etudiant) use ($historique, $demandes, $statuts, $situations) {
            $liste = $demandes[(string) $etudiant->getKey()];
            $derniere = $liste->first();
            [$libelle, $ton] = DossierEtudiant::SITUATIONS[$situations[$etudiant->getKey()]];

            return [
                'id' => (string) $etudiant->getKey(),
                ...$etudiant->nomPrenoms(),
                // Nouveau bachelier sans matricule : numéro de table au bac.
                'identifiant' => $etudiant->matricule ?: ($historique ? $etudiant->numeroTableBac() : null),
                'situation' => ['libelle' => $libelle, 'ton' => $ton],
                'nombre_demandes' => $liste->count(),
                'premiere_demande' => $liste->last()?->created_at?->toDateString(),
                'derniere_demande' => $derniere ? [
                    'campagne' => $derniere->campagne?->annee_campagne ?? $derniere->annee_academique_actuel,
                    'etat' => $derniere->etat_dossier,
                    // Null : pas encore de décision, l'état du dossier en tient lieu.
                    'statut' => $statuts[$derniere->getKey()] ?? null,
                ] : null,
                'url' => route(self::ROUTE.'show', $etudiant->getKey()),
            ];
        })->toBase();
    }

    public function show(Request $request, string $etudiant, DossierEtudiant $dossier)
    {
        return Inertia::render('Admin/Hebergement/VieEtudiante/Show', $dossier->props(Etudiant::findOrFail($etudiant), $request->user('admin')));
    }

    /** Dossier complet à imprimer : mêmes blocs et mêmes droits que la page. */
    public function pdf(Request $request, string $etudiant, DossierEtudiantPdf $document)
    {
        $etudiant = Etudiant::findOrFail($etudiant);

        return $document->pdf($etudiant, $request->user('admin'))->stream($document->nomFichier($etudiant))
            ->header('Cache-Control', 'private, no-store');
    }
}
