<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <title>Procès-verbal de la commission · {{ $rapport->reference }}</title>
    <style>
        @page { margin: 18mm 16mm; }
        body { font-family: DejaVu Sans, sans-serif; color: #1f2923; font-size: 10px; }
        .institution { text-align: center; color: #14522b; margin-bottom: 15px; }
        .institution img { height: 55px; margin-top: 8px; }
        .institution strong { font-size: 13px; }
        h1 { font-size: 18px; text-align: center; border-top: 2px solid #14522b; padding-top: 10px; margin-bottom: 4px; }
        .reference { text-align: center; margin: 0 0 14px; color: #44554d; }
        h2 { font-size: 12px; color: #14522b; border-bottom: 1px solid #c9d8cd; padding-bottom: 4px; margin: 15px 0 5px; page-break-after: avoid; }
        h3 { font-size: 10px; margin: 6px 0 2px; page-break-after: avoid; }
        table { width: 100%; border-collapse: collapse; }
        th, td { border: 1px solid #dbe4dd; padding: 6px; text-align: left; vertical-align: top; }
        th { background: #edf5ee; width: 32%; }
        .contenu { white-space: pre-wrap; overflow-wrap: break-word; margin: 0 0 5px; }
    </style>
</head>
<body>
    @php
        $logo = systemLogoDocument();
        $valeur = fn ($champ) => filled($contenu[$champ] ?? null) ? $contenu[$champ] : '—';
        $date = filled($contenu['date'] ?? null) ? \Illuminate\Support\Carbon::parse($contenu['date'])->format('d/m/Y') : '—';
    @endphp
    <div class="institution">
        <strong>RÉPUBLIQUE DE CÔTE D’IVOIRE</strong><br>
        Union – Discipline – Travail<br>
        Ministère de l’Enseignement supérieur et de la Recherche scientifique<br>
        @if (str_starts_with($logo, 'data:'))
            <img src="{{ $logo }}" alt="Logo"><br>
        @endif
        <strong>{{ $contenu['etablissement'] ?? systemAppName() }}</strong>
    </div>

    <h1>Procès-verbal de la commission</h1>
    <p class="reference">{{ $rapport->reference }} · Année universitaire {{ $valeur('annee') }}</p>
    <table>
        <tr><th>Objet</th><td>{{ $valeur('objet') }}</td></tr>
        <tr><th>Date et lieu</th><td>{{ $date }} · {{ $valeur('lieu') }}</td></tr>
        <tr><th>Début et fin</th><td>{{ $valeur('heure_debut') }} – {{ $valeur('heure_fin') }}</td></tr>
        <tr><th>Président de séance</th><td>{{ $valeur('president') }}</td></tr>
        <tr><th>Secrétaire ou rapporteur</th><td>{{ $valeur('secretaire') }}</td></tr>
        <tr><th>Nature de la réunion</th><td>{{ ucfirst($valeur('nature')) }}</td></tr>
    </table>

    @foreach ([
        'I. Contexte et objet' => ['contexte' => ''],
        'II. Participants' => ['presents' => 'Membres présents', 'absents_excuses' => 'Membres absents excusés', 'absents_non_excuses' => 'Membres absents non excusés', 'invites' => 'Personnes invitées'],
        'III. Ordre du jour' => ['ordre_jour' => ''],
        'IV. Déroulement de la séance' => ['deroulement' => ''],
        'V. Décisions et délibérations' => ['decisions' => ''],
        'VI. Recommandations et plan d’action' => ['recommandations' => ''],
        'VII. Divers' => ['divers' => ''],
    ] as $section => $champs)
        <h2>{{ $section }}</h2>
        @if (array_key_exists('decisions', $champs))
            <p>{{ $rapport->demandes_validees }} dossier(s) validé(s), {{ $rapport->demandes_en_attente }} en file d’attente et {{ $rapport->demandes_en_echec }} resté(s) dans la liste provisoire.</p>
        @endif
        @foreach ($champs as $champ => $libelle)
            @if ($libelle !== '')
                <h3>{{ $libelle }}</h3>
            @endif
            <div class="contenu">{{ $valeur($champ) }}</div>
        @endforeach
    @endforeach
</body>
</html>
