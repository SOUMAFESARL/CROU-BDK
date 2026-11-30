<?php

namespace App\Http\Controllers\admin\immobilier\proces_verbaux;

use App\Http\Controllers\Controller;
use App\Http\Services\ProcesVerbaux\ImportProcesVerbaux;
use App\Models\Campagne;
use App\Models\ProcesVerbal;
use App\Models\ProcesVerbalImport;
use App\Services\AdminAccess;
use App\Support\SimpleXlsx;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Page « Procès-verbaux » de la gestion hébergement : listes de délibération importées depuis Excel pour une campagne,
 * sous un titre. Vue « Étudiants » : toutes les lignes ; vue « Listes importées » : les listes importées, chacune
 * pouvant être retirée avec ses lignes. Voir docs/proces-verbaux.md.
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
        $vue = $request->query('vue') === 'historique' ? 'historique' : 'liste';
        $campagnes = $this->campagnes();
        $importees = ProcesVerbalImport::query()->distinct()->pluck('campagne_id')->map(fn ($id) => (string) $id);

        // Campagne affichée : celle demandée, sinon la plus récente qui a des listes importées.
        $campagne = (string) $request->query('campagne', '');
        if ($campagne !== self::TOUTES && ! $campagnes->contains('id', $campagne)) {
            $campagne = (string) ($campagnes->first(fn (array $c) => $importees->contains($c['id']))['id'] ?? self::TOUTES);
        }
        $parCampagne = fn (Builder $q) => $q->when($campagne !== self::TOUTES, fn (Builder $w) => $w->where('campagne_id', $campagne));

        $listes = $parCampagne(ProcesVerbalImport::query())->orderByDesc('created_at')->get(['id_import', 'titre']);
        $liste = (string) $request->query('liste', '');
        $liste = $listes->contains('id_import', $liste) ? $liste : '';

        $base = $parCampagne(ProcesVerbal::query())->when($liste !== '', fn (Builder $q) => $q->where('import_id', $liste));
        $filieres = (clone $base)->distinct()->orderBy('filiere')->pluck('filiere')->values();
        $niveaux = (clone $base)->distinct()->orderBy('niveau')->pluck('niveau')->values();
        $filtres = [
            'vue' => $vue,
            'campagne' => $campagne,
            'liste' => $liste,
            'filiere' => $this->choix($request, 'filiere', $filieres, 150),
            'niveau' => $this->choix($request, 'niveau', $niveaux, 100),
            'q' => mb_substr(trim((string) $request->query('q', '')), 0, 100),
        ];

        $libelles = $campagnes->pluck('libelle', 'id');

        return Inertia::render('Admin/Hebergement/ProcesVerbaux/Index', [
            'lignes' => $vue === 'liste' ? $this->lignes($base, $filtres, $this->access->allows($admin, self::ROUTE.'destroy')) : null,
            'historique' => $vue === 'historique' ? $this->historique($parCampagne, $libelles, $this->access->allows($admin, self::ROUTE.'destroy_import')) : null,
            'compteurs' => [
                'lignes' => $parCampagne(ProcesVerbal::query())->count(),
                'listes' => $listes->count(),
            ],
            'filters' => $filtres,
            'options' => [
                'campagnes' => $campagnes->values(),
                'listes' => $listes->map(fn (ProcesVerbalImport $l) => ['id' => $l->id_import, 'titre' => $l->titre])->values(),
                'filieres' => $filieres,
                'niveaux' => $niveaux,
            ],
            'import' => session('import_rapport'),
            'urls' => [
                'index' => route(self::ROUTE.'index'),
                'import' => $url('import'),
                'modele' => $url('modele'),
            ],
        ]);
    }

    /** Liste globale : lignes de toutes les listes importées (filtres compris). */
    private function lignes(Builder $base, array $filtres, bool $suppression)
    {
        return (clone $base)->with('import:id_import,titre')
            ->when($filtres['filiere'] !== '', fn (Builder $q) => $q->where('filiere', $filtres['filiere']))
            ->when($filtres['niveau'] !== '', fn (Builder $q) => $q->where('niveau', $filtres['niveau']))
            ->when($filtres['q'] !== '', fn (Builder $q) => $q->where(fn (Builder $w) => $w
                ->where('matricule', 'like', '%'.$filtres['q'].'%')
                ->orWhere('nom', 'like', '%'.$filtres['q'].'%')
                ->orWhere('prenoms', 'like', '%'.$filtres['q'].'%')))
            ->orderBy('filiere')->orderBy('niveau')->orderByRaw('rang is null')->orderBy('rang')->orderBy('nom')->orderBy('prenoms')
            ->paginate(15)->withQueryString()
            ->through(fn (ProcesVerbal $pv) => [
                'id' => $pv->id_proces_verbal,
                'matricule' => $pv->matricule,
                'nom' => $pv->nom,
                'prenoms' => $pv->prenoms,
                'filiere' => $pv->filiere,
                'niveau' => $pv->niveau,
                'rang' => $pv->rang,
                'moyenne' => $pv->moyenne,
                'pourcentage_ue' => $pv->pourcentage_ue,
                'annee' => $pv->annee,
                'liste' => $pv->import?->titre,
                'url_supprimer' => $suppression ? route(self::ROUTE.'destroy', $pv->id_proces_verbal) : null,
            ]);
    }

    /** Historique : listes importées, la plus récente d'abord. */
    private function historique(\Closure $parCampagne, Collection $libelles, bool $retrait)
    {
        return $parCampagne(ProcesVerbalImport::query())->with('auteur:id_user,name')->withCount('lignes')
            ->orderByDesc('created_at')->paginate(15)->withQueryString()
            ->through(fn (ProcesVerbalImport $import) => [
                'id' => $import->id_import,
                'titre' => $import->titre,
                'campagne' => $libelles[(string) $import->campagne_id] ?? 'Campagne supprimée',
                'fichier' => $import->fichier,
                'lignes' => (int) $import->lignes_count,
                'importe_par' => $import->auteur?->name,
                'importe_le' => $import->created_at?->format('Y-m-d H:i'),
                'url_lignes' => route(self::ROUTE.'index', ['campagne' => $import->campagne_id, 'liste' => $import->id_import]),
                'url_retirer' => $retrait ? route(self::ROUTE.'destroy_import', $import->id_import) : null,
            ]);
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
            'campagne_id' => ['required', 'string', Rule::exists('campagne', 'id_campagne')->whereNull('deleted_at')],
            // `mimes` inclut zip : un .xlsx produit hors Excel est souvent détecté comme une archive ZIP.
            'fichier' => ['required', 'file', 'extensions:csv,txt,xlsx', 'mimes:csv,txt,xlsx,zip', 'max:10240'],
        ], [
            'titre.required' => 'Donnez un titre à la liste.',
            'titre.max' => 'Le titre ne doit pas dépasser 150 caractères.',
            'campagne_id.required' => 'Choisissez la campagne concernée.',
            'campagne_id.exists' => 'Cette campagne n’existe plus.',
            'fichier.required' => 'Choisissez un fichier .xlsx ou .csv.',
            'fichier.extensions' => 'Formats acceptés : .xlsx ou .csv.',
            'fichier.mimes' => 'Formats acceptés : .xlsx ou .csv.',
            'fichier.max' => 'Le fichier dépasse 10 Mo.',
        ]);

        $resultat = $import->importer($request->file('fichier'), trim($donnees['titre']), $donnees['campagne_id'], $request->user('admin')?->getKey());
        $retour = redirect()->route(self::ROUTE.'index', ['campagne' => $donnees['campagne_id']]);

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
        $supprimees = \Illuminate\Support\Facades\DB::transaction(function () use ($liste) {
            $supprimees = $liste->lignes()->delete();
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
