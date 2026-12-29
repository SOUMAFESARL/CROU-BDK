<?php

namespace App\Services;

use App\Models\Chambre;
use App\Models\EquipementAffectation;
use App\Models\EquipementBase;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Équipements fournis avec une chambre : ceux de son type (`type_chambre.equipement`, cases cochées dans la page
 * « Types de chambre »), puis ceux affectés ensuite à la chambre depuis le stock (`equipement_affectations` non
 * réintégrées, EquipmentAllocationService) qui ne figurent pas déjà parmi les premiers. Chacun avec sa catégorie
 * (`categories_equipement_base`, d'après l'équipement de base de même libellé). Ils structurent le formulaire de
 * l'état des lieux d'entrée de l'étudiant (uniquement ces équipements, une pièce par catégorie) et celui de sortie
 * établi par le CROU, et doivent tous y figurer (`manquants`, revérifié par dashboardController::storeEdl / updateEdl
 * et DepartEtatDesLieuxController::storeEdl).
 */
class EquipementsChambreEdl
{
    /**
     * Équipements du type de la chambre et équipements affectés à la chambre, par catégorie (sans catégorie en
     * dernier) puis par libellé.
     *
     * @return list<array{libelle: string, categorie: ?string}>
     */
    public function pourChambre(?Chambre $chambre): array
    {
        return $chambre ? $this->pourChambres([$chambre])[(string) $chambre->getKey()] : [];
    }

    /**
     * Même liste pour plusieurs chambres, en un nombre fixe de requêtes (page des départs : toutes les sorties à réaliser).
     *
     * @param  iterable<Chambre>  $chambres
     * @return array<string, list<array{libelle: string, categorie: ?string}>> indexée par identifiant de chambre
     */
    public function pourChambres(iterable $chambres): array
    {
        $chambres = (new Collection($chambres))->unique(fn (Chambre $chambre) => $chambre->getKey());
        if ($chambres->isEmpty()) {
            return [];
        }
        $chambres->loadMissing('typeChambre');
        $affectes = $this->affectes($chambres);

        $libelles = $chambres->toBase()->mapWithKeys(fn (Chambre $chambre) => [
            (string) $chambre->getKey() => collect(EquipementBase::coches($chambre->typeChambre?->equipement))
                ->concat($affectes[(string) $chambre->getKey()] ?? [])
                ->map(fn (string $libelle) => EquipementBase::nettoyer($libelle))
                ->filter()
                ->unique(fn (string $libelle) => EquipementBase::cle($libelle))
                ->values(),
        ]);
        $tous = $libelles->flatten()->unique()->values()->all();
        $categories = $tous === [] ? [] : $this->categoriesParCle($tous);

        return $libelles->map(fn ($liste) => $liste
            ->map(fn (string $libelle) => ['libelle' => $libelle, 'categorie' => $categories[EquipementBase::cle($libelle)] ?? null])
            ->sortBy(fn (array $e) => [$e['categorie'] === null ? 1 : 0, $this->tri((string) $e['categorie']), $this->tri($e['libelle'])])
            ->values()->all())->all();
    }

    /**
     * Libellés des équipements de la chambre absents des pièces saisies (`pieces` de dashboardController::buildData).
     *
     * @return list<string>
     */
    public function manquants(?Chambre $chambre, array $pieces): array
    {
        $saisis = [];
        foreach ($pieces as $piece) {
            foreach ($piece['elements'] ?? [] as $element) {
                $saisis[EquipementBase::cle((string) ($element['name_element'] ?? ''))] = true;
            }
        }

        return collect($this->pourChambre($chambre))
            ->reject(fn (array $e) => isset($saisis[EquipementBase::cle($e['libelle'])]))
            ->pluck('libelle')->values()->all();
    }

    /**
     * Noms des équipements du stock affectés aux chambres et non réintégrés (même libellé que la page « Ma chambre »,
     * EtudiantChambre::equipements).
     *
     * @return array<string, list<string>> indexés par identifiant de chambre
     */
    private function affectes(Collection $chambres): array
    {
        if (! Schema::hasTable('equipement_affectations') || ! Schema::hasTable('equipement')) {
            return [];
        }

        return EquipementAffectation::whereIn('chambre_id', $chambres->modelKeys())->whereNull('returned_at')->with('equipement')
            ->orderBy('created_at')->get()->toBase()
            ->groupBy(fn (EquipementAffectation $affectation) => (string) $affectation->chambre_id)
            ->map(fn ($groupe) => $groupe->map(fn (EquipementAffectation $a) => ucfirst((string) $a->equipement?->name))->filter()->values()->all())
            ->all();
    }

    /** Catégorie de chaque équipement de base, indexée par clé de comparaison du libellé. */
    private function categoriesParCle(array $libelles): array
    {
        if (! Schema::hasTable('equipements_base') || ! Schema::hasTable('categories_equipement_base') || ! Schema::hasColumn('equipements_base', 'categorie_id')) {
            return [];
        }
        $cles = array_map(fn (string $libelle) => EquipementBase::cle($libelle), $libelles);

        return EquipementBase::with('categorie')->whereIn('cle', $cles)->get()
            ->mapWithKeys(fn (EquipementBase $e) => [$e->cle => $e->categorie?->libelle])
            ->all();
    }

    private function tri(string $texte): string
    {
        return mb_strtolower(Str::ascii($texte));
    }
}
