<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Rattache chaque pièce (`document_etudiant`) à la demande avec laquelle elle a été déposée : la fiche d'une demande
 * n'affiche plus les pièces d'une autre demande de la même campagne (demande supprimée puis redéposée, par exemple).
 *
 * Pièces existantes : rattachées à la demande de l'étudiant pour la même campagne déposée au moment le plus proche.
 * Une demande supprimée (connue par son dépôt dans `dossier_transitions`) déposée à moins de deux minutes de la pièce
 * l'emporte : la pièce reste attachée à cette demande disparue et n'apparaît plus sur les autres.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('document_etudiant')) {
            return;
        }

        if (! Schema::hasColumn('document_etudiant', 'demande_id')) {
            Schema::table('document_etudiant', function (Blueprint $table) {
                $table->string('demande_id', 36)->nullable()->after('id_campagne')->index();
            });
        }

        $this->rattacherPiecesExistantes();
    }

    public function down(): void
    {
        if (Schema::hasColumn('document_etudiant', 'demande_id')) {
            Schema::table('document_etudiant', function (Blueprint $table) {
                $table->dropIndex(['demande_id']);
                $table->dropColumn('demande_id');
            });
        }
    }

    private function rattacherPiecesExistantes(): void
    {
        if (! Schema::hasTable('demande')) {
            return;
        }

        $depotsSupprimes = Schema::hasTable('dossier_transitions')
            ? DB::table('dossier_transitions')->whereNull('ancien_etat')->where('acteur_type', 'etudiant')
                ->whereNotIn('demande_id', DB::table('demande')->select('id_demande'))
                ->get(['demande_id', 'acteur_id', 'created_at'])->groupBy('acteur_id')
            : collect();

        DB::table('document_etudiant')->whereNull('demande_id')->whereNotNull('id_campagne')
            ->chunkById(500, function ($pieces) use ($depotsSupprimes) {
                $demandes = DB::table('demande')->whereIn('etudiant_id', $pieces->pluck('etudiant_id')->unique())
                    ->get(['id_demande', 'etudiant_id', 'campagne_id', 'created_at'])
                    ->groupBy(fn ($demande) => $demande->etudiant_id.'|'.$demande->campagne_id);

                foreach ($pieces as $piece) {
                    $deposeeLe = $piece->created_at ? Carbon::parse($piece->created_at) : null;
                    $ecart = fn ($date) => $deposeeLe && $date ? abs($deposeeLe->diffInSeconds(Carbon::parse($date))) : PHP_INT_MAX;

                    $demande = collect($demandes->get($piece->etudiant_id.'|'.$piece->id_campagne))
                        ->sortBy(fn ($demande) => $ecart($demande->created_at))->first();
                    $supprimee = collect($depotsSupprimes->get($piece->etudiant_id))
                        ->filter(fn ($depot) => $ecart($depot->created_at) <= 120)
                        ->sortBy(fn ($depot) => $ecart($depot->created_at))->first();

                    $choix = $supprimee && (! $demande || $ecart($supprimee->created_at) < $ecart($demande->created_at))
                        ? $supprimee->demande_id
                        : $demande?->id_demande;

                    if ($choix) {
                        DB::table('document_etudiant')->where('id_document', $piece->id_document)->update(['demande_id' => $choix]);
                    }
                }
            }, 'id_document');
    }
};
