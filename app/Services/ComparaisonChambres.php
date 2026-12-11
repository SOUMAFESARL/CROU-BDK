<?php

namespace App\Services;

use App\Http\Services\AttributionRules;
use App\Http\Services\ReaffectationService;
use App\Models\AssignationChambre;
use App\Models\Chambre;
use App\Models\DepartureRequest;
use App\Models\Etudiant;
use App\Models\Reaffectation;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/**
 * Conformité des deux chambres d'une réaffectation ou d'une permutation (docs/notes/reaffectations.md), affichée au
 * service avant sa décision : caractéristiques côte à côte (loyer, public accepté, type…) et contrôles d'entrée de
 * chaque résident. Les contrôles sont ceux de l'exécution (ReaffectationService), qui les refait au moment de valider.
 */
class ComparaisonChambres
{
    private const RELATIONS = ['typeChambre', 'typeOccupation', 'batiment.typeOccupation', 'cite.typeCite'];

    public function __construct(
        private ReaffectationService $service,
        private AttributionRules $regles,
        private EtudiantChambre $chambres,
    ) {}

    /** `$chambreId` : nouvelle chambre choisie par le service (réaffectation seulement). */
    public function pour(Reaffectation $reaffectation, ?string $chambreId = null): array
    {
        if ($reaffectation->statut !== Reaffectation::EN_ATTENTE) {
            throw ValidationException::withMessages(['decision' => 'Cette demande n’est pas à traiter.']);
        }
        $permutation = $reaffectation->type === Reaffectation::PERMUTATION;
        // Séjours actuels (et non ceux du dépôt) : ce sont eux que l'exécution déplacera.
        $sejour = $this->sejour($reaffectation->etudiant_id, 'Le résident');
        $sejourTiers = $permutation ? $this->sejour($reaffectation->etudiant_tiers_id, 'Le second résident') : null;
        $depart = $sejour->chambre;
        $arrivee = $permutation ? $sejourTiers->chambre : Chambre::with(self::RELATIONS)->find($chambreId);
        if (! $arrivee) {
            throw ValidationException::withMessages(['chambre_id' => 'Choisissez la nouvelle chambre.']);
        }

        $controles = [$this->controles($sejour->etudiant, $arrivee, $sejourTiers)];
        if ($permutation) {
            $controles[] = $this->controles($sejourTiers->etudiant, $depart, $sejour);
        }
        $blocages = collect($controles)->flatMap(fn (array $c) => array_column($c['lignes'], 'erreur'))->filter();
        if ($depart->is($arrivee)) {
            $blocages->prepend($permutation ? 'Les deux résidents occupent déjà la même chambre.' : 'Choisissez une chambre différente de la chambre actuelle.');
        }
        foreach (array_filter([$sejour, $sejourTiers]) as $s) {
            if ($this->sortieEnCours($s->etudiant_id)) {
                $blocages->push(($s->etudiant->name ?: 'Le résident').' a une demande de sortie de chambre en cours.');
            }
        }
        $criteres = $this->criteres($depart, $arrivee);

        return [
            'chambres' => [
                ['numero' => $depart->numero_chambre, 'occupant' => $sejour->etudiant->name],
                ['numero' => $arrivee->numero_chambre, 'occupant' => $sejourTiers?->etudiant->name],
            ],
            'criteres' => $criteres,
            'ecarts' => count(array_filter($criteres, fn (array $c) => ! $c['identique'])),
            'loyers' => $this->loyers($sejour, $arrivee, $sejourTiers, $depart),
            'controles' => $controles,
            'blocages' => $blocages->unique()->values()->all(),
            'conforme' => $blocages->isEmpty(),
        ];
    }

