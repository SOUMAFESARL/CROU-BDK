<?php

namespace App\Http\Services;

use App\Repositories\CampagneRepository;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Exception;
use App\Models\Campagne;
use App\Models\DocumentCampagne;
use App\Models\MotifCloture;
use App\Models\ResidenceCampagne;
use Illuminate\Validation\ValidationException;

class CampagneService
{
    protected  $campagneRepository;

    /** Public et critères : renseignés plus tard dans le paramétrage de la campagne (NULL = non paramétré). */
    public const CHAMPS_PARAMETRAGE = [
        'admission', 'readmission', 'internationnaux', 'redoublement', 'pmr', 'is_participate', 'is_discipline',
        'moyenne_min', 'pourcentage_validate', 'distance_min',
        'age_L1_max', 'age_L2_max', 'age_L3_max', 'age_M1_max', 'age_M2_max', 'age_D1_max', 'age_D2_max', 'age_D3_max',
    ];

    /** Type de campagne saisi dans le formulaire → colonnes `admission` / `readmission`. */
    public const TYPES = [
        'admission' => ['admission' => true, 'readmission' => false],
        'readmission' => ['admission' => false, 'readmission' => true],
        'admission_readmission' => ['admission' => true, 'readmission' => true],
    ];

    /** Type de campagne déduit des colonnes `admission` / `readmission` ('' si non renseigné). */
    public static function typeDe(Campagne $campagne): string
    {
        foreach (self::TYPES as $type => $colonnes) {
            if ((bool) $campagne->admission === $colonnes['admission'] && (bool) $campagne->readmission === $colonnes['readmission']) {
                return $type;
            }
        }

        return '';
    }

    /** Remplace le champ `type` du formulaire par les colonnes `admission` / `readmission`. */
    protected function appliquerType(array $data): array
    {
        if (isset($data['type'], self::TYPES[$data['type']])) {
            $data = self::TYPES[$data['type']] + $data;
        }
        unset($data['type']);

        return $data;
    }

    public function __construct(CampagneRepository $campagneRepository)
    {
        $this->campagneRepository = $campagneRepository;
    }

    /**
     * Créer une campagne avec ses résidences et ses documents requis (public et critères non paramétrés).
     */
    public function createCampagne(array $data): Campagne
    {
        $residences = $data['residences'] ?? [];
        $documents = $data['documents'] ?? [];
        unset($data['residences'], $data['documents']);

        $this->validateDates($data);
        $data = $this->appliquerType($data) + array_fill_keys(self::CHAMPS_PARAMETRAGE, null);

        try {
            return DB::transaction(function () use ($data, $residences, $documents) {
                $campagne = $this->campagneRepository->create($data);
                $this->synchroniserResidences($campagne, $residences);
                $this->synchroniserDocuments($campagne, $documents);

                return $campagne;
            });
        } catch (Exception $e) {
            Log::error('Erreur lors de la création de la campagne: '.$e->getMessage());
            throw $e;
        }
    }

    /** La clôture doit être postérieure à l'ouverture. */
    protected function validateDates(array $data): void
    {
        if (isset($data['periode_debut'], $data['periode_fin']) && $data['periode_fin'] <= $data['periode_debut']) {
            throw new Exception('La date de fin de campagne doit être postérieure à la date de début');
        }
    }

    /**
     * Mettre à jour une campagne, ses résidences et ses documents requis (même règles que la création).
     */
    public function updateCampagne(string $id, array $data): Campagne
    {
        $campagne = $this->campagneRepository->findById($id);
        if (!$campagne) {
            throw ValidationException::withMessages(['campagne' => 'Campagne introuvable ou déjà supprimée.']);
        }

        $residences = $data['residences'] ?? null;
        $documents = $data['documents'] ?? null;
        unset($data['residences'], $data['documents']);

        $this->verifierOuvertureVerrouillee($campagne, $data['periode_debut'] ?? null);
        $this->validateDates($data);
        $data = $this->appliquerType($data);

        DB::transaction(function () use ($campagne, $data, $residences, $documents) {
            $this->campagneRepository->update($campagne->id_campagne, $data);

            if ($residences !== null) {
                $this->synchroniserResidences($campagne, $residences);
            }
            if ($documents !== null) {
                $this->synchroniserDocuments($campagne, $documents);
            }
        });

        return $campagne->fresh();
    }

    /** Nombre de demandes d'hébergement déjà déposées dans la campagne. */
    public function nombreDemandes(string $id): int
    {
        return DB::table('demande')->where('campagne_id', $id)->count();
    }

