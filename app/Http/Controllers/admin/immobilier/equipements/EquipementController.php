<?php

namespace App\Http\Controllers\admin\immobilier\equipements;

use Illuminate\Http\Request;
use App\Http\Controllers\Controller;
use App\Models\TypeEquipement;
use App\Models\EquipementMouvement;
use App\Models\Equipement;
use App\Models\Chambre;
use App\Services\EquipmentAllocationService;
use Illuminate\Support\Facades\DB;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Str;
use App\Services\AdminAccess;
use App\Services\EquipementAffectationsListe;
use App\Support\SimpleXlsx;
use Carbon\Carbon;
use Inertia\Inertia;

class EquipementController extends Controller
{
    public function index(Request $request, AdminAccess $access, EquipementAffectationsListe $affectations)
    {
        $admin = $request->user('admin');
        // Onglets : catalogue, types d'équipement, et matériel affecté au parc (avec le droit de le consulter).
        $voirAffectations = $access->allows($admin, 'admin.hebergement.equipements.affectations.index');
        $onglet = match (true) {
            $request->query('onglet') === 'types' => 'types',
            $voirAffectations && $request->query('onglet') === 'affectations' => 'affectations',
            default => 'equipements',
        };

        $equipements = $this->catalogueStocks();
        $types = TypeEquipement::orderBy('name')->get();

        // Indicateurs calculés sur tout le catalogue, avant les filtres.
        $stats = [
            'tous' => $equipements->count(),
            'disponible' => $equipements->filter(fn ($e) => $this->statutStock($e) === 'disponible')->count(),
            'faible' => $equipements->filter(fn ($e) => $this->statutStock($e) === 'faible')->count(),
            'rupture' => $equipements->filter(fn ($e) => $this->statutStock($e) === 'rupture')->count(),
        ];

        [$filtres, $recherche, $statut, $type] = $this->filtrerStocks($request, $equipements, $types);

        // Sur l'onglet des affectations, le paramètre `page` est celui de leur liste.
        $page = $onglet === 'affectations' ? 1 : LengthAwarePaginator::resolveCurrentPage();
        $paginees = new LengthAwarePaginator($filtres->forPage($page, 10)->values(), $filtres->count(), 10, $page, [
            'path' => $request->url(),
            'query' => $request->query(),
        ]);

        $url = fn (string $route, array $parametres = []) => $access->allows($admin, $route) ? route($route, $parametres) : null;
        $filtre = fn (string $statut) => route('admin.hebergement.equipements.index', array_filter([
            'statut' => $statut === 'tous' ? null : $statut, 'q' => $recherche ?: null, 'type' => $type ?: null,
        ]));

        return Inertia::render('Admin/Hebergement/Equipements/Index', [
            ...$this->affectationChambres($access, $admin),
            'equipements' => $paginees->through(fn (Equipement $materiel) => [
                ...$this->equipementProps($materiel),
                'urls' => [
                    'mouvements' => $url('admin.hebergement.equipements.mouvements', ['materiel' => $materiel->equipement_id]),
                    'destroy' => $url('admin.hebergement.equipements.destroy', ['materiel' => $materiel->equipement_id]),
                ],
            ]),
            'stats' => $stats,
            'stockTotal' => (float) $equipements->sum('stock_actuel'),
            'filters' => ['statut' => $statut, 'q' => $recherche, 'type' => $type],
            'types' => $types->map(fn ($item) => ['id' => (string) $item->id_type_equipement, 'name' => $item->name])->values(),
            // Onglet « Types d'équipement » (`?onglet=types`) : familles de matériel du catalogue.
            'onglet' => $onglet,
            'typesEquipement' => $this->typesEquipement($types, $url),
            // Onglet « Équipements affectés » (`?onglet=affectations`) : calculé seulement quand il est ouvert.
            'affectations' => $onglet === 'affectations' ? function () use ($affectations, $request) {
                $donnees = $affectations->donnees($request, fn (array $parametres) => route('admin.hebergement.equipements.index', ['onglet' => 'affectations'] + $parametres));
                // Le catalogue est l'onglet voisin : pas de lien vers lui-même.
                $donnees['urls']['catalogue'] = null;

                return $donnees;
            } : null,
            'urls' => [
                'index' => route('admin.hebergement.equipements.index'),
                // Export du catalogue affiché (filtres en cours) : classeur Excel ou PDF à imprimer.
                'exports' => array_filter(collect(['excel', 'pdf'])->mapWithKeys(fn (string $format) => [
                    $format => $url("admin.hebergement.equipements.{$format}", array_filter([
                        'statut' => $statut === 'tous' ? null : $statut,
                        'q' => $recherche,
                        'type' => $type,
                    ], fn ($value) => $value !== null && $value !== '')),
                ])->all()) ?: null,
                'filtres' => collect(['tous', 'disponible', 'faible', 'rupture'])->mapWithKeys(fn ($s) => [$s => $filtre($s)]),
                'onglets' => [
                    'equipements' => route('admin.hebergement.equipements.index'),
                    'types' => route('admin.hebergement.equipements.index', ['onglet' => 'types']),
                    'affectations' => $voirAffectations ? route('admin.hebergement.equipements.index', ['onglet' => 'affectations']) : null,
                ],
                'storeType' => $url('admin.hebergement.parametrage-herb.type-equipement.store'),
                'store' => $url('admin.hebergement.equipements.store'),
                'update' => $url('admin.hebergement.equipements.update'),
                'storeMouvement' => $url('admin.hebergement.equipements.store_mouvement'),
            ],
        ]);
    }


