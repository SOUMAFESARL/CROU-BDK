<?php

namespace App\Http\Controllers\admin\immobilier\proces_verbaux;

use App\Http\Controllers\Controller;
use App\Http\Services\ProcesVerbaux\ImportProcesVerbaux;
use App\Models\Campagne;
use App\Models\ProcesVerbal;
use App\Models\ProcesVerbalImport;
use App\Services\AdminAccess;
use App\Support\SimpleXlsx;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Page « Procès-verbaux » de la gestion hébergement : listes de délibération importées depuis Excel pour une ou
 * plusieurs campagnes, sous un titre. Vue « Étudiants » : toutes les lignes ; vue « Listes importées » : les listes importées, chacune
 * pouvant être retirée avec ses lignes. Voir docs/notes/proces-verbaux.md.
 */
class ProcesVerbalController extends Controller
{
    private const ROUTE = 'admin.hebergement.proces_verbaux.';

    /** Filtre « toutes les campagnes » / « toutes les listes ». */
    private const TOUTES = 'toutes';

    public function __construct(private AdminAccess $access) {}

    public function index(Request $request): Response
    {
        $admin = $request->user('admin');
        $url = fn (string $route, mixed $parametres = []) => $this->access->allows($admin, self::ROUTE.$route) ? route(self::ROUTE.$route, $parametres) : null;
        [$campagnes, $campagne, $listes, $parCampagne, $base, $filtres] = $this->contexte($request);
        $vue = $filtres['vue'];
        $libelles = $campagnes->pluck('libelle', 'id');

        return Inertia::render('Admin/Hebergement/ProcesVerbaux/Index', [
            'lignes' => $vue === 'liste' ? $this->lignes($base, $filtres, $this->access->allows($admin, self::ROUTE.'destroy')) : null,
            // Téléchargement de la liste globale filtrée ; null sans le droit (bouton absent).
            'exports' => $vue === 'liste' && $this->access->allows($admin, self::ROUTE.'export')
                ? collect(['excel', 'pdf'])->mapWithKeys(fn (string $format) => [$format => route(self::ROUTE.'export', ['format' => $format, ...array_filter(Arr::except($filtres, ['vue', 'filieres', 'niveaux']))])])->all()
                : null,
            'historique' => $vue === 'historique' ? $this->historique($parCampagne(ProcesVerbalImport::query(), 'id_import'), $filtres['q'], $campagne, $libelles, $this->access->allows($admin, self::ROUTE.'destroy_import')) : null,
            'compteurs' => [
                'lignes' => $parCampagne(ProcesVerbal::query(), 'import_id')->count(),
                'listes' => $listes->count(),
            ],
            'filters' => Arr::except($filtres, ['filieres', 'niveaux']),
            'options' => [
                'campagnes' => $campagnes->values(),
                'listes' => $listes->map(fn (ProcesVerbalImport $l) => ['id' => $l->id_import, 'titre' => $l->titre])->values(),
                'filieres' => $filtres['filieres'],
                'niveaux' => $filtres['niveaux'],
            ],
            'import' => session('import_rapport'),
            'urls' => [
                'index' => route(self::ROUTE.'index'),
                'import' => $url('import'),
                'modele' => $url('modele'),
            ],
        ]);
    }