    private function sejour(?string $etudiantId, string $sujet): AssignationChambre
    {
        $sejour = AssignationChambre::with(['etudiant.genre', ...array_map(fn ($r) => 'chambre.'.$r, self::RELATIONS)])
            ->actives()->where('etudiant_id', $etudiantId)->latest('date_assignation')->first();

        return $sejour?->chambre && $sejour->etudiant
            ? $sejour
            : throw ValidationException::withMessages(['decision' => "{$sujet} n’occupe plus de chambre : la demande ne peut pas être exécutée."]);
    }

    private function sortieEnCours(string $etudiantId): bool
    {
        return Schema::hasTable('departure_requests')
            && DepartureRequest::where('etudiant_id', $etudiantId)->where('statut', 'en_attente')->exists();
    }

    /** Entrée d'un résident dans sa nouvelle chambre ; `$sortant` : résident qui lui laisse sa place (permutation). */
    private function controles(Etudiant $etudiant, Chambre $chambre, ?AssignationChambre $sortant): array
    {
        return [
            'resident' => $etudiant->name,
            'chambre' => $chambre->numero_chambre,
            'lignes' => $this->service->controlesArrivee($etudiant, $chambre, $sortant),
        ];
    }

    /** @return list<array{libelle: string, valeurs: array{0: string, 1: string}, identique: bool}> */
    private function criteres(Chambre $depart, Chambre $arrivee): array
    {
        $valeurs = fn (callable $lire) => [$lire($depart), $lire($arrivee)];
        $superficie = fn (Chambre $c) => (float) ($c->superficie ?: $c->typeChambre?->superficie);
        $caution = fn (Chambre $c) => (float) ($c->typeChambre?->caution ?: $c->caution);
        [$equipements, $memesEquipements] = $this->equipements($depart, $arrivee);

        $lignes = [
            'Loyer mensuel' => $valeurs(fn (Chambre $c) => $this->loyer($c) > 0 ? formatSystemAmount($this->loyer($c)) : null),
            'Caution' => $valeurs(fn (Chambre $c) => $caution($c) > 0 ? formatSystemAmount($caution($c)) : null),
            'Public accepté' => $valeurs(fn (Chambre $c) => ReaffectationService::libellePublic($this->regles->sexeRequis($c))),
            'Type de chambre' => $valeurs(fn (Chambre $c) => $c->typeChambre?->name ? ucfirst($c->typeChambre->name) : null),
            'Capacité' => $valeurs(fn (Chambre $c) => (int) $c->capacite_max.' place'.((int) $c->capacite_max > 1 ? 's' : '')),
            'Chambre PMR' => $valeurs(fn (Chambre $c) => $c->pmr ? 'Oui' : 'Non'),
            'Bâtiment' => $valeurs(fn (Chambre $c) => $c->batiment?->name),
            'Cité' => $valeurs(fn (Chambre $c) => $c->cite?->name),
            'Superficie' => $valeurs(fn (Chambre $c) => $superficie($c) > 0 ? str_replace('.', ',', (string) $superficie($c)).' m²' : null),
            'Confort' => $valeurs(fn (Chambre $c) => filled($c->niveau_confort) ? ucfirst($c->niveau_confort) : null),
            'Équipements' => $equipements,
        ];

        // Une caractéristique renseignée pour aucune des deux chambres n'est pas comparée.
        return collect($lignes)->reject(fn (array $v) => $v[0] === null && $v[1] === null)
            ->map(fn (array $v, string $libelle) => [
                'libelle' => $libelle,
                'valeurs' => [$v[0] ?? 'Non renseigné', $v[1] ?? 'Non renseigné'],
                'identique' => $libelle === 'Équipements' ? $memesEquipements : $v[0] === $v[1],
            ])->values()->all();
    }

    /** Loyer mensuel du type de chambre, à défaut le prix de la chambre (comme PaiementController::loyerMensuelChambre). */
    private function loyer(Chambre $chambre): float
    {
        return (float) ($chambre->typeChambre?->montant ?: $chambre->prix ?: 0);
    }

