<?php

namespace App\Http\Controllers\admin\immobilier\parametrage\type_chambre;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Http\Controllers\admin\immobilier\parametrage\ReferentielInertia;
use App\Models\CategorieEquipementBase;
use App\Models\Chambre;
use App\Models\EquipementBase;
use App\Models\TypeChambre;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

class TypeChambreController extends Controller
{
    use ReferentielInertia;

    /**
     * Équipements proposés avant leur paramétrage (onglet « Équipements de base », table `equipements_base`) :
     * repli tant que la migration n'est pas passée.
     */
    public const EQUIPEMENTS = ['Chaise', 'Table', 'Courant', 'Eau', 'Cuisine', 'Placard', 'Matelas', 'Prise', 'Douche', 'WC', 'Climatiseur', 'Ventilateur'];

    private const MESSAGES_LITS = [
        'nb_lits.required' => 'Renseignez le nombre de lits.',
        'nb_lits.integer' => 'Le nombre de lits doit être un nombre entier.',
        'nb_lits.min' => 'Le nombre de lits doit être compris entre 1 et 3.',
        'nb_lits.max' => 'Le nombre de lits doit être compris entre 1 et 3.',
    ];

    /**
     * Types de chambre (onglet « Types de chambre ») et équipements de base proposés dans leur formulaire
     * (onglet « Équipements de base », `?onglet=equipements`).
     */
    public function index(Request $request)
    {
        $url = $this->urlSiAutorise($request);
        $query = TypeChambre::query()->orderBy('name');
        $q = $this->rechercher($request, $query);
        // Seules les chambres numérotées sont des chambres réelles (les autres sont des gabarits de niveau).
        $chambres = Chambre::query()->whereNotNull('numero_chambre')->selectRaw('type_chambre_id, count(*) as total')->groupBy('type_chambre_id')->pluck('total', 'type_chambre_id');
        $total = TypeChambre::count();

        return Inertia::render('Admin/Hebergement/Parametrage/TypesChambre', [
            'types' => $query->paginate(10)->withQueryString()->through(fn (TypeChambre $type) => [
                'id' => (string) $type->id_type_chambre,
                'name' => $type->name,
                'description' => $type->description === '—' ? null : $type->description,
                'superficie' => $type->superficie !== null ? (int) $type->superficie : null,
                'montant' => (int) $type->montant,
                'nb_lits' => $type->nombreLits(),
                // Caution et avance ne dépendent plus du type de chambre mais du type de demande :
                // elles se paramètrent dans les critères de la campagne (admission, réadmission).
                // Stocké en JSON {"Chaise":"Chaise", …} : seules les clés cochées comptent.
                'equipements' => EquipementBase::coches($type->equipement),
                'chambres' => (int) ($chambres[$type->id_type_chambre] ?? 0),
                'urls' => [
                    'update' => $url('admin.hebergement.parametrage-herb.type-chambre.update', $type->id_type_chambre),
                    'destroy' => $url('admin.hebergement.parametrage-herb.type-chambre.destroy', $type->id_type_chambre),
                ],
            ]),
            'stats' => [
                'total' => $total,
                'chambres' => (int) $chambres->only(TypeChambre::pluck('id_type_chambre')->all())->sum(),
                'loyer_min' => $total ? (int) TypeChambre::min('montant') : null,
                'loyer_max' => $total ? (int) TypeChambre::max('montant') : null,
            ],
            'equipementsDisponibles' => $this->tableEquipements()
                ? $this->listeEquipements()->pluck('libelle')->values()
                : self::EQUIPEMENTS,
            // Catégorie de chaque équipement proposé (libellé => catégorie, null : sans catégorie) : regroupe les cases
            // du formulaire. Vide tant que les catégories ne sont pas en place.
            'categoriesEquipements' => $this->tableCategories()
                ? (object) $this->listeEquipements()->mapWithKeys(fn (EquipementBase $e) => [$e->libelle => $e->categorie?->libelle])->all()
                : (object) [],
            'equipementsBase' => $this->equipementsBase($url),
            'categoriesEquipementBase' => $this->categoriesEquipementBase($url),
            'onglet' => $request->query('onglet') === 'equipements' ? 'equipements' : 'types',
            'filters' => ['q' => $q],
            'urls' => [
                'index' => route('admin.hebergement.parametrage-herb.type-chambre.index'),
                'store' => $url('admin.hebergement.parametrage-herb.type-chambre.store'),
                'equipement_store' => $this->tableEquipements() ? $url('admin.hebergement.parametrage-herb.type-chambre.equipements.store') : null,
                'categorie_store' => $this->tableCategories() ? $url('admin.hebergement.parametrage-herb.type-chambre.categories.store') : null,
            ],
        ]);
    }

