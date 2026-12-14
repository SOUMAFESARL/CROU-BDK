<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <title>Reçu de remboursement de caution {{ $remboursement->reference }}</title>
    {{-- Reçu de remboursement de caution (RemboursementCautionService::recu) : admin › Paiements › Remboursement de caution et espace étudiant › Mes demandes. --}}
    <style>
        @page { margin: 14mm 14mm; }
        body { font-family: DejaVu Sans, sans-serif; font-size: 10px; color: #1f2328; }
        table { width: 100%; border-collapse: collapse; }
        .institution td { vertical-align: middle; padding: 0; }
        .institution td.logo { width: 70px; }
        .institution img { height: 58px; width: auto; }
        .institution .nom { font-size: 14px; color: #006400; }
        .institution .sous-titre { margin-top: 3px; font-size: 9px; color: #54595f; }
        .institution td.numero { text-align: right; width: 210px; }
        .numero .titre { font-size: 14px; color: #1f2328; }
        .numero .ref { margin-top: 3px; font-size: 10px; color: #006400; }
        .numero .date { margin-top: 2px; font-size: 9px; color: #54595f; }
        .filet { border-top: 2px solid #006400; margin: 10px 0 12px; }
        h2 { margin: 0 0 5px; font-size: 10px; font-weight: normal; color: #006400; text-transform: uppercase; letter-spacing: 0.5px; }
        .bloc { margin-bottom: 12px; }
        .grille td { padding: 4px 6px; border: 1px solid #e6e9e2; vertical-align: top; }
        .grille td.terme { width: 34%; background: #f8f8f8; color: #54595f; }
        .montant { margin-bottom: 12px; padding: 10px 12px; background: #ebf8de; border: 1px solid #86bb46; }
        .montant td { padding: 0; vertical-align: middle; }
        .montant .libelle { color: #54595f; font-size: 10px; }
        .montant .valeur { text-align: right; font-size: 17px; color: #006400; }
        .calcul th, .calcul td { padding: 3px 6px; border: 1px solid #e6e9e2; text-align: left; }
        .calcul th { background: #ebf8de; color: #006400; font-weight: normal; }
        .calcul td.somme { text-align: right; white-space: nowrap; }
        .calcul tr.total td { background: #f8f8f8; color: #006400; }
        .signatures { margin-top: 18px; }
        .signatures td { width: 50%; vertical-align: top; padding: 0 6px; color: #54595f; }
        .signatures .zone { margin-top: 4px; height: 50px; border: 1px dashed #c9cfc4; }
        .pied { position: fixed; bottom: 0; left: 0; right: 0; font-size: 8px; color: #54595f; border-top: 1px solid #e6e9e2; padding-top: 4px; }
    </style>
</head>
<body>
    @php
        $logo = systemLogoDocument();
        $sortie = $remboursement->demandeSortie;
        $montant = formatSystemAmount((float) $remboursement->montant_verse);
    @endphp

    <table class="institution">
        <tr>
            @if (str_starts_with($logo, 'data:'))
                <td class="logo"><img src="{{ $logo }}" alt="Logo"></td>
            @endif
            <td>
                <div class="nom">{{ systemAppName() }}</div>
                <div class="sous-titre">{{ systemFullName() }} · Service de l’hébergement</div>
            </td>
            <td class="numero">
                <div class="titre">Reçu de remboursement de caution</div>
                <div class="ref">N° {{ $remboursement->reference }}</div>
                <div class="date">Versé le {{ $remboursement->date_versement?->format('d/m/Y') ?? '—' }}</div>
            </td>
        </tr>
    </table>
    <div class="filet"></div>

    <div class="bloc">
        <h2>Bénéficiaire</h2>
        <table class="grille">
            <tr><td class="terme">Civilité</td><td>{{ $civilite ?? '—' }}</td></tr>
            <tr><td class="terme">Nom et prénoms</td><td>{{ $etudiant?->name ?: '—' }}</td></tr>
            <tr><td class="terme">Matricule</td><td>{{ $etudiant?->matricule ?: '—' }}</td></tr>
            <tr><td class="terme">Dernier logement</td><td>{{ $logement ?: '—' }}</td></tr>
            <tr><td class="terme">Date de sortie</td><td>{{ $sortie?->date_sortie_prevue?->format('d/m/Y') ?? '—' }}</td></tr>
        </table>
    </div>

    <div class="montant">
        <table>
            <tr>
                <td class="libelle">Montant remboursé</td>
                <td class="valeur">{{ $montant }}</td>
            </tr>
        </table>
    </div>

    <div class="bloc">
        <h2>Calcul du remboursement</h2>
        <table class="calcul">
            <thead><tr><th>Élément</th><th style="text-align: right;">Montant</th></tr></thead>
            <tbody>
                <tr><td>Caution versée</td><td class="somme">{{ formatSystemAmount($calcul['caution']) }}</td></tr>
                @if ($calcul['preavis'] && $calcul['preavis']['penalite'] > 0)
                    <tr><td>Pénalité de préavis ({{ $calcul['preavis']['effectif'] }} j sur {{ $calcul['preavis']['requis'] }} j requis)</td><td class="somme">− {{ formatSystemAmount($calcul['preavis']['penalite']) }}</td></tr>
                @endif
                @foreach ($calcul['degradations'] as $retenue)
                    <tr><td>Dégradation : {{ $retenue['libelle'] }}</td><td class="somme">− {{ formatSystemAmount($retenue['montant']) }}</td></tr>
                @endforeach
                @if ($calcul['total_retenues'] <= 0)
                    <tr><td>Aucune retenue</td><td class="somme">{{ formatSystemAmount(0) }}</td></tr>
                @endif
                <tr class="total"><td>Montant remboursé</td><td class="somme">{{ $montant }}</td></tr>
            </tbody>
        </table>
    </div>

    <div class="bloc">
        <h2>Versement</h2>
        <table class="grille">
            <tr><td class="terme">Mode de versement</td><td>{{ $mode ?: '—' }}</td></tr>
            @if ($remboursement->reference_versement)
                <tr><td class="terme">Référence de la transaction</td><td>{{ $remboursement->reference_versement }}</td></tr>
            @endif
            @if ($remboursement->telephone_versement && in_array($remboursement->mode_reglement, \App\Models\RemboursementCaution::MODES_MOBILES, true))
                <tr><td class="terme">Numéro crédité</td><td>{{ $remboursement->telephone_versement }}</td></tr>
            @endif
            @if ($remboursement->titulaire && $remboursement->mode_reglement !== 'especes')
                <tr><td class="terme">Titulaire du compte</td><td>{{ $remboursement->titulaire }}</td></tr>
            @endif
            @if ($numeroPaiement)
                <tr><td class="terme">N° de l’opération comptable</td><td>{{ $numeroPaiement }}</td></tr>
            @endif
            <tr><td class="terme">Date du versement</td><td>{{ $remboursement->date_versement?->format('d/m/Y à H:i') ?? '—' }}</td></tr>
        </table>
    </div>

    <table class="signatures">
        <tr>
            <td>Pour le service de l’hébergement<div class="zone"></div></td>
            <td>Le bénéficiaire<div class="zone"></div></td>
        </tr>
    </table>

    <div class="pied">
        {{ systemAppName() }} — Reçu de remboursement n° {{ $remboursement->reference }} édité le {{ now()->format('d/m/Y à H:i') }}. Ce reçu solde la caution versée pour le séjour mentionné.
    </div>
</body>
</html>