    /**
     * Fenêtre « Entrée ou sortie de stock » : la sortie affecte le matériel aux chambres, proposée seulement
     * avec les droits de mouvement et d'affectation (catalogue et historique d'un équipement).
     *
     * @return array{canAllocate: bool, chambres: \Illuminate\Support\Collection|array}
     */
    private function affectationChambres(AdminAccess $access, ?\App\Models\User $admin): array
    {
        $canAllocate = $access->allows($admin, 'admin.hebergement.equipements.store_mouvement')
            && $access->allows($admin, 'admin.hebergement.equipements.affectations.store');

        return [
            'canAllocate' => $canAllocate,
            'chambres' => $canAllocate ? Chambre::with(['cite', 'batiment'])
                ->whereNotNull('numero_chambre')->orderBy('numero_chambre')->get()
                ->filter(fn (Chambre $room) => $room->cite && $room->batiment && $room->batiment->cite_id === $room->cite_id)
                ->map(fn (Chambre $room) => [
                    'value' => (string) $room->getKey(),
                    'label' => implode(' · ', [$room->cite->name, $room->batiment->name ?: $room->batiment->code, 'Chambre '.$room->numero_chambre]),
                ])->values() : [],
        ];
    }

    /** Types d'équipement avec le nombre d'équipements du catalogue qui les utilisent (la suppression est alors refusée). */
    private function typesEquipement(\Illuminate\Support\Collection $types, \Closure $url): array
    {
        $utilisations = Equipement::query()->whereNotNull('type_equipement_id')
            ->selectRaw('type_equipement_id, count(*) as total')->groupBy('type_equipement_id')->pluck('total', 'type_equipement_id');

        return $types->map(fn (TypeEquipement $type) => [
            'id' => (string) $type->id_type_equipement,
            'name' => $type->name,
            'description' => $type->description ?: null,
            'equipements' => (int) ($utilisations[$type->id_type_equipement] ?? 0),
            'urls' => [
                'update' => $url('admin.hebergement.parametrage-herb.type-equipement.update', ['id' => $type->id_type_equipement]),
                'destroy' => $url('admin.hebergement.parametrage-herb.type-equipement.destroy', ['id' => $type->id_type_equipement]),
            ],
        ])->values()->all();
    }

    public function pdf(Request $request, AdminAccess $access)
    {
        return $this->exporterStocks($request, $access, 'pdf');
    }

    public function excel(Request $request, AdminAccess $access)
    {
        return $this->exporterStocks($request, $access, 'excel');
    }

