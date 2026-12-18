<?php

namespace App\Services;

use App\Models\AssignationChambre;
use App\Models\Chambre;
use App\Models\EquipementBase;
use App\Models\Etudiant;
use App\Models\OrdreTravail;
use Illuminate\Support\Collection;

/**
 * Props de la page React « Ma chambre » de l'espace étudiant (Etudiant/MaChambre).
 * Chambre de l'assignation confirmée (active, sinon la prochaine), équipements (de base du type de chambre puis
 * affectés), colocataires et derniers signalements. Seules les valeurs affichées sont envoyées, déjà formatées.
 */
class EtudiantChambre
{
    public function __construct(private EquipementsChambreEdl $equipementsFournis) {}

    /** États des affectations d'équipement (EquipmentAllocationController) : libellé et variante du badge. */
    private const ETATS_EQUIPEMENT = [
        'bon' => ['Bon état', 'success'],
        'moyen' => ['État moyen', 'warning'],
        'defectueux' => ['Défectueux', 'danger'],
    ];

    /** Statuts des ordres de travail (OrdreTravail::STATUTS) : libellé et variante du badge (repris par EtudiantMaintenance). */
    public const STATUTS_SIGNALEMENT = [
        'en_attente' => ['En attente', 'warning'],
        'en_cours' => ['En cours', 'info'],
        'en_attente_pieces' => ['En attente de pièces', 'warning'],
        'termine' => ['Terminé', 'success'],
        'annule' => ['Annulé', 'neutral'],
        'reporte' => ['Reporté', 'neutral'],
    ];

    public function props(Etudiant $etudiant): array
    {
        $assignation = $this->assignation((string) $etudiant->getKey());

        return [
            'chambre' => $assignation?->chambre ? $this->chambre($assignation) : null,
            'categories' => self::categories(),
            'urls' => [
                'signalement' => route('etudiants.store_ot'),
                'tableauDeBord' => route('etudiants.dashboard'),
                'maintenance' => route('etudiants.dashboard', ['section' => 'maintenance']),
                'etatDesLieux' => route('etudiants.dashboard', ['section' => 'etat-lieux']),
                'paiements' => route('etudiants.dashboard', ['section' => 'paiements']),
                'sortie' => route('etudiants.dashboard', ['section' => 'demandes', 'focus' => 'departure']),
                'contrat' => route('etudiants.pdfContrat'),
            ],
        ];
    }

    /** Assignation confirmée en cours, sinon la plus récente confirmée (entrée à venir). */
    public function assignation(string $etudiantId): ?AssignationChambre
    {
        $relations = ['chambre.batiment', 'chambre.cite', 'chambre.campus', 'chambre.typeChambre', 'lit'];

        return AssignationChambre::with($relations)->actives()->where('etudiant_id', $etudiantId)->latest('date_assignation')->first()
            ?? AssignationChambre::with($relations)->where('etudiant_id', $etudiantId)->where('statut', 'confirmee')
                ->where(fn ($q) => $q->whereNull('date_fin')->orWhere('date_fin', '>', now()))
                ->latest('date_assignation')->first();
    }

    private function chambre(AssignationChambre $assignation): array
    {
        /** @var Chambre $chambre */
        $chambre = $assignation->chambre;
        $type = $chambre->typeChambre;
        $superficie = (float) ($chambre->superficie ?: ($type?->superficie ?? 0));
        $colocataires = $this->colocataires($assignation);
        $capacite = (int) ($chambre->capacite_max ?: 1);
        $entree = $assignation->date_assignation;

        return [
            'numero' => $chambre->numero_chambre ?: ($chambre->code_chambre ?: 'Non renseignée'),
            'lit' => $assignation->lit?->numero ? 'Lit '.$assignation->lit->numero : null,
            'batiment' => $chambre->batiment?->name,
            'residence' => $chambre->cite?->name,
            'campus' => $chambre->campus?->name,
            'type' => $type?->name,
            'loyer' => formatSystemAmount($type?->montant ?? $chambre->prix ?? 0),
            'superficie' => $superficie > 0 ? rtrim(rtrim(number_format($superficie, 2, ',', ' '), '0'), ',').' m²' : null,
            'occupation' => ['occupants' => $colocataires->count() + 1, 'capacite' => max($capacite, $colocataires->count() + 1)],
            'orientation' => $chambre->cote_orientation ? ucfirst($chambre->cote_orientation) : null,
            'confort' => $chambre->niveau_confort,
            'pmr' => (bool) $chambre->pmr,
            'description' => $type?->description,
            'entree' => $entree ? formatDateFr($entree->format('Y-m-d'), true) : null,
            'fin' => $assignation->date_fin ? formatDateFr($assignation->date_fin->format('Y-m-d'), true) : null,
            // Entrée future : la chambre est attribuée mais l'étudiant n'y réside pas encore.
            'aVenir' => $entree !== null && $entree->isFuture(),
            'equipements' => $this->equipementsDeLaChambre($chambre),
            'colocataires' => $colocataires->all(),
            'signalements' => $this->signalements((string) $assignation->etudiant_id),
        ];
    }

