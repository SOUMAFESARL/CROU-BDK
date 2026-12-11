<?php

namespace App\Console\Commands;

use App\Http\Services\CautionResident;
use App\Models\DepartureSettlement;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/** Rectifie les décomptes de sortie établis avant la prise en compte des paiements de caution (CautionResident). */
class RecalculerCautionsDepart extends Command
{
    protected $signature = 'departs:recalculer-cautions {--appliquer : Enregistre les corrections (sans cette option, elles sont seulement affichées)}';

    protected $description = 'Recalculer la caution des décomptes de sortie dont la restitution n’a pas encore été enregistrée.';

    public function handle(CautionResident $cautions): int
    {
        $lignes = DB::transaction(function () use ($cautions) {
            $lignes = [];
            // Ordre chronologique : un décompte corrigé compte dans le calcul des suivants du même étudiant.
            foreach (DepartureSettlement::orderBy('created_at')->lockForUpdate()->get() as $decompte) {
                $montants = $cautions->repartir((float) $decompte->total_retenues, $cautions->disponible((string) $decompte->etudiant_id, $decompte));
                $avant = (float) $decompte->caution_a_restituer;
                $change = collect($montants)->contains(fn ($montant, $champ) => abs($montant - (float) $decompte->$champ) >= 0.01);
                if (! $change) {
                    continue;
                }
                // Caution déjà remise à l'étudiant : à vérifier par un agent, jamais modifié ici.
                $restitue = $decompte->date_restitution !== null;
                if (! $restitue) {
                    $decompte->update($montants);
                }
                $lignes[] = [$decompte->getKey(), $decompte->etudiant_id, $avant, $montants['caution_a_restituer'], $restitue ? 'déjà restituée : à vérifier' : 'à corriger'];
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
        $this->table(['Décompte', 'Étudiant', 'À restituer (avant)', 'À restituer (recalculé)', 'État'], $lignes);
        $this->option('appliquer')
            ? $this->info('Corrections enregistrées.')
            : $this->warn('Aperçu : relancez avec --appliquer pour enregistrer.');

        return self::SUCCESS;
    }
}