    /**
     * Export du catalogue affiché (statut, type et recherche en cours) : classeur Excel téléchargé,
     * ou PDF à imprimer ouvert dans le navigateur (vue `pdf.liste-provisoire`, A4 paysage).
     */
    private function exporterStocks(Request $request, AdminAccess $access, string $format)
    {
        abort_unless($access->allows($request->user('admin'), "admin.hebergement.equipements.{$format}"), 403);

        $types = TypeEquipement::orderBy('name')->get();
        [$stocks] = $this->filtrerStocks($request, $this->catalogueStocks(), $types);
        $quantite = fn ($valeur) => rtrim(rtrim(number_format((float) $valeur, 2, ',', ' '), '0'), ',');
        $lignes = $stocks->map(fn (Equipement $materiel, int $index) => [
            $index + 1,
            $materiel->name,
            $materiel->type_equipement?->name,
            $quantite($materiel->stock_initial),
            $quantite($materiel->stock_actuel),
            $quantite($materiel->threshold),
            match ($this->statutStock($materiel)) {
                'rupture' => 'En rupture',
                'faible' => 'Stock faible',
                default => 'Stock suffisant',
            },
        ])->all();
        $entetes = ['N°', 'Équipement', 'Type', 'Stock initial', 'Stock disponible', 'Seuil d’alerte', 'Statut'];

        if ($format === 'excel') {
            $classeur = SimpleXlsx::download('liste-des-stocks.xlsx', 'Stocks', $entetes, $lignes);
            $classeur->headers->set('Cache-Control', 'private, no-store');

            return $classeur;
        }

        return \Barryvdh\DomPDF\Facade\Pdf::loadView('pdf.liste-provisoire', [
            'titre' => 'Liste des stocks',
            'campagne' => null,
            'pied' => 'Stock disponible total de la sélection : '.$quantite($stocks->sum('stock_actuel')).' unité(s).',
            'resume' => 'équipement(s)',
            'entetes' => $entetes,
            'lignes' => $lignes,
            'vide' => 'Aucun équipement pour les filtres sélectionnés.',
        ])->setPaper('a4', 'landscape')->stream('liste-des-stocks.pdf')
            ->header('Cache-Control', 'private, no-store');
    }

    private function catalogueStocks(): \Illuminate\Support\Collection
    {
        // Les mouvements sont chargés d'avance : stock_actuel les lit pour chaque équipement.
        return Equipement::with(['type_equipement', 'mouvements'])->orderBy('name')->get()
            ->each(function ($materiel) {
                $this->enrichirAvecStock($materiel);
            });
    }

    private function filtrerStocks(Request $request, \Illuminate\Support\Collection $equipements, \Illuminate\Support\Collection $types): array
    {
        $recherche = trim((string) $request->query('q', ''));
        $statut = in_array($request->query('statut'), ['disponible', 'faible', 'rupture'], true) ? $request->query('statut') : 'tous';
        $type = $types->contains('id_type_equipement', $request->query('type')) ? (string) $request->query('type') : '';

        $normaliser = fn ($texte) => mb_strtolower(Str::ascii((string) $texte));
        $filtres = $equipements
            ->when($statut !== 'tous', fn ($liste) => $liste->filter(fn ($e) => $this->statutStock($e) === $statut))
            ->when($type !== '', fn ($liste) => $liste->where('type_equipement_id', $type))
            ->when($recherche !== '', fn ($liste) => $liste->filter(fn ($e) => str_contains(
                $normaliser($e->name.' '.($e->type_equipement->name ?? '')), $normaliser($recherche)
            )))
            ->values();

        return [$filtres, $recherche, $statut, $type];
    }


