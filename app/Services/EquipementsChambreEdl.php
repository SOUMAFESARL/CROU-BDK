<?php

namespace App\Services;

use App\Models\Chambre;
use App\Models\EquipementBase;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Équipements fournis avec une chambre : ceux de son type (`type_chambre.equipement`, cases cochées dans la page
 * « Types de chambre »), puis ceux affectés ensuite à la chambre depuis le stock (`equipement_affectations` non
 * réintégrées, EquipmentAllocationService) qui ne figurent pas déjà parmi les premiers. Chacun avec sa catégorie
 * (`categories_equipement_base`, d'après l'équipement de base de même libellé). Ils structurent le formulaire de
 * l'état des lieux d'entrée de l'étudiant (uniquement ces équipements, une pièce par catégorie) et doivent tous y
 * figurer (`manquants`, revérifié par dashboardController::storeEdl / updateEdl).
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
        if (! $chambre) {
            return [];
        }
        $libelles = collect(EquipementBase::coches($chambre->typeChambre?->equipement))
            ->concat($this->affectes($chambre))
            ->map(fn (string $libelle) => EquipementBase::nettoyer($libelle))
            ->filter()
            ->unique(fn (string $libelle) => EquipementBase::cle($libelle))
            ->values();
        if ($libelles->isEmpty()) {
            return [];
        }

        $categories = $this->categoriesParCle($libelles->all());

        return $libelles
            ->map(fn (string $libelle) => ['libelle' => $libelle, 'categorie' => $categories[EquipementBase::cle($libelle)] ?? null])
            ->sortBy(fn (array $e) => [$e['categorie'] === null ? 1 : 0, $this->tri((string) $e['categorie']), $this->tri($e['libelle'])])
            ->values()->all();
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
     * Noms des équipements du stock affectés à la chambre et non réintégrés (même libellé que la page « Ma chambre »,
     * EtudiantChambre::equipements).
     *
     * @return list<string>
     */
    private function affectes(Chambre $chambre): array
    {
        if (! Schema::hasTable('equipement_affectations') || ! Schema::hasTable('equipement')) {
            return [];
        }

        return $chambre->equipementAffectations()->whereNull('returned_at')->with('equipement')
            ->orderBy('created_at')->get()
            ->map(fn ($affectation) => ucfirst((string) $affectation->equipement?->name))
            ->filter()->values()->all();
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