    /**
     * Équipements de base du type de chambre (`base`, sans état ni quantité suivis, par catégorie comme dans l'état
     * des lieux : EquipementsChambreEdl) qui ne sont pas aussi affectés depuis le stock, puis les affectations actives.
     *
     * @return list<array{id: ?string, nom: string, quantite: int, etat: ?string, ton: string, base?: true}>
     */
    private function equipementsDeLaChambre(Chambre $chambre): array
    {
        $affectations = collect($this->equipements($chambre));
        $affectes = $affectations->mapWithKeys(fn (array $e) => [EquipementBase::cle($e['nom']) => true]);
        $deBase = collect(EquipementBase::coches($chambre->typeChambre?->equipement))
            ->mapWithKeys(fn (string $libelle) => [EquipementBase::cle($libelle) => true]);

        return collect($this->equipementsFournis->pourChambre($chambre))
            ->filter(fn (array $e) => isset($deBase[EquipementBase::cle($e['libelle'])]) && ! isset($affectes[EquipementBase::cle($e['libelle'])]))
            ->map(fn (array $e) => ['id' => null, 'nom' => ucfirst($e['libelle']), 'quantite' => 1, 'etat' => null, 'ton' => 'neutral', 'base' => true])
            ->concat($affectations)
            ->values()->all();
    }

    /**
     * Affectations actives de la chambre, avec les équipements de base pour le formulaire de maintenance.
     *
     * @return list<array{id: ?string, nom: string, quantite: int, etat: ?string, ton: string}>
     */
    public function equipements(Chambre $chambre, bool $inclureEquipementsDeBase = false): array
    {
        $affectations = $chambre->equipementAffectations()
            ->whereNull('returned_at')
            ->with('equipement')
            ->orderBy('created_at')
            ->orderBy('id')
            ->get()
            ->filter(fn ($affectation) => $affectation->equipement !== null)
            ->map(function ($affectation) {
                [$etat, $ton] = self::ETATS_EQUIPEMENT[$affectation->etat] ?? [ucfirst((string) $affectation->etat), 'neutral'];

                return [
                    'id' => (string) $affectation->equipement_id,
                    'nom' => ucfirst((string) ($affectation->equipement->name ?: 'Équipement')),
                    'quantite' => (int) $affectation->quantite,
                    'etat' => $etat,
                    'ton' => $ton,
                ];
            })
            ->values();

        if (! $inclureEquipementsDeBase) {
            return $affectations->all();
        }

        $normalize = static fn (string $name) => mb_strtolower(trim($name));
        $assignedNames = $affectations->pluck('nom')->map($normalize);
        $defaults = collect(['WC', 'Douche', 'Prise', 'Cuisine'])
            ->reject(fn (string $name) => $assignedNames->containsStrict($normalize($name)))
            ->map(fn (string $name) => ['id' => null, 'nom' => $name, 'quantite' => 1, 'etat' => null, 'ton' => 'neutral']);

        return $defaults->concat($affectations)->values()->all();
    }

    /** Autres occupants confirmés et actifs de la même chambre. */
    private function colocataires(AssignationChambre $assignation): Collection
    {
        return AssignationChambre::with(['etudiant', 'lit'])
            ->actives()
            ->where('chambre_id', $assignation->chambre_id)
            ->where('etudiant_id', '!=', $assignation->etudiant_id)
            ->get()
            ->filter(fn ($autre) => $autre->etudiant)
            ->map(fn ($autre) => [
                'nom' => $autre->etudiant->name ?: 'Étudiant',
                'initiales' => EtudiantMenu::initiales($autre->etudiant->name),
                'lit' => $autre->lit?->numero ? 'Lit '.$autre->lit->numero : null,
                'filiere' => $autre->etudiant->faculte,
            ])
            ->values();
    }

    /** Cinq derniers signalements (ordres de travail) déposés par l'étudiant. */
    private function signalements(string $etudiantId): array
    {
        return rescue(fn () => OrdreTravail::query()
            ->where('etudiant_id', $etudiantId)
            ->latest('created_at')
            ->limit(5)
            ->get()
            ->map(function (OrdreTravail $ordre) {
                [$statut, $ton] = self::STATUTS_SIGNALEMENT[$ordre->statut] ?? [ucfirst(str_replace('_', ' ', (string) $ordre->statut)), 'neutral'];

                return [
                    'id' => (string) $ordre->getKey(),
                    'numero' => $ordre->numero_ot,
                    'titre' => $ordre->titre ?: self::libelleCategorie((string) $ordre->categorie),
                    'date' => $ordre->created_at ? formatDateFr($ordre->created_at->format('Y-m-d'), true) : null,
                    'statut' => $statut,
                    'ton' => $ton,
                ];
            })->values()->all(), [], false);
    }

    /** Catégories proposées au signalement (OrdreTravail::CATEGORIES), libellés sans émoji. */
    public static function categories(): array
    {
        return collect(OrdreTravail::CATEGORIES)
            ->map(fn (string $code) => ['code' => $code, 'libelle' => self::libelleCategorie($code)])
            ->values()
            ->all();
    }

    /** Libellé sans émoji de OrdreTravail::CATEGORIES_INTERVENTIONS. */
    public static function libelleCategorie(string $code): string
    {
        $libelle = OrdreTravail::CATEGORIES_INTERVENTIONS[$code] ?? ucfirst($code);

        return trim(preg_replace('/^[^\p{L}]+/u', '', $libelle)) ?: ucfirst($code);
    }
}