    public function mouvements(Request $request, AdminAccess $access, Equipement $materiel)
    {
        $materiel->load(['type_equipement', 'mouvements']);
        $this->enrichirAvecStock($materiel);

        $tous = $materiel->mouvements;
        $stats = [
            'tous' => $tous->count(),
            'entry' => $tous->where('type', 'entry')->count(),
            'exit' => $tous->where('type', 'exit')->count(),
            'entrees' => (float) $tous->where('type', 'entry')->sum('quantity'),
            'sorties' => (float) $tous->where('type', 'exit')->sum('quantity'),
            'dernier' => $tous->max('created_at'),
        ];

        $type = in_array($request->query('type'), ['entry', 'exit'], true) ? $request->query('type') : 'tous';
        $admin = $request->user('admin');
        $url = fn (string $route, array $parametres = []) => $access->allows($admin, $route) ? route($route, $parametres) : null;

        $mouvements = $materiel->mouvements()
            ->with('createdBy')
            ->when($type !== 'tous', fn ($query) => $query->where('type', $type))
            ->latest()
            ->paginate(15)
            ->withQueryString();
        $motifs = EquipmentAllocationService::motifsLisibles($mouvements->getCollection()->pluck('reason'));

        return Inertia::render('Admin/Hebergement/Equipements/Historique', [
            ...$this->affectationChambres($access, $admin),
            'equipement' => [...$this->equipementProps($materiel), 'reference' => $materiel->reference],
            'stats' => [...$stats, 'dernier' => $stats['dernier'] ? Carbon::parse($stats['dernier'])->toDateString() : null],
            'type' => $type,
            'mouvements' => $mouvements->through(fn (EquipementMouvement $mouvement) => [
                    'id' => (string) $mouvement->equipement_mouvement_id,
                    'date' => $mouvement->created_at?->format('Y-m-d H:i'),
                    'type' => $mouvement->type,
                    'quantite' => (float) $mouvement->quantity,
                    'motif' => $motifs[$mouvement->reason] ?? $mouvement->reason,
                    'auteur' => $mouvement->createdBy->name ?? null,
                ]),
            'urls' => [
                'catalogue' => $url('admin.hebergement.equipements.index'),
                'storeMouvement' => $url('admin.hebergement.equipements.store_mouvement'),
                'filtres' => collect(['tous', 'entry', 'exit'])->mapWithKeys(fn ($filtre) => [$filtre => route('admin.hebergement.equipements.mouvements', array_filter([
                    'materiel' => $materiel->equipement_id, 'type' => $filtre === 'tous' ? null : $filtre,
                ]))]),
            ],
        ]);
    }


    public function storeMouvement(Request $request, AdminAccess $access, EquipmentAllocationService $service)
    {
        $data = $request->validate([
            'equipement_id' => 'required|string|max:150',
            'type' => 'required|in:entry,exit',
            'quantite' => 'exclude_if:type,exit|required|numeric|min:0.01',
            'motif' => 'nullable|string|max:255',
            'etat' => 'exclude_unless:type,exit|required|in:bon,moyen,defectueux',
            'toutes_chambres' => 'exclude_unless:type,exit|sometimes|boolean',
            'destinations' => 'exclude_unless:type,exit|exclude_if:toutes_chambres,true|required|array|min:1|max:100',
            'destinations.*' => 'required|array:chambre_id,quantite',
            'destinations.*.chambre_id' => 'required|string|max:150|distinct',
            'destinations.*.quantite' => 'required|integer|min:1|max:1000000',
        ], [
            'destinations.required' => 'Ajoutez au moins une chambre.',
            'destinations.*.chambre_id.distinct' => 'Sélectionnez cette chambre une seule fois.',
        ]);

        $admin = $request->user('admin');
        if ($data['type'] === 'exit') {
            abort_unless($access->allows($admin, 'admin.hebergement.equipements.affectations.store'), 403);
            if ($request->boolean('toutes_chambres')) {
                $count = $service->allocateToAvailableRooms($data['equipement_id'], $data['etat'], $data['motif'] ?? null, $admin?->getKey());

                return back()->with('success', "Affectation groupée enregistrée pour $count chambre(s).");
            }

            $service->allocateToRooms($data['equipement_id'], $data['destinations'], $data['etat'], $data['motif'] ?? null, $admin?->getKey());

            return back()->with('success', 'Sortie enregistrée et équipements affectés aux chambres.');
        }

        DB::transaction(function () use ($data, $service, $admin) {
            $equipment = Equipement::whereKey($data['equipement_id'])->lockForUpdate()->firstOrFail();
            $service->movement($equipment, 'entry', (float) $data['quantite'], $data['motif'] ?? null, $admin?->getKey());
        });

        return back()->with('success', 'Mouvement enregistré avec succès.');
    }


    public function destroy(Equipement $materiel)
    {
//dd($id);
        try {
            // return back()->with('errors',$id);
           // $materiel = Materiel::findOrFail($id);
            //dd( $materiel);
            // Vérifier s'il reste du stock
            if ($materiel->stock_actuel > 0) {

                return back()->withErrors(['error' =>"Impossible de supprimer: stock restant existant"]);
            }

            // Vérifier les mouvements associés
            if ($materiel->mouvements()->exists()) {

                return back()->withErrors(['error' =>"Supprimez d'abord les mouvements associés"]);
            }

            $materiel->delete();

            // Le formulaire de la page est un POST classique : on revient à la liste avec un message.
            return request()->expectsJson()
                ? response()->json(['success' => "Equipement supprimé avec succès!"], 200)
                : back()->with('success', 'Équipement supprimé avec succès.');

        } catch (\Exception $th) {
            report($th);
            return request()->expectsJson()
                ? response()->json(['errors' => "Erreur survenue lors de la suppression."], 400)
                : back()->withErrors(['error' => 'Erreur survenue lors de la suppression.']);
        }


    }

