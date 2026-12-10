<?php

namespace App\Http\Controllers\admin\parametrage;

use App\Http\Controllers\admin\immobilier\parametrage\ReferentielInertia;
use App\Http\Controllers\Controller;
use App\Models\DemandeEtudiant;
use App\Models\Departement;
use App\Models\Filiere;
use App\Support\SimpleXlsx;
use App\Support\UserFacingErrors;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

class FiliereController extends Controller
{
    use ImportReferentiel, ReferentielInertia;

    public function index(Request $request)
    {
        $url = $this->urlSiAutorise($request);
        $departements = Departement::query()->orderBy('name')->get(['code_departement', 'name', 'abreviation']);
        $query = Filiere::query()->with('departement')->orderBy('name');
        $q = mb_substr(trim((string) $request->query('q', '')), 0, 100);
        if ($q !== '') {
            $query->where(fn (Builder $w) => $w->where('name', 'like', '%'.$q.'%')
                ->orWhere('description', 'like', '%'.$q.'%')
                ->orWhereHas('departement', fn (Builder $d) => $d->where('name', 'like', '%'.$q.'%')->orWhere('abreviation', 'like', '%'.$q.'%')));
        }
        // ?departement= : code du département, « aucun » pour les filières non rattachées.
        $departement = (string) $request->query('departement', '');
        if ($departement === 'aucun') {
            $query->where(fn (Builder $w) => $w->whereNull('departement_code')->orWhere('departement_code', ''));
        } elseif ($departements->contains('code_departement', $departement)) {
            $query->where('departement_code', $departement);
        } else {
            $departement = '';
        }
        $etudiants = $this->etudiantsParFiliere();
        $total = Filiere::count();
        $utilises = Filiere::pluck('code_filiere')->filter(fn ($code) => ($etudiants[$code] ?? 0) > 0)->count();

        return Inertia::render('Admin/Parametrage/Filieres', [
            'elements' => $query->paginate(10)->withQueryString()->through(fn (Filiere $f) => [
                'id' => (string) $f->id_filiere,
                'name' => $f->name,
                'description' => $f->description,
                'departement_code' => $f->departement_code ?? '',
                'departement' => $f->departement?->name,
                'etudiants' => (int) ($etudiants[$f->code_filiere] ?? 0),
                'urls' => [
                    'update' => $url('admin.parametrage.filiere.update', $f->id_filiere),
                    'destroy' => $url('admin.parametrage.filiere.delete', $f->id_filiere),
                ],
            ]),
            'departements' => $departements->map(fn (Departement $d) => [
                'code' => $d->code_departement,
                'name' => $d->name,
                'abreviation' => $d->abreviation,
            ])->values(),
            'stats' => ['total' => $total, 'utilises' => $utilises, 'inutilises' => $total - $utilises],
            'filters' => ['q' => $q, 'departement' => $departement],
            'import' => session('import_rapport'),
            'urls' => [
                'index' => route('admin.parametrage.filiere.index'),
                'store' => $url('admin.parametrage.filiere.store'),
                'import' => $url('admin.parametrage.filiere.import'),
                'modele' => $url('admin.parametrage.filiere.modele'),
                'departements' => $url('admin.parametrage.departement.index'),
            ],
        ]);
    }

    public function store(Request $request)
    {
        $validated = $request->validate($this->regles());

        try {
            $validated['code_filiere'] = generate('filiere', 'code_filiere', 50, 'a-zA-Z0-9');
            $validated['created_by'] = getInfoAdmin()->users->code ?? null;
            Filiere::create($validated);

            return back()->with('success', 'Filière créée avec succès.');
        } catch (\Exception $e) {
            return back()->with('error', 'Problème survenu lors de l\'enregistrement : '.UserFacingErrors::caught($e));
        }
    }

    /** Modèle Excel de l'import : une ligne par filière, département désigné par son nom ou son abréviation. */
    public function modele()
    {
        return SimpleXlsx::download('modele_import_filieres.xlsx', 'Filieres', ['nom', 'departement', 'description'], []);
    }