    /** Résidents dont le loyer mensuel change (aucun si les deux loyers sont égaux ou si l'un n'est pas renseigné). */
    private function loyers(AssignationChambre $sejour, Chambre $arrivee, ?AssignationChambre $sejourTiers, Chambre $depart): array
    {
        [$avant, $apres] = [$this->loyer($depart), $this->loyer($arrivee)];
        if ($avant <= 0 || $apres <= 0 || $avant === $apres) {
            return [];
        }
        $ligne = fn (AssignationChambre $s, float $de, float $a) => [
            'resident' => $s->etudiant->name,
            'avant' => formatSystemAmount($de),
            'apres' => formatSystemAmount($a),
            'ecart' => ($a > $de ? '+ ' : '− ').formatSystemAmount(abs($a - $de)),
            'hausse' => $a > $de,
        ];

        return array_values(array_filter([
            $ligne($sejour, $avant, $apres),
            $sejourTiers ? $ligne($sejourTiers, $apres, $avant) : null,
        ]));
    }

    /**
     * Équipements des deux chambres : leur nombre et, s'ils diffèrent, ceux que l'autre chambre n'a pas.
     *
     * @return array{0: array{0: ?string, 1: ?string}, 1: bool}
     */
    private function equipements(Chambre $a, Chambre $b): array
    {
        $listes = [$this->inventaire($a), $this->inventaire($b)];
        $libelle = function (array $liste, array $autre): ?string {
            if ($liste === []) {
                return null;
            }
            $enPlus = collect($liste)
                ->filter(fn (array $e, string $cle) => $e['quantite'] > ($autre[$cle]['quantite'] ?? 0))
                ->map(function (array $e, string $cle) use ($autre) {
                    $surplus = $e['quantite'] - ($autre[$cle]['quantite'] ?? 0);

                    return $e['nom'].($surplus > 1 ? " ×{$surplus}" : '');
                });
            $total = count($liste);

            return $total.' équipement'.($total > 1 ? 's' : '').($enPlus->isNotEmpty() ? ' · en plus : '.$enPlus->implode(', ') : '');
        };
        $quantites = array_map(fn (array $liste) => array_map(fn (array $e) => $e['quantite'], $liste), $listes);

        return [
            [$libelle($listes[0], $listes[1]), $libelle($listes[1], $listes[0])],
            $quantites[0] == $quantites[1],
        ];
    }

    /**
     * Équipements de la fiche de la chambre (à défaut ceux de son type), complétés par les affectations en cours.
     *
     * @return array<string, array{nom: string, quantite: int}>
     */
    private function inventaire(Chambre $chambre): array
    {
        $inventaire = [];
        $ajouter = function (?string $nom, int $quantite) use (&$inventaire) {
            $nom = trim((string) $nom);
            if ($nom === '' || $quantite < 1) {
                return;
            }
            $cle = mb_strtolower($nom);
            $inventaire[$cle] = ['nom' => ucfirst($nom), 'quantite' => max($quantite, $inventaire[$cle]['quantite'] ?? 0)];
        };

        $fiche = $this->decoder($chambre->equipements) ?: $this->decoder($chambre->typeChambre?->equipement);
        // Formats existants : [{"name": "Table", "quantity": 1}], {"Table": "Table"} ou ["Table"].
        foreach ($fiche as $cle => $equipement) {
            is_array($equipement)
                ? $ajouter($equipement['name'] ?? null, (int) ($equipement['quantity'] ?? 1))
                : $ajouter(is_string($cle) ? $cle : (string) $equipement, 1);
        }
        if (Schema::hasTable('equipement_affectations')) {
            collect($this->chambres->equipements($chambre))->groupBy(fn (array $e) => mb_strtolower(trim($e['nom'])))
                ->each(fn ($lignes) => $ajouter($lignes->first()['nom'], (int) $lignes->sum('quantite')));
        }

        return $inventaire;
    }

    private function decoder(mixed $valeur): array
    {
        $valeur = is_string($valeur) ? json_decode($valeur, true) : $valeur;

        return is_array($valeur) ? $valeur : [];
    }
}
