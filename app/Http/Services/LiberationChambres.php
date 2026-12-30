<?php

namespace App\Http\Services;

use App\Models\AssignationChambre;
use App\Models\DepartureRequest;
use App\Models\MotifCloture;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Libération de chambres décidée par l'administration (« Libérer chambre » des départs, clôture d'une campagne) :
 * une demande de sortie approuvée d'office par résident en séjour. L'état des lieux de sortie clôt ensuite chaque
 * séjour (décompte de la caution, état de la chambre, dossier clôturé).
 */
class LiberationChambres
{
    /**
     * Enregistre une libération par séjour (une demande en attente du résident est remplacée) et ajoute un motif saisi
     * librement aux motifs de clôture. Renvoie le nombre de libérations.
     *
     * La clôture d'une campagne (`$campagneCloturee`) est gardée sur la sortie : l'étudiant devra demander lui-même le
     * remboursement de sa caution (DepartureRequest::remboursementSurDemande). Une demande déjà en attente, faite par
     * l'étudiant ou par l'administration, garde son origine : le remboursement reste automatique.
     *
     * @param  Collection<int, AssignationChambre>  $sejours  séjours actifs, un par résident
     * @param  array{date_sortie_prevue: string, motif: string, observations?: ?string}  $donnees
     * @param  string|null  $campagneCloturee  identifiant de la campagne dont la clôture libère les chambres
     */
    public function liberer(Collection $sejours, array $donnees, ?string $auteur = null, ?string $campagneCloturee = null): int
    {
        $saisie = $donnees['motif'];
        $motif = DepartureRequest::motifSaisi($saisie, MotifCloture::CODES);

        DB::transaction(function () use ($sejours, $donnees, $motif, $saisie, $auteur, $campagneCloturee) {
            // Nouveau motif saisi : ajouté aux motifs de clôture pour être proposé ensuite.
            MotifCloture::retenir($saisie, $auteur);
            $dejaDemandees = $campagneCloturee === null ? [] : DepartureRequest::where('statut', 'en_attente')->whereNull('campagne_cloturee_id')
                ->whereIn('etudiant_id', $sejours->pluck('etudiant_id'))->pluck('etudiant_id')->all();
            foreach ($sejours as $sejour) {
                DepartureRequest::updateOrCreate(['etudiant_id' => $sejour->etudiant_id, 'statut' => 'en_attente'], [
                    'assignation_id' => $sejour->id_assignation,
                    'chambre_id' => $sejour->chambre_id,
                    'date_demande' => today(),
                    'date_sortie_prevue' => $donnees['date_sortie_prevue'],
                    'motif' => $motif,
                    'observations' => $donnees['observations'] ?? null,
                    'created_by' => $auteur,
                    'campagne_cloturee_id' => in_array($sejour->etudiant_id, $dejaDemandees, true) ? null : $campagneCloturee,
                    // Libération décidée par l'administration : approuvée d'office (seule la demande de
                    // l'étudiant attend une décision), l'état des lieux de sortie peut être réalisé.
                    'decision' => 'approuvee',
                    'motif_decision' => null,
                    'date_decision' => now(),
                    'traite_par' => $auteur,
                ]);
            }
        });

        return $sejours->count();
    }
}