    /**
     * Filtres de l'écran et des exports : campagne (demandée, sinon la plus récente qui a des listes importées), liste,
     * filière, niveau, recherche (+ valeurs proposées `filieres` et `niveaux`).
     * Retourne [campagnes, campagne, listes, filtre par campagne, requête de base, filtres].
     */
    private function contexte(Request $request): array
    {
        $campagnes = $this->campagnes();
        $importees = DB::table(ProcesVerbalImport::TABLE_CAMPAGNES)->distinct()->pluck('campagne_id')->map(fn ($id) => (string) $id);

        $campagne = (string) $request->query('campagne', '');
        if ($campagne !== self::TOUTES && ! $campagnes->contains('id', $campagne)) {
            $campagne = (string) ($campagnes->first(fn (array $c) => $importees->contains($c['id']))['id'] ?? self::TOUTES);
        }
        // Une liste (et ses lignes) relève de chacune des campagnes auxquelles elle est rattachée.
        $parCampagne = fn (Builder $q, string $colonne) => $q->when($campagne !== self::TOUTES, fn (Builder $w) => $w
            ->whereIn($colonne, DB::table(ProcesVerbalImport::TABLE_CAMPAGNES)->select('import_id')->where('campagne_id', $campagne)));

        $listes = $parCampagne(ProcesVerbalImport::query(), 'id_import')->orderByDesc('created_at')->get(['id_import', 'titre']);
        $liste = (string) $request->query('liste', '');
        $liste = $listes->contains('id_import', $liste) ? $liste : '';

        $base = $parCampagne(ProcesVerbal::query(), 'import_id')->when($liste !== '', fn (Builder $q) => $q->where('import_id', $liste));
        $filieres = (clone $base)->distinct()->orderBy('filiere')->pluck('filiere')->values();
        $niveaux = (clone $base)->distinct()->orderBy('niveau')->pluck('niveau')->values();

        return [$campagnes, $campagne, $listes, $parCampagne, $base, [
            'vue' => $request->query('vue') === 'historique' ? 'historique' : 'liste',
            'campagne' => $campagne,
            'liste' => $liste,
            'filiere' => $this->choix($request, 'filiere', $filieres, 150),
            'niveau' => $this->choix($request, 'niveau', $niveaux, 100),
            'q' => mb_substr(trim((string) $request->query('q', '')), 0, 100),
            'filieres' => $filieres,
            'niveaux' => $niveaux,
        ]];
    }

    /** Lignes de la liste globale, filtres et ordre de l'écran compris (filière, niveau, rang, nom). */
    private function requeteLignes(Builder $base, array $filtres): Builder
    {
        return (clone $base)->with('import:id_import,titre')
            ->when($filtres['filiere'] !== '', fn (Builder $q) => $q->where('filiere', $filtres['filiere']))
            ->when($filtres['niveau'] !== '', fn (Builder $q) => $q->where('niveau', $filtres['niveau']))
            ->when($filtres['q'] !== '', fn (Builder $q) => $q->where(fn (Builder $w) => $w
                ->where('matricule', 'like', '%'.$filtres['q'].'%')
                ->orWhere('nom', 'like', '%'.$filtres['q'].'%')
                ->orWhere('prenoms', 'like', '%'.$filtres['q'].'%')))
            ->orderBy('filiere')->orderBy('niveau')->orderByRaw('rang is null')->orderBy('rang')->orderBy('nom')->orderBy('prenoms');
    }

    /** Liste globale : lignes de toutes les listes importées (filtres compris). */
    private function lignes(Builder $base, array $filtres, bool $suppression)
    {
        return $this->requeteLignes($base, $filtres)
            ->paginate(50)->withQueryString()
            ->through(fn (ProcesVerbal $pv) => [
                'id' => $pv->id_proces_verbal,
                'matricule' => $pv->matricule,
                'civilite' => $pv->civilite,
                'nom' => $pv->nom,
                'prenoms' => $pv->prenoms,
                'filiere' => $pv->filiere,
                'niveau' => $pv->niveau,
                'rang' => $pv->rang,
                'moyenne' => $pv->moyenne,
                'pourcentage_ue' => $pv->pourcentage_ue,
                'credits_valides' => $pv->credits_valides,
                'annee' => $pv->annee,
                'liste' => $pv->import?->titre,
                'url_supprimer' => $suppression ? route(self::ROUTE.'destroy', $pv->id_proces_verbal) : null,
            ]);
    }

    /** Historique : listes importées, la plus récente d'abord ; recherche sur le titre, le fichier et l'auteur de l'import. */
    private function historique(Builder $imports, string $recherche, string $campagne, Collection $libelles, bool $retrait)
    {
        return $imports->with(['auteur:id_user,name', 'campagnes:id_campagne'])->withCount('lignes')
            ->when($recherche !== '', fn (Builder $q) => $q->where(fn (Builder $w) => $w
                ->where('titre', 'like', '%'.$recherche.'%')
                ->orWhere('fichier', 'like', '%'.$recherche.'%')
                ->orWhereHas('auteur', fn (Builder $a) => $a->where('name', 'like', '%'.$recherche.'%'))))
            ->orderByDesc('created_at')->paginate(15)->withQueryString()
            ->through(function (ProcesVerbalImport $import) use ($campagne, $libelles, $retrait) {
                // Campagnes de la liste, dans l'ordre du filtre (la plus récente d'abord).
                $rang = $libelles->keys()->flip();
                $ids = $import->campagnes->map(fn ($c) => (string) $c->id_campagne)->sortBy(fn (string $id) => $rang[$id] ?? PHP_INT_MAX)->values();

                return [
                    'id' => $import->id_import,
                    'titre' => $import->titre,
                    'campagnes' => $ids->map(fn (string $id) => $libelles[$id] ?? 'Campagne supprimée')->values(),
                    'fichier' => $import->fichier,
                    'lignes' => (int) $import->lignes_count,
                    'importe_par' => $import->auteur?->name,
                    'importe_le' => $import->created_at?->format('Y-m-d H:i'),
                    // Lignes de la liste, sous la campagne affichée si la liste en relève.
                    'url_lignes' => route(self::ROUTE.'index', ['campagne' => $ids->contains($campagne) ? $campagne : self::TOUTES, 'liste' => $import->id_import]),
                    'url_retirer' => $retrait ? route(self::ROUTE.'destroy_import', $import->id_import) : null,
                ];
            });
    }

