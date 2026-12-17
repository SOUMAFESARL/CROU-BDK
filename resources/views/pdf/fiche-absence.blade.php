<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <title>Demande d’autorisation d’absence {{ $absence->numero }}</title>
    {{-- Fiche d'une demande d'absence (AbsenceService::fiche) : espace étudiant › Mes demandes › Absence et admin › Absences. --}}
    <style>
        @page { margin: 14mm 14mm 18mm; }
        body { font-family: DejaVu Sans, sans-serif; font-size: 10px; color: #1f2328; }
        table { width: 100%; border-collapse: collapse; }
        .institution td { vertical-align: middle; padding: 0; }
        .institution td.logo { width: 70px; }
        .institution img { height: 58px; width: auto; }
        .institution .nom { font-size: 14px; color: #006400; }
        .institution .sous-titre { margin-top: 3px; font-size: 9px; color: #54595f; }
        .filet { border-top: 2px solid #006400; margin: 10px 0 14px; }
        .titre { text-align: center; font-size: 15px; }
        .reference { margin: 4px 0 14px; text-align: center; color: #54595f; }
        h2 { margin: 0 0 5px; font-size: 10px; font-weight: normal; color: #006400; text-transform: uppercase; letter-spacing: 0.5px; }
        .bloc { margin-bottom: 14px; }
        .grille td { padding: 5px 6px; border: 1px solid #e6e9e2; vertical-align: top; }
        .grille td.terme { width: 34%; background: #f8f8f8; color: #54595f; }
        .decision { margin-bottom: 14px; padding: 10px 12px; border: 1px solid #c9cfc4; background: #f8f8f8; }
        .decision .resultat { font-size: 13px; }
        .decision .mention { margin-top: 3px; color: #54595f; }
        .accordee { border-color: #86bb46; background: #ebf8de; }
        .accordee .resultat { color: #006400; }
        .rejetee { border-color: #e5b5b5; background: #fdf3f3; }
        .rejetee .resultat { color: #b42318; }
        .signature { width: 50%; margin-left: 50%; text-align: center; page-break-inside: avoid; }
        .signature .fonction { color: #54595f; }
        .signature .zone { height: 80px; margin: 6px 0; }
        .signature img { max-height: 80px; max-width: 240px; }
        .pied { position: fixed; bottom: -8mm; left: 0; right: 0; font-size: 8px; color: #54595f; border-top: 1px solid #e6e9e2; padding-top: 4px; }
    </style>
</head>
<body>
    @php
        $logo = systemLogoDocument();
        $etudiant = $absence->etudiant;
        $logement = collect([
            $absence->chambre?->numero_chambre ? 'Chambre '.$absence->chambre->numero_chambre : null,
            $absence->numeroLit() ? 'Lit '.$absence->numeroLit() : null,
            $absence->chambre?->batiment?->name,
            $absence->cite?->name,
        ])->filter()->join(' · ');
        ['matricule' => $matricule, 'numero_table' => $numeroTable] = \App\Http\Services\AbsenceService::identifiants($etudiant);
        $decideur = \App\Models\AbsenceEtudiant::DECIDEURS[$absence->type];
        $accordee = $absence->statut === \App\Models\AbsenceEtudiant::ACCORDEE;
        $rejetee = $absence->statut === \App\Models\AbsenceEtudiant::REJETEE;
    @endphp

    <div class="pied">
        {{ systemAppName() }} — Demande d’absence n° {{ $absence->numero }}, fiche éditée le {{ now()->format('d/m/Y à H:i') }}.
    </div>

    <table class="institution">
        <tr>
            @if (str_starts_with($logo, 'data:'))
                <td class="logo"><img src="{{ $logo }}" alt="Logo"></td>
            @endif
            <td>
                <div class="nom">{{ systemAppName() }}</div>
                <div class="sous-titre">{{ systemFullName() }} · Service Accueil et Logement</div>
            </td>
        </tr>
    </table>
    <div class="filet"></div>

    <div class="titre">Demande d’autorisation d’absence hors de Bondoukou</div>
    <div class="reference">N° {{ $absence->numero }} · déposée le {{ $absence->created_at?->format('d/m/Y à H:i') ?? '—' }}</div>

    <div class="bloc">
        <h2>Étudiant</h2>
        <table class="grille">
            <tr><td class="terme">Nom et prénoms</td><td>{{ $etudiant?->name ?: '—' }}</td></tr>
            <tr><td class="terme">{{ $numeroTable ? 'N° de table au bac' : 'Matricule' }}</td><td>{{ $matricule ?? $numeroTable ?? '—' }}</td></tr>
            <tr><td class="terme">Téléphone</td><td>{{ $etudiant?->telephone1 ?: '—' }}</td></tr>
            <tr><td class="terme">Logement</td><td>{{ $logement ?: '—' }}</td></tr>
        </table>
    </div>

    <div class="bloc">
        <h2>Absence demandée</h2>
        <table class="grille">
            <tr><td class="terme">Type d’absence</td><td>{{ \App\Models\AbsenceEtudiant::TYPES[$absence->type] }}</td></tr>
            <tr><td class="terme">Départ</td><td>{{ $absence->date_depart->format('d/m/Y à H:i') }}</td></tr>
            <tr><td class="terme">Retour</td><td>{{ $absence->date_retour->format('d/m/Y à H:i') }}</td></tr>
            <tr><td class="terme">Durée</td><td>{{ $absence->duree() }}</td></tr>
            <tr><td class="terme">Motif</td><td>{!! nl2br(e($absence->motif)) !!}</td></tr>
        </table>
    </div>

    <div class="decision {{ $absence->statut }}">
        @if ($accordee)
            <div class="resultat">Absence autorisée</div>
            <div class="mention">Accordée le {{ $absence->decide_at?->format('d/m/Y à H:i') }}.</div>
        @elseif ($rejetee)
            <div class="resultat">Demande rejetée</div>
            <div class="mention">Décision du {{ $absence->decide_at?->format('d/m/Y à H:i') }}, par {{ $absence->decideur_nom }} ({{ mb_strtolower($decideur) }}).</div>
        @elseif ($absence->statut === \App\Models\AbsenceEtudiant::ANNULEE)
            <div class="resultat">Demande annulée par l’étudiant</div>
            <div class="mention">Ce document ne vaut pas autorisation d’absence.</div>
        @else
            <div class="resultat">En attente de décision</div>
            <div class="mention">Décision attendue : {{ mb_strtolower($decideur) }}. Ce document ne vaut pas autorisation d’absence.</div>
        @endif
        @if ($absence->commentaire_decision)
            <div class="mention">{{ $rejetee ? 'Motif du rejet' : 'Observation' }} : {!! nl2br(e($absence->commentaire_decision)) !!}</div>
        @endif
    </div>

    @if ($accordee)
        <div class="signature">
            <div class="fonction">{{ $decideur }}</div>
            <div class="zone">@if ($signature)<img src="{{ $signature }}" alt="Signature">@endif</div>
            <div>{{ $absence->decideur_nom }}</div>
        </div>
    @endif
</body>
</html>
