<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Aucune pénalité de préavis ne s'applique plus à la sortie : la durée du préavis reste paramétrable (date de sortie
 * minimale), mais un préavis trop court n'entraîne plus de retenue sur la caution.
 *
 * Les pénalités des décomptes dont la caution n'a pas encore été restituée sont retirées des retenues (et la caution à
 * restituer / le solde débiteur recalculés) ; les décomptes déjà restitués sont laissés tels quels.
 * Les colonnes sont ensuite supprimées. Opération de données non réversible : down ne recrée que les colonnes.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('departure_settlements') && Schema::hasColumn('departure_settlements', 'penalite_preavis')) {
            $restitution = Schema::hasColumn('departure_settlements', 'date_restitution');
            $repartition = Schema::hasColumn('departure_settlements', 'caution_disponible');

            DB::table('departure_settlements')
                ->where('penalite_preavis', '>', 0)
                ->when($restitution, fn ($q) => $q->whereNull('date_restitution'))
                ->orderBy('id_decompte')
                ->get()
                ->each(function ($decompte) use ($repartition) {
                    $retenues = max(0, round((float) $decompte->total_retenues - (float) $decompte->penalite_preavis, 2));
                    $champs = ['total_retenues' => $retenues];
                    if ($repartition) {
                        $disponible = (float) $decompte->caution_disponible;
                        $impute = min($retenues, $disponible);
                        $champs += [
                            'impute_caution' => $impute,
                            'caution_a_restituer' => round($disponible - $impute, 2),
                            'solde_debiteur' => round($retenues - $impute, 2),
                        ];
                    }
                    DB::table('departure_settlements')->where('id_decompte', $decompte->id_decompte)->update($champs);
                });

            Schema::table('departure_settlements', fn (Blueprint $table) => $table->dropColumn('penalite_preavis'));
        }

        if (Schema::hasTable('departure_settings') && Schema::hasColumn('departure_settings', 'late_notice_penalty')) {
            Schema::table('departure_settings', fn (Blueprint $table) => $table->dropColumn('late_notice_penalty'));
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('departure_settings') && ! Schema::hasColumn('departure_settings', 'late_notice_penalty')) {
            Schema::table('departure_settings', fn (Blueprint $table) => $table->decimal('late_notice_penalty', 12, 2)->default(0)->after('notice_days'));
        }
        if (Schema::hasTable('departure_settlements') && ! Schema::hasColumn('departure_settlements', 'penalite_preavis')) {
            Schema::table('departure_settlements', fn (Blueprint $table) => $table->decimal('penalite_preavis', 12, 2)->default(0)->after('preavis_effectif_jours'));
        }
    }
};
