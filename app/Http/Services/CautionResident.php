<?php

namespace App\Http\Services;

use App\Models\DepartureSettlement;
use App\Models\Paiement;

/**
 * Caution disponible d'un résident, calculée sur ses paiements : quel que soit l'écran d'encaissement (« Nouveau paiement »,
 * admission directe…), tout paiement validé de type « caution » compte. La table `cautions` n'est remplie que par
 * l'admission directe : elle ne fait plus foi pour le décompte de sortie.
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
        $verse = (float) Paiement::where('resident_id', $etudiantId)
            ->where('type_paiement', self::TYPE)->where('statut_paiement', 'valide')
            ->sum('montant');
        $regle = (float) DepartureSettlement::where('etudiant_id', $etudiantId)
            ->when($decompte, fn ($q) => $q->whereKeyNot($decompte->getKey())->where('created_at', '<', $decompte->created_at))
            ->sum('caution_disponible');

        return round(max(0, $verse - $regle), 2);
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
