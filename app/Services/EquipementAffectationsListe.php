<?php

namespace App\Services;

use App\Models\Batiment;
use App\Models\Chambre;
use App\Models\Cite;
use App\Models\Equipement;
use App\Models\EquipementAffectation;
use Illuminate\Http\Request;

/**
 * Liste du matériel affecté au parc (cités, bâtiments, chambres) : onglet « Équipements affectés »
 * de « Gestion de stocks » et PDF des affectations.
 */
class EquipementAffectationsListe
{
    public const STATUTS = ['actives', 'retournees', 'a_reparer'];

    public const ETATS = ['bon', 'moyen', 'defectueux'];

    public function __construct(private readonly AdminAccess $access) {}

    /**
     * Requête filtrée (cité, bâtiment, chambre, statut, état du matériel, recherche sur le nom de l'équipement).
     *
     * @return array{0: \Illuminate\Database\Eloquent\Builder, 1: array, 2: string, 3: string}
     */
    public function filtrer(Request $request): array
    {
        $filters = $request->validate([
            'cite_id' => 'nullable|string', 'batiment_id' => 'nullable|string', 'chambre_id' => 'nullable|string',
            'statut' => 'nullable|string', 'etat' => 'nullable|string', 'q' => 'nullable|string|max:100',
        ]);
        $statut = in_array($filters['statut'] ?? null, self::STATUTS, true) ? $filters['statut'] : 'actives';
        $recherche = trim($filters['q'] ?? '');
        // Un état inconnu est ignoré (liste non filtrée) plutôt que de bloquer la page.
        $filters['etat'] = in_array($filters['etat'] ?? null, self::ETATS, true) ? $filters['etat'] : null;

        $query = EquipementAffectation::with(['equipement', 'cite', 'batiment', 'chambre'])->latest();
        foreach (['cite_id', 'batiment_id', 'chambre_id'] as $key) {
            if (! empty($filters[$key])) {
                $query->where($key, $filters[$key]);
            }
        }
        match ($statut) {
            'retournees' => $query->whereNotNull('returned_at'),
            'a_reparer' => $query->whereNull('returned_at')->where('etat', '!=', 'bon'),
            default => $query->whereNull('returned_at'),
        };
        if ($filters['etat']) {
            $query->where('etat', $filters['etat']);
        }
        if ($recherche !== '') {
            $query->whereHas('equipement', fn ($q) => $q->where('name', 'like', '%'.$recherche.'%'));
        }

        return [$query, $filters, $statut, $recherche];
    }

    /**
     * Données de la liste (affectations paginées, indicateurs, listes de choix et liens).
     * `$lien(array $parametres)` construit l'URL de la liste qui affiche ces données (page ou onglet).
     */
    public function donnees(Request $request, callable $lien): array
    {
        [$query, $filters, $statut, $recherche] = $this->filtrer($request);

        $actives = EquipementAffectation::whereNull('returned_at');
        $equipements = Equipement::with('mouvements')->orderBy('name')->get();
        $admin = $request->user('admin');
        $url = fn (string $route, array $parametres = []) => $this->access->allows($admin, $route) ? route($route, $parametres) : null;
        $parametres = array_filter(['q' => $recherche ?: null, 'cite_id' => $filters['cite_id'] ?? null, 'etat' => $filters['etat']]);

        return [
            'affectations' => $query->paginate(15)->withQueryString()->through(fn (EquipementAffectation $item) => [
                'id' => (string) $item->id,
                'equipement' => $item->equipement?->name,
                'notes' => $item->notes,
                'cite' => $item->cite?->name ?? $item->cite_id,
                'batiment' => $item->batiment_id ? ($item->batiment?->name ?? $item->batiment?->code ?? 'Bâtiment') : null,
                'chambre' => $item->chambre_id ? ($item->chambre?->numero_chambre ?? $item->chambre_id) : null,
                'quantite' => (int) $item->quantite,
                'etat' => $item->etat,
                'retourne_le' => $item->returned_at?->format('Y-m-d H:i'),
                'affecte_le' => $item->created_at?->toDateString(),
                'urls' => $item->returned_at ? ['update' => null, 'retour' => null] : [
                    'update' => $url('admin.hebergement.equipements.affectations.update', ['affectation' => $item->id]),
                    'retour' => $url('admin.hebergement.equipements.affectations.retour', ['affectation' => $item->id]),
                ],
            ]),
            'equipements' => $equipements->map(fn (Equipement $equipement) => [
                'id' => (string) $equipement->equipement_id,
                'name' => $equipement->name,
                'stock' => max(0, (int) $equipement->stock_actuel),
            ])->values(),
            'cites' => Cite::orderBy('name')->get()->map(fn ($cite) => ['id' => (string) $cite->id_cite, 'name' => $cite->name])->values(),
            'batiments' => Batiment::all()->map(fn ($batiment) => [
                'id' => (string) $batiment->id_batiment,
                'name' => $batiment->name ?? $batiment->code ?? (string) $batiment->id_batiment,
                'cite_id' => (string) $batiment->cite_id,
            ])->values(),
            'chambres' => Chambre::with(['equipementAffectations' => fn ($query) => $query->whereNull('returned_at')])
                ->whereNotNull('numero_chambre')->get()->map(fn ($chambre) => [
                    'id' => (string) $chambre->id_chambre,
                    'numero' => (string) $chambre->numero_chambre,
                    'batiment_id' => (string) $chambre->batiment_id,
                    'cite_id' => (string) $chambre->cite_id,
                    'equipements' => $chambre->equipementAffectations->pluck('equipement_id')->map(fn ($id) => (string) $id)->unique()->values(),
                ])->values(),
            'statut' => $statut,
            'filters' => ['q' => $recherche, 'cite_id' => (string) ($filters['cite_id'] ?? ''), 'etat' => (string) $filters['etat']],
            'stats' => [
                'actives' => (clone $actives)->count(),
                'unites' => (int) (clone $actives)->sum('quantite'),
                'retournees' => EquipementAffectation::whereNotNull('returned_at')->count(),
                'a_reparer' => (clone $actives)->where('etat', '!=', 'bon')->count(),
                'defectueux' => (clone $actives)->where('etat', 'defectueux')->count(),
                'magasin' => (float) $equipements->sum(fn ($equipement) => max(0, $equipement->stock_actuel)),
            ],
            'urls' => [
                'index' => $lien([]),
                'catalogue' => $url('admin.hebergement.equipements.index'),
                // Export de la liste affichée (filtres en cours) : classeur Excel ou PDF à imprimer.
                'exports' => array_filter(collect(['excel', 'pdf'])->mapWithKeys(fn (string $format) => [
                    $format => $url("admin.hebergement.equipements.affectations.{$format}", array_replace($filters, [
                        'statut' => $statut,
                        'q' => $recherche !== '' ? $recherche : null,
                    ])),
                ])->all()) ?: null,
                'store' => $url('admin.hebergement.equipements.affectations.store'),
                'filtres' => collect(['actives', 'a_reparer', 'retournees'])->mapWithKeys(fn ($filtre) => [
                    $filtre => $lien($parametres + ['statut' => $filtre]),
                ]),
            ],
        ];
    }
}
