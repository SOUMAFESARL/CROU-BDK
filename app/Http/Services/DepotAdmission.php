<?php

namespace App\Http\Services;

use App\Http\Requests\DemandeHebergementRequest;
use App\Models\Campagne;
use App\Models\Etudiant;
use App\Repositories\DocumentEtudiantRepository;
use App\Repositories\Interfaces\DemandeRepositoryInterface;
use App\Repositories\Interfaces\DocumentEtudiantRepositoryInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class DepotAdmission
{
    public function __construct(
        private EtudiantService $etudiants,
        private NouvelleDemandeService $nouvelleDemande,
        private DemandeRepositoryInterface $demandes,
        private DocumentEtudiantRepositoryInterface $documents,
        private FicheDemandeService $fiches,
    ) {}

    public function enregistrer(DemandeHebergementRequest $request): array
    {
        $pieces = $this->documents->stockerPieces(
            array_intersect_key($request->allFiles(), $request->validated()),
        );

        try {
            [$etudiant, $demande, $finalisation, $compteExistant] = DB::transaction(function () use ($request, $pieces) {
                $campagne = Campagne::depotsAdmissionOuverts()->whereKey($request->id_campagne)->lockForUpdate()->first();
                if (! $campagne) {
                    throw ValidationException::withMessages(['id_campagne' => 'Cette campagne ne reçoit plus de demandes.']);
                }

                $existant = $request->compteExistant();
                if ($existant) {
                    $etudiant = Etudiant::whereKey($existant->getKey())->lockForUpdate()->firstOrFail();
                    $this->nouvelleDemande->ensureCanApply($etudiant, $campagne);
                } else {
                    $creation = $this->etudiants->creerDossier($request);
                    if (! $creation['success']) {
                        throw ValidationException::withMessages(['dossier' => $creation['message']]);
                    }
                    $etudiant = $creation['data'];
                    $etudiant->update($request->only(['nom', 'prenoms']));
                }

                $demande = $this->demandes->create([
                    ...$request->only([
                        'niveau_precedent', 'niveau', 'filiere', 'cas_social', 'boursier',
                        'ville_bac', 'num_table_bac', 'type_bac', 'save_as_draft',
                    ]),
                    'id_etudiant' => $etudiant->getKey(),
                    'id_campagne' => $campagne->getKey(),
                    'annee_academique_actuel' => $campagne->annee_campagne,
                    'annee_academique_precedent' => $request->input('annee_academique_precedent'),
                    'moyenne' => $request->input('moyenne'),
                    'credit_valider' => $request->input('credit_valider'),
                ]);
                $this->documents->enregistrerPieces($pieces, $etudiant->getKey(), $campagne->getKey());

                if ($existant) {
                    $etudiant->update(['statut_inscription' => 'demande'] + (blank($etudiant->email1) ? ['email1' => trim((string) $request->email)] : []));
                }

                $finalisation = $this->etudiants->finaliserInscriptionAutomatique($etudiant->getKey(), $demande->getKey());
                if (! $finalisation['success']) {
                    throw ValidationException::withMessages(['dossier' => $finalisation['message']]);
                }

                return [$etudiant, $demande, $finalisation, $existant !== null];
            });
        } catch (\Throwable $e) {
            DocumentEtudiantRepository::supprimerFichiers($pieces);
            throw $e;
        }

        $etat = $finalisation['data']['etat_dossier'] ?? $demande->etat_dossier;

        return [
            'message' => $finalisation['message'].' '.$this->suite($etudiant, $etat, $compteExistant),
            'eligible' => $finalisation['eligible'] ?? false,
            'etat_dossier' => $etat,
            'demande_id' => $demande->getKey(),
            'fiche_url' => $etat === 'brouillon' ? null : $this->fiches->lienPublic($demande, $compteExistant),
        ];
    }

    private function suite(Etudiant $etudiant, ?string $etat, bool $compteExistant): string
    {
        if ($compteExistant && filled($etudiant->getRawOriginal('password'))) {
            return 'Connectez-vous à votre espace étudiant avec vos identifiants habituels pour suivre votre demande.';
        }

        if ($etat !== 'brouillon') {
            return 'Après la publication de la liste définitive, vous pourrez consulter votre résultat sur la plateforme avec votre numéro de table au bac ou votre matricule.';
        }

        try {
            $envoye = app(IdentifiantsEtudiant::class)->envoyer(
                $etudiant->refresh(),
                'Votre brouillon de demande d’hébergement a bien été enregistré. Voici vos identifiants pour le compléter et le soumettre depuis l’espace étudiant :',
            );
        } catch (\Throwable $e) {
            report($e);
            $envoye = false;
        }

        return $envoye
            ? "Vos identifiants ont été envoyés à {$etudiant->email1}. Pensez à vérifier vos courriers indésirables."
            : 'Vos identifiants n’ont pas pu être envoyés. Contactez le service Logement du CROU.';
    }
}