    /**
     * Téléchargement de la liste globale telle qu'affichée (campagne, liste, filière, niveau, recherche) : classeur
     * Excel, ou PDF à imprimer ouvert dans un nouvel onglet.
     */
    public function export(Request $request, string $format)
    {
        [$campagnes, $campagne, $listes, , $base, $filtres] = $this->contexte($request);
        $excel = $format === 'excel';
        $entetes = ['N°', 'Matricule', 'Civilité', 'Nom', 'Prénoms', 'Filière', 'Niveau', 'Rang', 'Moyenne', '% d’UE validées', 'Crédits validés', 'Année', 'Liste'];
        $lignes = $this->requeteLignes($base, $filtres)->get()->values()
            ->map(fn (ProcesVerbal $pv, int $index) => [
                $index + 1,
                (string) $pv->matricule,
                (string) $pv->civilite,
                (string) $pv->nom,
                (string) $pv->prenoms,
                (string) $pv->filiere,
                (string) $pv->niveau,
                $pv->rang ?? '',
                // Excel : valeurs numériques ; PDF : format français.
                $excel ? $pv->moyenne : $this->decimal($pv->moyenne),
                $excel ? $pv->pourcentage_ue : $this->decimal($pv->pourcentage_ue).' %',
                $pv->credits_valides === null ? '' : ($excel ? $pv->credits_valides : $pv->credits_valides.'/60'),
                (string) $pv->annee,
                (string) $pv->import?->titre,
            ])->all();

        $libelle = $campagne === self::TOUTES ? null : $campagnes->firstWhere('id', $campagne)['libelle'];
        $titreListe = $filtres['liste'] !== '' ? $listes->firstWhere('id_import', $filtres['liste'])?->titre : null;
        $fichier = 'proces-verbaux-'.Str::slug($titreListe ?? $libelle ?? 'toutes-campagnes').'-'.now()->format('Ymd');
        if ($excel) {
            return SimpleXlsx::download($fichier.'.xlsx', 'Procès-verbaux', $entetes, $lignes);
        }

        return Pdf::loadView('pdf.liste-provisoire', [
            'titre' => 'Procès-verbaux de délibération'.($titreListe ? ' — '.$titreListe : ''),
            'campagne' => $libelle ?? 'toutes campagnes',
            'precisions' => implode(' · ', array_filter([
                $filtres['filiere'] !== '' ? 'Filière '.$filtres['filiere'] : null,
                $filtres['niveau'] !== '' ? 'Niveau '.$filtres['niveau'] : null,
                $filtres['q'] !== '' ? 'Recherche « '.$filtres['q'].' »' : null,
            ])),
            'entetes' => $entetes,
            'lignes' => $lignes,
            'resume' => 'étudiant(s)',
            'vide' => 'Aucun étudiant dans cette liste.',
            'pied' => 'Extrait des listes de délibération importées.',
        ])->setPaper('a4', 'landscape')->stream($fichier.'.pdf');
    }

    private function decimal(?float $valeur): string
    {
        return $valeur === null ? '' : number_format($valeur, 2, ',', ' ');
    }

    /** Modèle Excel de l'import : en-têtes seuls, une ligne par étudiant. */
    public function modele()
    {
        return SimpleXlsx::download('modele_import_proces_verbaux.xlsx', 'Proces-verbaux', array_values(ImportProcesVerbaux::COLONNES), []);
    }