    /**
     * La date d'ouverture d'une campagne qui contient déjà des demandes ne peut plus être modifiée :
     * les demandes déposées l'ont été dans le calendrier annoncé.
     */
    protected function verifierOuvertureVerrouillee(Campagne $campagne, ?string $periodeDebut): void
    {
        if ($periodeDebut === null || $periodeDebut === '') {
            return;
        }
        $actuelle = $campagne->periode_debut?->toDateString();
        if ($actuelle === \Carbon\Carbon::parse($periodeDebut)->toDateString()) {
            return;
        }
        if ($this->nombreDemandes($campagne->id_campagne) > 0) {
            throw ValidationException::withMessages([
                'periode_debut' => 'La date d’ouverture ne peut plus être modifiée : des étudiants ont déjà déposé une demande dans cette campagne.',
            ]);
        }
    }

    /**
     * Nombre de dossiers rattachés à la campagne (demandes, attributions, dérogations).
     * Une campagne qui en a ne peut pas être supprimée : l'historique des étudiants en dépend.
     */
    public function nombreDossiers(string $id): int
    {
        return DB::table('demande')->where('campagne_id', $id)->count()
            + DB::table('assignation_chambres')->where('campagne_id', $id)->count()
            + DB::table('admission_derogations')->where('campagne_id', $id)->count();
    }

    /**
     * Supprimer (suppression logique) une campagne sans dossier rattaché.
     * Les liens résidences / documents sont conservés pour permettre une restauration.
     */
    public function deleteCampagne(string $id): void
    {
        $campagne = $this->campagneRepository->findById($id);
        if (!$campagne) {
            throw ValidationException::withMessages(['campagne' => 'Campagne introuvable ou déjà supprimée.']);
        }

        if ($this->nombreDossiers($id) > 0) {
            throw ValidationException::withMessages([
                'campagne' => 'Cette campagne ne peut pas être supprimée : des étudiants y ont déjà déposé une demande ou reçu une attribution.',
            ]);
        }

        $this->campagneRepository->delete($id);
    }

    /**
     * Suspend une campagne non terminée avec un motif. La date de clôture peut être avancée en même temps,
     * sans dépasser la date du jour ni précéder l'ouverture ; le statut est alors recalculé.
     * Une campagne suspendue ne propose plus le lien « Faire une demande d'hébergement » sur la page de connexion.
     */
    public function suspendreCampagne(string $id, string $motif, ?string $periodeFin = null, ?string $auteur = null): Campagne
    {
        $campagne = $this->campagneRepository->findById($id);
        if (!$campagne) {
            throw ValidationException::withMessages(['campagne' => 'Campagne introuvable ou déjà supprimée.']);
        }
        if ($campagne->estSuspendue()) {
            throw ValidationException::withMessages(['campagne' => 'Cette campagne est déjà suspendue.']);
        }
        if ($campagne->periode_fin !== null && $campagne->clotureDepassee()) {
            throw ValidationException::withMessages(['campagne' => 'Cette campagne est terminée : elle ne peut pas être suspendue.']);
        }

        $data = ['suspendue_at' => now(), 'motif_suspension' => trim($motif), 'suspendue_par' => $auteur];
        if ($periodeFin !== null && $periodeFin !== '') {
            $fin = \Carbon\Carbon::parse($periodeFin)->startOfDay();
            if ($fin->gt(today())) {
                throw ValidationException::withMessages(['periode_fin' => 'La nouvelle date de clôture ne peut pas dépasser la date du jour.']);
            }
            if ($campagne->periode_debut !== null && $fin->lt($campagne->periode_debut)) {
                throw ValidationException::withMessages(['periode_fin' => 'La nouvelle date de clôture ne peut pas précéder l’ouverture de la campagne ('.$campagne->periode_debut->format('d/m/Y').').']);
            }
            $data['periode_fin'] = $fin->toDateString();
        }

        $this->campagneRepository->update($campagne->id_campagne, $data);

        return $campagne->fresh();
    }

    /**
     * Termine une campagne avant sa date de clôture (publication des listes définitives) : motif obligatoire ; la
     * clôture est ramenée au jour même et la campagne est close dès cet instant (`terminee_at`) : plus aucune demande
     * n'est acceptée. Le statut enregistré ne change pas (comme à la fin normale d'une campagne) : l'entrée en
     * résidence des admis reste rattachée à la campagne.
     */
    public function terminerCampagne(Campagne $campagne, string $motif, ?string $auteur = null): Campagne
    {
        if ($campagne->clotureDepassee()) {
            return $campagne;
        }
        if (!\Illuminate\Support\Facades\Schema::hasColumn('campagne', 'motif_terminaison')) {
            throw ValidationException::withMessages(['motif_terminaison' => 'La terminaison d’une campagne n’est pas encore disponible : la base de données doit être mise à jour.']);
        }
        if ($campagne->periode_debut !== null && today()->lt($campagne->periode_debut)) {
            throw ValidationException::withMessages(['motif_terminaison' => 'La campagne ouvre le '.$campagne->periode_debut->format('d/m/Y').' : elle ne peut pas être terminée avant son ouverture.']);
        }

        $campagne->update([
            'periode_fin' => today()->toDateString(),
            'terminee_at' => now(),
            'motif_terminaison' => trim($motif),
            'terminee_par' => $auteur,
        ]);

        return $campagne;
    }