    /**
     * Enregistrer un nouveau type de chambre
     */
    public function store(Request $request)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:100',
            'description' => 'nullable|string',
            'montant' => 'nullable|integer',
            'superficie' => 'nullable|integer',
            'nb_lits' => 'required|integer|min:1|max:3',
            'equipement' => 'sometimes|array',
        ], self::MESSAGES_LITS);

        if(isset($validated['equipement'])){
            $validated['equipement'] = json_encode($validated['equipement']);
        }

        TypeChambre::create($validated);

        return back()->with('success', 'Type de chambre créé avec succès !');
    }

    /**
     * Mettre à jour un type de chambre
     */
    public function update(Request $request, $id)
    {
        $typeChambre = TypeChambre::findOrFail($id);

        $validated = $request->validate([
            'name' => 'required|string|max:100',
            'description' => 'nullable|string',
            'montant' => 'nullable|integer',
            'superficie' => 'nullable|integer',
            'nb_lits' => 'required|integer|min:1|max:3',
            'equipement' => 'sometimes|array',
        ], self::MESSAGES_LITS);

        if(isset($validated['equipement'])){
            $validated['equipement'] = json_encode($validated['equipement']);
        }

        $typeChambre->update($validated);

        return back()->with('success', 'Type de chambre modifié avec succès !');
    }

    /**
     * Supprimer un type de chambre
     */
    public function destroy($id)
    {
        $typeChambre = TypeChambre::findOrFail($id);
        $typeChambre->delete();

        return back()->with('success', 'Type de chambre supprimé avec succès !');
    }

    private function tableEquipements(): bool
    {
        return Schema::hasTable('equipements_base');
    }

    /** Catégories en place (migration `2026_12_18_000009_create_categories_equipement_base.php`). */
    private function tableCategories(): bool
    {
        return $this->tableEquipements() && Schema::hasTable('categories_equipement_base') && Schema::hasColumn('equipements_base', 'categorie_id');
    }

    /** Équipements de base par catégorie (sans catégorie en dernier) puis par libellé. */
    private function listeEquipements(): Collection
    {
        $equipements = EquipementBase::query()->orderBy('libelle')->get();
        if (! $this->tableCategories()) {
            return $equipements;
        }
        $equipements->load('categorie');

        return $equipements->sortBy(fn (EquipementBase $e) => [$e->categorie ? 0 : 1, mb_strtolower(\Illuminate\Support\Str::ascii((string) $e->categorie?->libelle)), mb_strtolower(\Illuminate\Support\Str::ascii($e->libelle))])->values();
    }

    /** Nombre de types de chambre qui ont coché chaque équipement (clé de comparaison du libellé). */
    private function utilisationsEquipements(): array
    {
        $utilisations = [];
        foreach (TypeChambre::pluck('equipement') as $json) {
            foreach (array_unique(array_map(fn ($libelle) => EquipementBase::cle($libelle), EquipementBase::coches($json))) as $cle) {
                $utilisations[$cle] = ($utilisations[$cle] ?? 0) + 1;
            }
        }

        return $utilisations;
    }

    /** Équipements de base avec leur catégorie et le nombre de types de chambre qui les ont cochés. */
    private function equipementsBase(\Closure $url): array
    {
        if (! $this->tableEquipements()) {
            return [];
        }
        $utilisations = $this->utilisationsEquipements();
        $categories = $this->tableCategories();

        return $this->listeEquipements()->map(fn (EquipementBase $equipement) => [
            'id' => $equipement->id_equipement_base,
            'libelle' => $equipement->libelle,
            'categorie_id' => $categories ? $equipement->categorie_id : null,
            'categorie' => $categories ? $equipement->categorie?->libelle : null,
            'types' => $utilisations[$equipement->cle] ?? 0,
            'updated_at' => $equipement->updated_at?->format('Y-m-d H:i'),
            'urls' => [
                'update' => $url('admin.hebergement.parametrage-herb.type-chambre.equipements.update', $equipement->id_equipement_base),
                'destroy' => $url('admin.hebergement.parametrage-herb.type-chambre.equipements.destroy', $equipement->id_equipement_base),
            ],
        ])->values()->all();
    }

    /** Catégories enregistrées avec le nombre d'équipements de base qu'elles regroupent. */
    private function categoriesEquipementBase(\Closure $url): array
    {
        if (! $this->tableCategories()) {
            return [];
        }

        return CategorieEquipementBase::withCount('equipements')->orderBy('libelle')->get()->map(fn (CategorieEquipementBase $categorie) => [
            'id' => $categorie->id_categorie,
            'libelle' => $categorie->libelle,
            'equipements' => (int) $categorie->equipements_count,
            'urls' => [
                'update' => $url('admin.hebergement.parametrage-herb.type-chambre.categories.update', $categorie->id_categorie),
                'destroy' => $url('admin.hebergement.parametrage-herb.type-chambre.categories.destroy', $categorie->id_categorie),
            ],
        ])->values()->all();
    }

    public function storeEquipement(Request $request)
    {
        $data = $this->validerEquipement($request);
        EquipementBase::create([...$data, 'created_by' => getInfoAdmin()->users->id_user ?? null]);

        return back()->with('success', 'L’équipement de base a été ajouté.');
    }

    /**
     * Modifie le libellé et la catégorie ; les types de chambre qui avaient coché l'ancien libellé reçoivent le nouveau
     * (le libellé est la clé du JSON `type_chambre.equipement`).
     */
    public function updateEquipement(Request $request, string $equipement)
    {
        $equipement = EquipementBase::findOrFail($equipement);
        $data = $this->validerEquipement($request, $equipement);
        $ancien = $equipement->cle;

        DB::transaction(function () use ($equipement, $data, $ancien) {
            $equipement->update([...$data, 'updated_by' => getInfoAdmin()->users->id_user ?? null]);
            TypeChambre::query()->whereNotNull('equipement')->get(['id_type_chambre', 'equipement'])
                ->each(function (TypeChambre $type) use ($ancien, $equipement) {
                    $coches = EquipementBase::coches($type->equipement);
                    if (! collect($coches)->contains(fn ($libelle) => EquipementBase::cle($libelle) === $ancien)) {
                        return;
                    }
                    $libelles = collect($coches)
                        ->map(fn ($libelle) => EquipementBase::cle($libelle) === $ancien ? $equipement->libelle : $libelle)
                        ->unique()->values();
                    TypeChambre::whereKey($type->id_type_chambre)->update([
                        'equipement' => json_encode($libelles->mapWithKeys(fn ($libelle) => [$libelle => $libelle])->all(), JSON_UNESCAPED_UNICODE),
                    ]);
                });
        });

        return back()->with('success', 'L’équipement de base a été modifié.');
    }

    /** Retire l'équipement de la liste proposée ; les types de chambre qui l'avaient coché le conservent. */
    public function destroyEquipement(string $equipement)
    {
        EquipementBase::findOrFail($equipement)->delete();

        return back()->with('success', 'L’équipement de base a été supprimé.');
    }

    /** Libellé et catégorie (facultative, parmi les catégories enregistrées). */
    private function validerEquipement(Request $request, ?EquipementBase $equipement = null): array
    {
        $categories = $this->tableCategories();
        $data = $request->validate([
            'libelle' => 'required|string|max:100',
            ...($categories ? ['categorie_id' => 'nullable|string|exists:categories_equipement_base,id_categorie'] : []),
        ], [
            'libelle.required' => 'Renseignez le libellé de l’équipement.',
            'libelle.string' => 'Le libellé de l’équipement n’est pas valide.',
            'libelle.max' => 'Le libellé ne doit pas dépasser 100 caractères.',
            'categorie_id.exists' => 'Cette catégorie n’existe plus : choisissez-en une autre.',
        ]);
        $data['libelle'] = EquipementBase::nettoyer($data['libelle']);
        if ($data['libelle'] === '') {
            throw ValidationException::withMessages(['libelle' => 'Renseignez le libellé de l’équipement.']);
        }
        if ($categories) {
            $data['categorie_id'] = ($data['categorie_id'] ?? '') ?: null;
        }
        $doublon = EquipementBase::where('cle', EquipementBase::cle($data['libelle']))
            ->when($equipement, fn ($q) => $q->whereKeyNot($equipement->id_equipement_base))->exists();
        if ($doublon) {
            throw ValidationException::withMessages(['libelle' => 'Cet équipement existe déjà.']);
        }

        return $data;
    }

    public function storeCategorie(Request $request)
    {
        CategorieEquipementBase::create([...$this->validerCategorie($request), 'created_by' => getInfoAdmin()->users->id_user ?? null]);

        return back()->with('success', 'La catégorie a été ajoutée.');
    }

    public function updateCategorie(Request $request, string $categorie)
    {
        $categorie = CategorieEquipementBase::findOrFail($categorie);
        $categorie->update([...$this->validerCategorie($request, $categorie), 'updated_by' => getInfoAdmin()->users->id_user ?? null]);

        return back()->with('success', 'La catégorie a été modifiée.');
    }

    /** Supprime la catégorie ; ses équipements restent proposés, sans catégorie. */
    public function destroyCategorie(string $categorie)
    {
        $categorie = CategorieEquipementBase::findOrFail($categorie);
        DB::transaction(function () use ($categorie) {
            EquipementBase::where('categorie_id', $categorie->id_categorie)->update(['categorie_id' => null]);
            $categorie->delete();
        });

        return back()->with('success', 'La catégorie a été supprimée.');
    }

    private function validerCategorie(Request $request, ?CategorieEquipementBase $categorie = null): array
    {
        $data = $request->validate([
            'libelle' => 'required|string|max:100',
        ], [
            'libelle.required' => 'Renseignez le nom de la catégorie.',
            'libelle.string' => 'Le nom de la catégorie n’est pas valide.',
            'libelle.max' => 'Le nom ne doit pas dépasser 100 caractères.',
        ]);
        $data['libelle'] = EquipementBase::nettoyer($data['libelle']);
        if ($data['libelle'] === '') {
            throw ValidationException::withMessages(['libelle' => 'Renseignez le nom de la catégorie.']);
        }
        $doublon = CategorieEquipementBase::where('cle', EquipementBase::cle($data['libelle']))
            ->when($categorie, fn ($q) => $q->whereKeyNot($categorie->id_categorie))->exists();
        if ($doublon) {
            throw ValidationException::withMessages(['libelle' => 'Cette catégorie existe déjà.']);
        }

        return $data;
    }

    // NOTE: Les méthodes create() et edit() ont été supprimées car on utilise des modals
}