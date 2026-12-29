<?php

namespace App\Http\Services;

use App\Models\AssignationChambre;
use App\Models\Loyer;
use App\Services\EtudiantPaiements;
use Carbon\CarbonInterface;
use Illuminate\Validation\ValidationException;

/**
 * Loyers impayés retranchés de la caution au décompte de sortie (docs/notes/remboursement-caution.md). Calculés à la
 * clôture du séjour seulement : tant que l'étudiant est en cité, aucun écran n'annonce cette retenue.
 */
class RetenueLoyersSortie
{
    public function __construct(private EtudiantPaiements $paiements) {}

    /**
     * Mois de loyer restant dus jusqu'au mois de sortie, du plus ancien au plus récent : loyers facturés non soldés (tous
     * séjours) et mois du séjour jamais facturés, comme dans « Loyers impayés ».
     *
     * @return list<array{mois: string, periode: string, loyer_id: ?string, amount: float}>
     */
    public function impayes(string $etudiantId, AssignationChambre $sejour, CarbonInterface $sortie): array
    {
        // Un paiement en ligne vérifié au même moment attend la fin du décompte.
        $factures = Loyer::toutesCitesAutorisees()->where('etudiant_id', $etudiantId)->lockForUpdate()->pluck('id_loyer')->all();

        return collect($this->paiements->loyersDuDossier($etudiantId, $sejour))
            ->filter(fn (array $m) => $m['reste'] > 0 && $m['cle'] <= $sortie->format('Y-m'))
            ->sortBy('cle')
            ->map(fn (array $m) => [
                'mois' => $m['cle'],
                'periode' => $m['periode'],
                'loyer_id' => in_array($m['id'], $factures, true) ? $m['id'] : null,
                'amount' => round($m['reste'], 2),
            ])->values()->all();
    }

    /**
     * Impute la part de caution retenue sur les loyers, du plus ancien au plus récent : un loyer facturé réglé par la
     * caution n'est plus réclamé. Aucun paiement n'est créé, la caution ayant déjà été encaissée.
     *
     * @param  list<array{mois: string, periode: string, loyer_id: ?string, amount: float}>  $impayes
     */
    public function solder(array $impayes, float $impute): void
    {
        foreach ($impayes as $mois) {
            $part = round(min($impute, $mois['amount']), 2);
            if ($part <= 0) {
                return;
            }
            $impute -= $part;
            $loyer = $mois['loyer_id'] ? Loyer::toutesCitesAutorisees()->find($mois['loyer_id']) : null;
            if (! $loyer) {
                continue;
            }
            $loyer->total_paye = round((float) $loyer->total_paye + $part, 2);
            $loyer->solde_restant = round(max(0, (float) $loyer->solde_restant - $part), 2);
            $loyer->date_dernier_paiement = now();
            $loyer->notes = trim($loyer->notes."\n".formatSystemAmount($part).' retenus sur la caution au décompte de sortie du '.now()->format('d/m/Y').'.');
            if ((float) $loyer->solde_restant <= 0) {
                $loyer->statut = 'termine';
                $loyer->date_paiement = now();
            }
            $loyer->save();
        }
    }

    /**
     * Correction des retenues : ajuste chaque loyer facturé de la différence entre la part de caution qui le réglait et
     * la nouvelle. Un loyer dont la retenue baisse redevient dû d'autant (il reste à encaisser ou à enregistrer).
     *
     * @param  list<array{loyer_id: ?string, amount: float}>  $avant
     * @param  list<array{loyer_id: ?string, amount: float}>  $apres  mêmes lignes, dans le même ordre
     */
    public function corriger(array $avant, float $imputeAvant, array $apres, float $imputeApres): void
    {
        foreach ($avant as $i => $mois) {
            $ancienne = round(min($imputeAvant, (float) $mois['amount']), 2);
            $nouvelle = round(min($imputeApres, (float) $apres[$i]['amount']), 2);
            $imputeAvant -= $ancienne;
            $imputeApres -= $nouvelle;
            $ecart = round($nouvelle - $ancienne, 2);
            $loyer = $ecart != 0.0 && ! empty($mois['loyer_id'])
                ? Loyer::toutesCitesAutorisees()->lockForUpdate()->find($mois['loyer_id']) : null;
            if (! $loyer) {
                continue;
            }
            if ($ecart > round((float) $loyer->solde_restant, 2)) {
                throw ValidationException::withMessages(['retenues' => 'Le loyer de '.($mois['periode'] ?? 'ce mois').' est déjà réglé : il ne peut plus être retenu sur la caution.']);
            }
            $loyer->total_paye = round((float) $loyer->total_paye + $ecart, 2);
            $loyer->solde_restant = round((float) $loyer->solde_restant - $ecart, 2);
            $solde = (float) $loyer->solde_restant <= 0;
            $loyer->statut = $solde ? 'termine' : ($loyer->date_limit_paiement?->isBefore(today()) ? 'en_retard' : 'actif');
            $loyer->date_paiement = $solde ? now() : null;
            $loyer->notes = trim($loyer->notes."\nRetenue sur la caution corrigée le ".now()->format('d/m/Y').' : '.formatSystemAmount($ancienne).' → '.formatSystemAmount($nouvelle).'.');
            $loyer->save();
        }
    }
}