    public function import(Request $request, ImportProcesVerbaux $import): RedirectResponse
    {
        $donnees = $request->validate([
            'titre' => ['required', 'string', 'max:150'],
            // Une ou plusieurs campagnes ; erreurs rattachées au champ `campagnes` (et non `campagnes.N`).
            'campagnes' => ['bail', 'required', 'array', 'max:50', function (string $attribut, mixed $valeur, \Closure $echec) {
                $ids = array_unique(array_filter((array) $valeur, 'is_string'));
                if (! $ids || count($ids) !== count((array) $valeur)) {
                    $echec('Choisissez au moins une campagne, sans doublon.');
                } elseif (Campagne::query()->whereIn('id_campagne', $ids)->count() !== count($ids)) {
                    $echec('Une des campagnes choisies n’existe plus.');
                }
            }],
            // `mimes` inclut zip : un .xlsx produit hors Excel est souvent détecté comme une archive ZIP.
            'fichier' => ['required', 'file', 'extensions:csv,txt,xlsx', 'mimes:csv,txt,xlsx,zip', 'max:10240'],
        ], [
            'titre.required' => 'Donnez un titre à la liste.',
            'titre.max' => 'Le titre ne doit pas dépasser 150 caractères.',
            'campagnes.required' => 'Choisissez au moins une campagne.',
            'campagnes.array' => 'Choisissez au moins une campagne.',
            'campagnes.max' => 'Choisissez 50 campagnes au maximum.',
            'fichier.required' => 'Choisissez un fichier .xlsx ou .csv.',
            'fichier.extensions' => 'Formats acceptés : .xlsx ou .csv.',
            'fichier.mimes' => 'Formats acceptés : .xlsx ou .csv.',
            'fichier.max' => 'Le fichier dépasse 10 Mo.',
        ]);

        $campagneIds = array_values($donnees['campagnes']);
        $resultat = $import->importer($request->file('fichier'), trim($donnees['titre']), $campagneIds, $request->user('admin')?->getKey());
        $retour = redirect()->route(self::ROUTE.'index', ['campagne' => $campagneIds[0]]);

        if ($resultat['import'] === null) {
            return $retour->with('import_rapport', ['message' => 'Aucune ligne n’a été importée : la liste n’a pas été créée.', 'lignes' => $resultat['refusees']]);
        }
        $message = 'Liste « '.$resultat['import']->titre.' » importée : '.$resultat['ajoutees'].' ligne(s) ajoutée(s).';
        if (! $resultat['refusees']) {
            return $retour->with('success', $message);
        }

        return $retour->with('import_rapport', ['message' => $message, 'lignes' => $resultat['refusees']]);
    }

    public function destroy(string $procesVerbal): RedirectResponse
    {
        $pv = ProcesVerbal::query()->findOrFail($procesVerbal);
        $pv->delete();

        return back()->with('success', 'La ligne de '.$pv->nom.' '.$pv->prenoms.' ('.$pv->matricule.') a été supprimée.');
    }

    /** Retrait d'une liste importée et de toutes ses lignes (historique). */
    public function destroyImport(string $import): RedirectResponse
    {
        $liste = ProcesVerbalImport::query()->findOrFail($import);
        $supprimees = DB::transaction(function () use ($liste) {
            $supprimees = $liste->lignes()->delete();
            $liste->campagnes()->detach();
            $liste->delete();

            return $supprimees;
        });

        return back()->with('success', 'Liste « '.$liste->titre.' » retirée ('.$supprimees.' ligne(s) supprimée(s)).');
    }

    /** Campagnes proposées à l'import et en filtre, la plus récente d'abord. */
    private function campagnes(): Collection
    {
        return Campagne::query()->orderByDesc('annee_campagne')->orderByDesc('created_at')->get()
            ->map(fn (Campagne $c) => [
                'id' => (string) $c->id_campagne,
                'libelle' => collect([$c->libelle, $c->annee_campagne])->filter()->implode(' · ') ?: 'Campagne',
            ])->values();
    }

    /** Valeur de filtre parmi les choix possibles, sinon aucun filtre. */
    private function choix(Request $request, string $cle, Collection $valeurs, int $max): string
    {
        $valeur = mb_substr(trim((string) $request->query($cle, '')), 0, $max);

        return $valeurs->contains($valeur) ? $valeur : '';
    }
}