    /**
     * Import en masse. Le département (facultatif) est retrouvé par son nom ou son abréviation, sans tenir compte de la casse,
     * et créé s'il n'existe pas encore (voir departementImport()).
     * Une filière de même nom dans ce département (ou encore sans département) est mise à jour ; sinon elle est créée.
     */
    public function import(Request $request)
    {
        $lignes = $this->lignesImport($request, ['nom' => 'name', 'libelle' => 'name', 'filiere' => 'name', 'ufr' => 'departement'], ['name' => 'nom']);
        $departements = [];
        // L'abréviation d'abord : un nom complet identique à l'abréviation d'un autre département l'emporte.
        foreach (Departement::query()->get(['code_departement', 'name', 'abreviation']) as $d) {
            foreach ([$d->abreviation, $d->name] as $libelle) {
                if (trim((string) $libelle) !== '') {
                    $departements[mb_strtolower(trim($libelle))] = $d->code_departement;
                }
            }
        }
        $existantes = Filiere::query()->get()->groupBy(fn (Filiere $f) => mb_strtolower(trim((string) $f->name)));
        $admin = getInfoAdmin()->users->code ?? null;
        [$crees, $misAJour, $inchangees, $refusees, $departementsCrees] = [0, 0, 0, [], 0];

        foreach ($lignes as $numero => $ligne) {
            $validator = Validator::make($ligne, [
                'name' => ['required', 'string', 'max:150'],
                'departement' => ['nullable', 'string', 'max:255'],
                'description' => ['nullable', 'string', 'max:255'],
            ], [], ['name' => 'nom', 'departement' => 'département']);
            if ($validator->fails()) {
                $refusees[] = 'Ligne '.$numero.' : '.implode(' ', $validator->errors()->all());

                continue;
            }
            $donnees = $validator->validated();
            $code = null;
            if (($donnees['departement'] ?? null) !== null) {
                try {
                    $code = $this->departementImport($donnees['departement'], $departements, $admin, $departementsCrees);
                } catch (\Throwable $e) {
                    $refusees[] = 'Ligne '.$numero.' : département « '.$donnees['departement'].' » non créé : '.UserFacingErrors::caught($e);

                    continue;
                }
            }
            $cle = mb_strtolower($donnees['name']);
            $homonymes = $existantes->get($cle, collect());
            $filiere = $code === null
                ? $homonymes->first()
                : ($homonymes->first(fn (Filiere $f) => $f->departement_code === $code) ?? $homonymes->first(fn (Filiere $f) => blank($f->departement_code)));

            try {
                if ($filiere) {
                    // Cellule vide = valeur conservée.
                    $filiere->fill(array_filter(['departement_code' => $code, 'description' => $donnees['description'] ?? null], fn ($v) => $v !== null));
                    if (! $filiere->isDirty()) {
                        $inchangees++;

                        continue;
                    }
                    $filiere->updated_by = $admin;
                    $filiere->save();
                    $misAJour++;
                } else {
                    $existantes->put($cle, $homonymes->push(Filiere::create([
                        'code_filiere' => generate('filiere', 'code_filiere', 50, 'a-zA-Z0-9'),
                        'name' => $donnees['name'],
                        'departement_code' => $code,
                        'description' => $donnees['description'] ?? null,
                        'created_by' => $admin,
                    ])));
                    $crees++;
                }
            } catch (\Throwable $e) {
                $refusees[] = 'Ligne '.$numero.' : '.UserFacingErrors::caught($e);
            }
        }

        return $this->retourImport($crees, $misAJour, $inchangees, $refusees,
            $departementsCrees ? $departementsCrees.' département(s) créé(s).' : '');
    }

    /**
     * Code du département désigné par une cellule de l'import, créé s'il n'existe pas.
     * « UFR Sciences Humaines et Sociales (SHS) » est découpé en nom + abréviation : il retrouve un département
     * enregistré sous l'un ou l'autre, ou en crée un avec ces deux valeurs.
     *
     * @param  array<string, string>  $departements  libellé en minuscules (nom ou abréviation) → code, complété ici
     */
    private function departementImport(string $libelle, array &$departements, ?string $admin, int &$crees): string
    {
        [$nom, $abreviation] = [$libelle, null];
        if (preg_match('/^(.+?)\s*\(([^()]{1,100})\)$/u', $libelle, $m)) {
            [$nom, $abreviation] = [trim($m[1]), trim($m[2])];
        }
        $libelles = array_values(array_unique(array_filter([$libelle, $nom, $abreviation], fn ($v) => $v !== null && $v !== '')));
        foreach ($libelles as $cle) {
            if (isset($departements[mb_strtolower($cle)])) {
                return $departements[mb_strtolower($cle)];
            }
        }

        $departement = Departement::create([
            'code_departement' => generate('departement', 'code_departement', 50, 'a-zA-Z0-9'),
            'name' => $nom,
            'abreviation' => $abreviation,
            'created_by' => $admin,
        ]);
        foreach ($libelles as $cle) {
            $departements[mb_strtolower($cle)] = $departement->code_departement;
        }
        $crees++;

        return $departement->code_departement;
    }

    public function update(Request $request, $id)
    {
        $filiere = Filiere::where('id_filiere', $id)->firstOrFail();
        $validated = $request->validate($this->regles());

        try {
            $validated['updated_by'] = getInfoAdmin()->users->code ?? null;
            $filiere->update($validated);

            return back()->with('success', 'Filière modifiée avec succès.');
        } catch (\Exception $e) {
            return back()->with('error', 'Problème survenu lors de la modification : '.UserFacingErrors::caught($e));
        }
    }

    public function delete(Request $request, $id)
    {
        $filiere = Filiere::where('id_filiere', $id)->firstOrFail();
        if (($this->etudiantsParFiliere()[$filiere->code_filiere] ?? 0) > 0) {
            return back()->with('error', 'Cette filière est suivie par des étudiants : modifiez leur filière avant de la supprimer.');
        }

        try {
            $filiere->delete();

            return back()->with('success', 'Filière supprimée avec succès.');
        } catch (\Exception $e) {
            return back()->with('error', 'Problème survenu lors de la suppression : '.UserFacingErrors::caught($e));
        }
    }

    private function regles(): array
    {
        return [
            'name' => ['required', 'string', 'max:150'],
            'departement_code' => ['nullable', 'string', Rule::exists('departement', 'code_departement')],
            'description' => ['nullable', 'string', 'max:255'],
        ];
    }

    // La filière d'un étudiant est portée par sa demande (demande.filiere_code), pas par la table etudiants.
    private function etudiantsParFiliere()
    {
        return DemandeEtudiant::query()->whereNotNull('filiere_code')->whereHas('etudiant')
            ->selectRaw('filiere_code, count(distinct etudiant_id) as total')->groupBy('filiere_code')->pluck('total', 'filiere_code');
    }
}
