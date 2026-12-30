<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Sortie décidée par la clôture d'une campagne : la campagne est gardée sur la demande de sortie. Pour ces sorties, le
 * remboursement de la caution n'est plus ouvert automatiquement, c'est à l'étudiant de le demander (sinon sa caution est
 * conservée pour sa réadmission). Une demande faite par l'étudiant ou par l'administration avant la clôture reste vide.
 *
 * Reprise des clôtures déjà faites : la campagne est renseignée sur leurs sorties, et les dossiers de remboursement
 * ouverts par le service pour ces sorties sont retirés s'ils n'ont eu aucune suite (ni réponse de l'étudiant, ni
 * validation du service). L'étudiant peut toujours faire sa demande : le montant reste dans son décompte de sortie.
 *
 * Idempotente.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('departure_requests')) {
            return;
        }
        if (! Schema::hasColumn('departure_requests', 'campagne_cloturee_id')) {
            Schema::table('departure_requests', fn (Blueprint $table) => $table->string('campagne_cloturee_id', 150)->nullable()->index());
        }

        $this->reprendreClotures();
    }

    private function reprendreClotures(): void
    {
        if (! Schema::hasTable('assignation_chambres') || ! Schema::hasTable('campagne') || ! Schema::hasColumn('campagne', 'cloturee_at')) {
            return;
        }

        $sorties = [];
        foreach (DB::table('campagne')->whereNotNull('cloturee_at')->pluck('cloturee_at', 'id_campagne') as $campagne => $clotureeLe) {
            $ids = DB::table('departure_requests')
                ->whereNull('campagne_cloturee_id')
                // Observation écrite par la clôture (CampagneService::cloturerCampagne).
                ->where('observations', 'like', 'Clôture de la campagne « %')
                ->whereIn('assignation_id', DB::table('assignation_chambres')->where('campagne_id', $campagne)->select('id_assignation'))
                // Créée par la clôture : une demande plus ancienne, reprise par la clôture, garde son origine.
                ->where('created_at', '>=', Carbon::parse($clotureeLe)->subMinutes(10))
                ->pluck('id_demande_sortie')->all();
            foreach (array_chunk($ids, 500) as $lot) {
                DB::table('departure_requests')->whereIn('id_demande_sortie', $lot)->update(['campagne_cloturee_id' => $campagne]);
            }
            $sorties = [...$sorties, ...$ids];
        }

        if ($sorties === [] || ! Schema::hasTable('remboursements_caution')) {
            return;
        }
        // Une expulsion ouvre toujours le remboursement automatiquement : ses dossiers sont gardés.
        if (Schema::hasColumn('departure_requests', 'sanction_id')) {
            $sorties = array_diff($sorties, DB::table('departure_requests')->whereNotNull('sanction_id')->pluck('id_demande_sortie')->all());
        }
        foreach (array_chunk($sorties, 500) as $lot) {
            DB::table('remboursements_caution')->whereIn('demande_sortie_id', $lot)
                ->where('origine', 'administration')->where('statut', 'a_verifier')
                ->whereNull('date_demande')->whereNull('date_validation')
                ->delete();
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('departure_requests') && Schema::hasColumn('departure_requests', 'campagne_cloturee_id')) {
            Schema::table('departure_requests', function (Blueprint $table) {
                $table->dropIndex(['campagne_cloturee_id']);
                $table->dropColumn('campagne_cloturee_id');
            });
        }
    }
};