    /** Lève la suspension d'une campagne : les dates ne changent pas (les modifier depuis « Modifier la campagne »). */
    public function reprendreCampagne(string $id): Campagne
    {
        $campagne = $this->campagneRepository->findById($id);
        if (!$campagne) {
            throw ValidationException::withMessages(['campagne' => 'Campagne introuvable ou déjà supprimée.']);
        }
        if (!$campagne->estSuspendue()) {
            throw ValidationException::withMessages(['campagne' => 'Cette campagne n’est pas suspendue.']);
        }

        $this->campagneRepository->update($campagne->id_campagne, ['suspendue_at' => null, 'motif_suspension' => null, 'suspendue_par' => null]);

        return $campagne->fresh();
    }

    /**
     * Résidents en séjour pour la campagne (un séjour par résident, le plus récent), par campagne.
     *
     * @param  list<string>  $campagneIds
     * @return array<string, int>
     */
    public function sejoursActifs(array $campagneIds): array
    {
        if ($campagneIds === []) {
            return [];
        }

        return \App\Models\AssignationChambre::actives()->whereIn('campagne_id', $campagneIds)
            ->selectRaw('campagne_id, count(distinct etudiant_id) as total')->groupBy('campagne_id')
            ->pluck('total', 'campagne_id')->map(fn ($total) => (int) $total)->all();
    }

    /** Clôture proposée : pas encore clôturée depuis la liste, et période de dépôt terminée (plus aucune demande attendue). */
    public static function peutCloturer(Campagne $campagne): bool
    {
        return ! $campagne->estClotureeManuellement() && $campagne->clotureDepassee();
    }

    /**
     * Clôture une campagne : fin des séjours de la campagne. Une libération de chambre (demande de sortie approuvée
     * d'office, voir `LiberationChambres`) est enregistrée pour chaque résident en séjour au titre de la campagne ;
     * l'état des lieux de sortie clôt ensuite chaque séjour. Motif obligatoire, ajouté aux motifs de clôture s'il est
     * nouveau. La campagne est clôturée dès cet instant, même avant l'échéance des contrats.
     *
     * @return array{campagne: Campagne, liberations: int}
     */
    public function cloturerCampagne(string $id, string $motif, string $dateSortie, ?string $auteur = null): array
    {
        return DB::transaction(function () use ($id, $motif, $dateSortie, $auteur) {
            $campagne = Campagne::whereKey($id)->lockForUpdate()->first();
            if (! $campagne) {
                throw ValidationException::withMessages(['campagne' => 'Campagne introuvable ou déjà supprimée.']);
            }
            if ($campagne->estClotureeManuellement()) {
                throw ValidationException::withMessages(['campagne' => 'Cette campagne est déjà clôturée.']);
            }
            if (! $campagne->clotureDepassee()) {
                throw ValidationException::withMessages(['campagne' => 'La période de dépôt de cette campagne n’est pas terminée : elle ne peut pas encore être clôturée.']);
            }

            $sejours = \App\Models\AssignationChambre::actives()->where('campagne_id', $campagne->id_campagne)
                ->orderByDesc('date_assignation')->get()->unique('etudiant_id')->values();
            $liberations = app(LiberationChambres::class)->liberer($sejours, [
                'date_sortie_prevue' => $dateSortie,
                'motif' => $motif,
                'observations' => 'Clôture de la campagne « '.($campagne->libelle ?: $campagne->annee_campagne).' ».',
            ], $auteur);

            $campagne->update([
                'cloturee_at' => now(),
                'motif_cloture' => MotifCloture::nettoyer($motif),
                'cloturee_par' => $auteur,
                'sejours_clotures' => $liberations,
            ]);

            return ['campagne' => $campagne->fresh(), 'liberations' => $liberations];
        });
    }

    /** Remplace les résidences de la campagne par la sélection (ajouts et retraits uniquement). */
    protected function synchroniserResidences(Campagne $campagne, array $citeIds): void
    {
        $citeIds = array_values(array_unique($citeIds));
        $actuelles = ResidenceCampagne::where('campagne_id', $campagne->id_campagne)->pluck('cite_id')->all();

        ResidenceCampagne::where('campagne_id', $campagne->id_campagne)
            ->whereIn('cite_id', array_diff($actuelles, $citeIds))
            ->delete();

        foreach (array_diff($citeIds, $actuelles) as $citeId) {
            ResidenceCampagne::create(['campagne_id' => $campagne->id_campagne, 'cite_id' => $citeId]);
        }
    }

