<?php

namespace App\Http\Services;

use App\Models\AssignationChambre;
use App\Models\DepartureRequest;
use App\Models\DepartureSettlement;
use App\Models\Paiement;
use App\Models\RemboursementCaution;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Schema;

/**
 * Caution disponible d'un résident, calculée sur ses paiements : quel que soit l'écran d'encaissement (« Nouveau paiement »,
 * admission directe…), tout paiement validé de type « caution » compte. La table `cautions` n'est remplie que par
 * l'admission directe : elle ne fait plus foi pour le décompte de sortie. La caution suit l'étudiant : la cité choisie
 * dans la barre du haut n'en change pas le montant.
 */
class CautionResident
{
    /** Type de paiement encaissant la caution (la restitution porte le même type, au statut `rembourse`). */
    public const TYPE = 'caution';

    /**
     * Cautions versées, moins celles déjà réglées par les décomptes de sortie précédents (retenues + à restituer).
     *
     * @param  DepartureSettlement|null  $decompte  décompte à recalculer : seuls les décomptes établis avant lui sont déduits
     */
    public function disponible(string $etudiantId, ?DepartureSettlement $decompte = null): float
    {
        $verse = (float) Paiement::deLEtudiant($etudiantId)
            ->where('type_paiement', self::TYPE)->where('statut_paiement', 'valide')
            ->sum('montant');
        $precedents = DepartureSettlement::toutesCitesAutorisees()->where('etudiant_id', $etudiantId)
            ->when($decompte, fn ($q) => $q->whereKeyNot($decompte->getKey())->where('created_at', '<', $decompte->created_at))
            ->get(['id_decompte', 'caution_disponible', 'impute_caution']);
        // Caution reportée sur un nouveau séjour (réadmission sans remboursement) : seules les retenues l'ont entamée.
        $reportes = $precedents->isNotEmpty() && Schema::hasTable('remboursements_caution')
            ? RemboursementCaution::toutesCitesAutorisees()->where('statut', RemboursementCaution::REPORTE)->whereIn('decompte_id', $precedents->pluck('id_decompte'))->pluck('decompte_id')->all()
            : [];
        $regle = $precedents->sum(fn (DepartureSettlement $d) => (float) (in_array($d->id_decompte, $reportes, true) ? $d->impute_caution : $d->caution_disponible));

        return round(max(0, $verse - $regle), 2);
    }

    /**
     * Caution que le CROU détient encore pour l'étudiant : cautions versées, moins les remboursements effectués et les
     * retenues imputées par les décomptes de sortie. Positive pour un résident en place ou un ancien résident qui n'a
     * pas récupéré sa caution : à sa réadmission, aucune caution ne lui est demandée.
     */
    public function conservee(string $etudiantId): float
    {
        if (! Schema::hasTable('paiements')) {
            return 0.0;
        }
        $parStatut = Paiement::deLEtudiant($etudiantId)->where('type_paiement', self::TYPE)
            ->whereIn('statut_paiement', ['valide', 'rembourse'])
            ->groupBy('statut_paiement')->selectRaw('statut_paiement, SUM(montant) as total')->pluck('total', 'statut_paiement');
        $retenues = Schema::hasTable('departure_settlements')
            ? (float) DepartureSettlement::toutesCitesAutorisees()->where('etudiant_id', $etudiantId)->sum('impute_caution')
            : 0.0;

        return round(max(0, (float) ($parStatut['valide'] ?? 0) - (float) ($parStatut['rembourse'] ?? 0) - $retenues), 2);
    }

    /**
     * Mois de caution exigés à l'entrée : en réadmission, aucun si l'étudiant n'a pas récupéré sa caution
     * (`conservee`), sinon ceux du volet réadmission de la campagne.
     */
    public function moisExiges(string $volet, int $moisCampagne, ?string $etudiantId): int
    {
        return $volet === 'readmission' && $etudiantId && $this->conservee($etudiantId) > 0 ? 0 : $moisCampagne;
    }

    /**
     * Nouveau séjour de l'étudiant après sa sortie (réadmission confirmée) : la caution non remboursée y est reportée.
     */
    public function nouveauSejour(DepartureRequest $sortie): bool
    {
        return $this->sejoursConfirmes()->where('etudiant_id', $sortie->etudiant_id)
            ->when($sortie->assignation_id, fn ($q) => $q->where('id_assignation', '!=', $sortie->assignation_id))
            ->when($sortie->created_at, fn ($q) => $q->where('created_at', '>', $sortie->created_at))
            ->exists();
    }

    /**
     * Étudiants actuellement logés parmi ceux donnés, en une requête : seuls ceux-là peuvent avoir été réadmis
     * (`nouveauSejour`, vérifié ensuite sortie par sortie).
     *
     * @param  iterable<string>  $etudiants
     * @return list<string>
     */
    public function loges(iterable $etudiants): array
    {
        return $this->sejoursConfirmes()->whereIn('etudiant_id', collect($etudiants)->unique()->values())
            ->distinct()->pluck('etudiant_id')->all();
    }

    private function sejoursConfirmes(): Builder
    {
        return AssignationChambre::query()->where('statut', 'confirmee')
            ->where(fn ($q) => $q->whereNull('date_fin')->orWhere('date_fin', '>', now()));
    }

    /**
     * Répartition des retenues entre la caution et l'étudiant (colonnes du décompte de sortie).
     *
     * @return array{caution_disponible: float, impute_caution: float, caution_a_restituer: float, solde_debiteur: float}
     */
    public function repartir(float $retenues, float $disponible): array
    {
        $impute = min($retenues, $disponible);

        return [
            'caution_disponible' => $disponible,
            'impute_caution' => $impute,
            'caution_a_restituer' => round($disponible - $impute, 2),
            'solde_debiteur' => round($retenues - $impute, 2),
        ];
    }
}
