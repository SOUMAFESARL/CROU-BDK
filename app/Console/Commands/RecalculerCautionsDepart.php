<?php

namespace App\Console\Commands;

use App\Http\Services\CautionResident;
use App\Http\Services\RetenueLoyersSortie;
use App\Models\AssignationChambre;
use App\Models\DepartureRequest;
use App\Models\DepartureSettlement;
use App\Models\RemboursementCaution;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Rectifie les décomptes de sortie établis avant la prise en compte des paiements de caution (CautionResident) ou des
 * loyers impayés (RetenueLoyersSortie).
 */
class RecalculerCautionsDepart extends Command
{
    protected $signature = 'departs:recalculer-cautions {--appliquer : Enregistre les corrections (sans cette option, elles sont seulement affichées)} {--decompte= : Identifiant du seul décompte à recalculer}';

    protected $description = 'Recalculer la caution des décomptes de sortie dont la restitution n’a pas encore été enregistrée.';

    public function handle(CautionResident $cautions, RetenueLoyersSortie $retenueLoyers): int
    {
        $lignes = DB::transaction(function () use ($cautions, $retenueLoyers) {
            $lignes = [];
            // Ordre chronologique : un décompte corrigé compte dans le calcul des suivants du même étudiant.
            foreach (DepartureSettlement::when($this->option('decompte'), fn ($q, $id) => $q->whereKey($id))->orderBy('created_at')->lockForUpdate()->get() as $decompte) {
                $dossier = Schema::hasTable('remboursements_caution')
                    ? RemboursementCaution::where('decompte_id', $decompte->getKey())->lockForUpdate()->first() : null;
                // Montant déjà validé par le service (ou caution rendue ou reportée) : les loyers n'y sont plus ajoutés.
                $modifiable = $decompte->date_restitution === null
                    && (! $dossier || in_array($dossier->statut, [RemboursementCaution::DEMANDE, RemboursementCaution::A_VERIFIER], true));
                $impayes = $modifiable && $decompte->retenues_loyers === null ? $this->impayes($decompte, $retenueLoyers) : [];
                $loyers = round(collect($impayes)->sum('amount'), 2);
                $montants = $cautions->repartir((float) $decompte->total_retenues + $loyers, $cautions->disponible((string) $decompte->etudiant_id, $decompte));
                $avant = (float) $decompte->caution_a_restituer;
                $change = collect($montants)->contains(fn ($montant, $champ) => abs($montant - (float) $decompte->$champ) >= 0.01);
                if (! $change) {
                    continue;
                }
                // Caution déjà remise à l'étudiant : à vérifier par un agent, jamais modifié ici.
                $restitue = $decompte->date_restitution !== null;
                if (! $restitue) {
                    $decompte->update($montants + ($loyers > 0 ? [
                        'retenues_loyers' => $impayes, 'total_loyers' => $loyers, 'total_retenues' => (float) $decompte->total_retenues + $loyers,
                    ] : []));
                    $retenueLoyers->solder($impayes, $montants['impute_caution']);
                    if ($loyers > 0 && $dossier) {
                        $dossier->journaliser('calcul', 'Service de l’hébergement', 'Loyers impayés retranchés de la caution : '.formatSystemAmount($loyers).'.');
                        if ($montants['caution_a_restituer'] <= 0) {
                            $dossier->statut = RemboursementCaution::SANS_OBJET;
                        }
                        $dossier->save();
                    }
                }
                $lignes[] = [$decompte->getKey(), $decompte->etudiant_id, $loyers, $avant, $montants['caution_a_restituer'], $restitue ? 'déjà restituée : à vérifier' : 'à corriger'];
            }
            // Sans --appliquer, le calcul est fait puis annulé : l'aperçu tient compte des décomptes successifs.
            if (! $this->option('appliquer')) {
                DB::rollBack();
                DB::beginTransaction();
            }

            return $lignes;
        });

        if (! $lignes) {
            $this->info('Tous les décomptes sont à jour.');

            return self::SUCCESS;
        }
        $this->table(['Décompte', 'Étudiant', 'Loyers impayés', 'À restituer (avant)', 'À restituer (recalculé)', 'État'], $lignes);
        $this->option('appliquer')
            ? $this->info('Corrections enregistrées.')
            : $this->warn('Aperçu : relancez avec --appliquer pour enregistrer.');

        return self::SUCCESS;
    }

    /** Loyers restant dus à la fin du séjour quitté. */
    private function impayes(DepartureSettlement $decompte, RetenueLoyersSortie $retenueLoyers): array
    {
        $sejour = AssignationChambre::find(DepartureRequest::find($decompte->demande_sortie_id)?->assignation_id);

        return $sejour ? $retenueLoyers->impayes((string) $decompte->etudiant_id, $sejour, $sejour->date_fin ?? $decompte->created_at) : [];
    }
}