    /** Remplace les documents requis de la campagne par la sélection (ajouts et retraits uniquement). */
    protected function synchroniserDocuments(Campagne $campagne, array $documentIds): void
    {
        $documentIds = array_values(array_unique($documentIds));
        $actuels = DocumentCampagne::where('id_campagne', $campagne->id_campagne)->pluck('document_id')->all();

        DocumentCampagne::where('id_campagne', $campagne->id_campagne)
            ->whereIn('document_id', array_diff($actuels, $documentIds))
            ->delete();

        foreach (array_diff($documentIds, $actuels) as $documentId) {
            DocumentCampagne::create(['id_campagne' => $campagne->id_campagne, 'document_id' => $documentId]);
        }
    }

    /**
     * Récupérer toutes les campagnes
     */
    public function getListeCampagne(?string $etat = null): array
    {
        try {
            $campagne = $this->campagneRepository->getAllWithFilters($etat);

            return [
                'success' => true,
                'message' => 'Liste récupérée avec succès',
                'data' => $campagne
            ];

        } catch (\Exception $e) {

            return [
                'success' => false,
                'message' => 'Aucune liste associée',
                'error' => \App\Support\UserFacingErrors::caught($e),
                'data' => []
            ];
        }
    }

    public function getStats(): array
    {
        try {
            $stats = $this->campagneRepository->getStats();

            return [
                'success' => true,
                'message' => 'Statistiques récupérées avec succès',
                'data' => $stats
            ];
        } catch (\Exception $e) {
            //Log::error('Erreur lors de la récupération des statistiques: ' . $e->getMessage());

            return [
                'success' => false,
                'message' => 'Erreur lors de la récupération des statistiques',
                'error' => \App\Support\UserFacingErrors::caught($e),
                'data' => [
                    'active' => 0,
                    'terminer' => 0,
                    'planifier' => 0,

                    'total' => 0
                ]
            ];
        }
    }


    public function getListeCampagnesWithStats(?string $etat = null): array
    {
        try {

            $campagnes = $this->campagneRepository->getAllWithFilters($etat);
         //   dd($campagnes);
            $stats = $this->campagneRepository->getStats();

            return [
                'success' => true,
                'message' => 'Données récupérées avec succès',
                'data' => [
                    'campagnes' => $campagnes,
                    'stats' => $stats,
                    'filtre_actif' => $etat
                ]
            ];
        } catch (\Exception $e) {
            // Log::error('Erreur lors de la récupération des données: ' . $e->getMessage());

            return [
                'success' => false,
                'message' => 'Erreur lors de la récupération des données',
                'error' => \App\Support\UserFacingErrors::caught($e),
                'data' => [
                    'campagnes' => [],
                    'stats' => [
                        'active' => 0,
                        'terminer' => 0,
                        'planifier' => 0,

                        'total' => 0
                    ],
                    'filtre_actif' => $etat
                ]
            ];
        }
    }

    /** Données de la campagne qui pilote l'année universitaire courante. */
    public function getCampagneUniversitaireWithStats(): array
    {
        $campagne = $this->campagneRepository->getCurrentCampagne();

        return [
            'success' => (bool) $campagne,
            'message' => $campagne
                ? 'Campagne universitaire récupérée avec succès'
                : 'Aucune campagne universitaire configurée',
            'data' => [
                'campagnes' => $campagne ? collect([$campagne]) : collect(),
                'stats' => $this->campagneRepository->getStats(),
                'filtre_actif' => 'annee_universitaire',
            ],
        ];
    }

    public function rejeterDemandesCampagneExpiree(?Collection $campagnes = null): int
    {
        try {
            $campagneTerminee = $campagnes?->first() ?? Campagne::where('statut', 'terminer')
                ->orderByDesc('date_echeance_contrat')
                ->first();

            if (!$campagneTerminee || $campagneTerminee->statut !== 'terminer') {
                return 0;
            }

            $demandes = $campagneTerminee->demandes()->whereIn('etat_dossier',
                ['soumis','incomplet','en_etude','eligible','confirme','pre_attribue','accepte'])->get();
            $count = 0;
            foreach ($demandes as $demande) {
                app(DossierWorkflow::class)->transition($demande->getKey(),'expire','systeme',null,
                    'Échéance de la campagne atteinte.');
                $count++;
            }

            return $count;
        } catch (Exception $e) {
            Log::error('Erreur lors du rejet automatique des demandes expirées', [
                'error' => $e->getMessage(),
            ]);

            return 0;
        }
    }


}
