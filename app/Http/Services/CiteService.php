<?php

namespace App\Http\Services;

use App\Exceptions\OccupationIncompatibleException;
use App\Repositories\Interfaces\CiteRepositoryInterface;
use App\Repositories\Interfaces\OccupationServiceInterface;

use Illuminate\Support\Facades\DB;
use App\Models\AssignationChambre;
use App\Models\Batiment;
use App\Models\Chambre;
use App\Models\Cite;
use Illuminate\Validation\ValidationException;

class CiteService
{
    protected    $citeRepository;
        protected  $occupationService;
    public function __construct(
         CiteRepositoryInterface   $citeRepository,
         OccupationServiceInterface $occupationService
    ) {
        $this->citeRepository = $citeRepository;
        $this->occupationService = $occupationService;
    }

    /**
     * Créer une nouvelle cité.
     */
    public function createCite(array $data): Cite
    {

        return DB::transaction(function () use ($data) {

            return $this->citeRepository->create($data);
        });
    }

    /**
     * Mettre à jour une cité.
     * Si le type d'occupation change, propagation en cascade vers bâtiments et chambres.
     */
    public function updateCite(string $code, array $data): Cite
    {

        return DB::transaction(function () use ($code, $data) {

            if (($data['statut'] ?? Cite::STATUT_OUVERT) !== Cite::STATUT_OUVERT) {
                $cite = Cite::whereKey($code)->lockForUpdate()->firstOrFail();
                $this->verifierFermeture($cite);
            }

            $ancienType  = $this->citeRepository->getTypeOccupation($code);

            $nouveauType = $data['type_cite'] ?? $ancienType;
           // dd($ancienType ,$nouveauType );
            $cite = $this->citeRepository->update($code, $data);

            // Si le type d'occupation a changé ET n'est plus mixte → propagation obligatoire


                $this->occupationService->propagateOccupationFromCite($code, $nouveauType);


            return $cite;
        });
    }

    public function verifierFermeture(Cite $cite): void
    {
        $batiments = Batiment::where('cite_id', $cite->getKey())->select('id_batiment');
        $chambres = Chambre::where('cite_id', $cite->getKey())
            ->orWhereIn('batiment_id', $batiments)
            ->select('id_chambre');

        $placeMobilisee = AssignationChambre::mobilisantPlace()
            ->whereIn('chambre_id', $chambres)
            ->lockForUpdate()
            ->first(['id_assignation']);

        if ($placeMobilisee) {
            throw ValidationException::withMessages([
                'statut' => 'Des étudiants sont encore logés ou ont une place réservée dans cette cité. Finalisez leur mise en sortie ou libérez les réservations avant de poursuivre.',
            ]);
        }
    }

    /**
     * Supprimer une cité (avec vérification des dépendances).
     */
    public function deleteCite(string $code): void
    {
        if ($this->citeRepository->hasBatiments($code)) {
            throw new \RuntimeException(
                'Impossible de supprimer cette cité : elle contient des bâtiments. '
                . 'Veuillez d\'abord supprimer tous les bâtiments associés.'
            );
        }

        $this->citeRepository->delete($code);
    }

    /**
     * Retourner les types d'occupation autorisés pour les bâtiments d'une cité.
     */
    public function getAllowedBatimentTypes(string $citeCode): array
    {
        return $this->occupationService->getAllowedTypesForBatiment($citeCode);
    }

    /**
     * Retourner toutes les cités d'un campus.
     */
    public function getCitesByCampus(string $campusCode): \Illuminate\Database\Eloquent\Collection
    {
        return $this->citeRepository->getByCampus($campusCode);
    }

    public function getCites(): \Illuminate\Database\Eloquent\Collection
    {

        return $this->citeRepository->getAll();
    }

    public function findById(string $id): ?Cite
    {
        return $this->citeRepository->findByCode($id);
    }
    public function getCiteByStatut(string $statut): \Illuminate\Database\Eloquent\Collection
    {
        return $this->citeRepository->getCiteByStatut($statut);
    }
}