    public function store(Request $request)
    {
        // Validation hors du try : les erreurs de saisie reviennent champ par champ au formulaire.
        $validated = $request->validate([
            'type_equipement_id' => 'required|string|exists:type_equipement,id_type_equipement',
            'name' => 'required|string|max:150',
            'stock_initial' => 'required|integer|min:0',
            'prix' => 'nullable|numeric|min:0',
            'threshold' => 'required|integer|min:0',
            'date_reception' => 'nullable|date',
            'photo' => 'nullable|file|mimes:jpg,jpeg,png,gif|max:10240',
        ]);
        unset($validated['photo']);

        try {
            $acteur = getInfoAdmin()->users->id_user;
            // Photo facultative : le helper `upload` lit $_FILES['photo'] et plante si aucun fichier n'est envoyé.
            $photo = $request->hasFile('photo') ? upload('equipement', 'png', $request, 'photo') : null;

            \Illuminate\Support\Facades\DB::transaction(function () use ($validated, $photo, $acteur) {
                $equipement = Equipement::create([
                    ...$validated,
                    'prix' => $validated['prix'] ?? 0,
                    'stock_actuel' => $validated['stock_initial'],
                    'photo' => $photo,
                    'created_by' => $acteur,
                ]);

                if ($validated['stock_initial'] > 0) {
                    $equipement->mouvements()->create([
                        'type' => 'entry',
                        'quantity' => $validated['stock_initial'],
                        'reason' => 'Entrée de stock initiale',
                        'created_by' => $acteur,
                    ]);
                }
            });

            return back()->with('success', 'Équipement enregistré avec succès.');
        } catch (\Exception $e) {
            return back()->withInput()->withErrors(['error' => 'Problème survenu lors de l\'enregistrement : ' . \App\Support\UserFacingErrors::caught($e)]);
        }
    }

    public function update(Request $request)
    {
        $validated = $request->validate([
            'equipement_id' => 'required|string',
            'threshold' => 'required|integer|min:0',
            'name' => 'sometimes|required|string|max:150',
            'type_equipement_id' => 'required|string|exists:type_equipement,id_type_equipement',
            'photo' => 'nullable|file|mimes:jpg,jpeg,png,gif|max:10240',
        ]);
        unset($validated['equipement_id'], $validated['photo']);

        try {
            $equipement = Equipement::where('equipement_id', $request['equipement_id'])->firstOrFail();

            $validated['photo'] = $request->hasFile('photo') ?  update('equipement', $equipement->photo,'png',$request,'photo') : $equipement->photo;

            $equipement->update($validated);
            return back()->with('success', 'Équipement modifié avec succès.');
        } catch (\Exception $e) {
            return back()->withInput()->withErrors(['error' => 'Problème survenu lors de la modification : ' . \App\Support\UserFacingErrors::caught($e)]);
        }
    }

    /** Colonnes d'un équipement envoyées aux pages React (catalogue et historique). */
    private function equipementProps(Equipement $materiel): array
    {
        return [
            'id' => (string) $materiel->equipement_id,
            'name' => $materiel->name,
            'type' => $materiel->type_equipement->name ?? null,
            'type_id' => $materiel->type_equipement_id ? (string) $materiel->type_equipement_id : null,
            'photo' => $materiel->photo ?: null,
            'stock_initial' => (float) $materiel->stock_initial,
            'stock_actuel' => (float) $materiel->stock_actuel,
            'threshold' => (float) $materiel->threshold,
            'statut' => $this->statutStock($materiel),
        ];
    }

    private function enrichirAvecStock(Equipement $materiel): void
    {
        $materiel->setStockStatus();
    }

    /** Clé du statut de stock (mêmes seuils que Equipement::setStockStatus()). */
    private function statutStock(Equipement $materiel): string
    {
        return match ($materiel->stock_status['text'] ?? 'Disponible') {
            'Rupture' => 'rupture',
            'Stock faible' => 'faible',
            default => 'disponible',
        };
    }




}