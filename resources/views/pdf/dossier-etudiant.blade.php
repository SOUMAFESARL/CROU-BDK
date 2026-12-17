<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <title>Dossier de l’étudiant {{ $nom }}</title>
    {{-- Dossier complet (App\Services\DossierEtudiantPdf) : admin › Vie résidentielle › Vie étudiante › Imprimer / PDF. --}}
    <style>
        @page { margin: 12mm 12mm 16mm; }
        body { font-family: DejaVu Sans, sans-serif; font-size: 9px; color: #1f2328; }
        table { width: 100%; border-collapse: collapse; }
        .institution td { vertical-align: middle; padding: 0; }
        .institution td.logo { width: 70px; }
        .institution img { height: 54px; width: auto; }
        .institution .nom { font-size: 14px; color: #006400; }
        .institution .sous-titre { margin-top: 3px; color: #54595f; }
        .institution td.etudiant { width: 320px; text-align: right; }
        .etudiant .titre { font-size: 14px; }
        .etudiant .reference { margin-top: 3px; color: #54595f; }
        .filet { border-top: 2px solid #006400; margin: 8px 0 10px; }
        .indicateurs { margin-bottom: 12px; }
        .indicateurs td { padding: 6px 10px; border: 1px solid #86bb46; background: #ebf8de; }
        .indicateurs .valeur { margin-top: 2px; font-size: 12px; color: #006400; }
        .section { margin-bottom: 12px; }
        .solidaire { page-break-inside: avoid; }
        h2 { margin: 0 0 4px; font-size: 10px; font-weight: normal; color: #006400; text-transform: uppercase; letter-spacing: 0.5px; page-break-after: avoid; }
        h3 { margin: 6px 0 3px; font-size: 9px; font-weight: normal; color: #54595f; page-break-after: avoid; }
        .grille th, .grille td { padding: 4px 6px; border: 1px solid #e6e9e2; text-align: left; vertical-align: top; }
        .grille th { background: #f8f8f8; color: #54595f; font-weight: normal; }
        .grille thead { display: table-header-group; }
        .grille tr { page-break-inside: avoid; }
        .grille td.terme { width: 17%; background: #f8f8f8; color: #54595f; }
        .grille td.valeur { width: 33%; }
        .precision { margin-top: 1px; font-size: 8px; color: #54595f; }
        .vide { color: #54595f; }
        .pied { position: fixed; bottom: -9mm; left: 0; right: 0; font-size: 8px; color: #54595f; border-top: 1px solid #e6e9e2; padding-top: 4px; }
        .pied .page:after { content: counter(page); }
    </style>
</head>
<body>
    @php
        // Logo intégré au document (data URI) ; un logo introuvable sur ce serveur n'est pas affiché.
        $logo = systemLogoDocument();
        // Une ligne de tableau ne se coupe pas entre deux pages : un texte très long est abrégé.
        $texte = fn ($valeur) => blank($valeur) ? '—' : \Illuminate\Support\Str::limit((string) $valeur, 1000);
    @endphp

    <div class="pied">
        {{ systemAppName() }} — Dossier de {{ $nom }}, édité le {{ now()->format('d/m/Y à H:i') }}. Document confidentiel à usage interne. Page <span class="page"></span>
    </div>

    <table class="institution">
        <tr>
            @if (str_starts_with($logo, 'data:'))
                <td class="logo"><img src="{{ $logo }}" alt="Logo"></td>
            @endif
            <td>
                <div class="nom">{{ systemAppName() }}</div>
                <div class="sous-titre">{{ systemFullName() }} · Service de l’hébergement</div>
            </td>
            <td class="etudiant">
                <div class="titre">Dossier de l’étudiant</div>
                <div class="reference">{{ collect([$nom, $reference])->filter()->implode(' · ') }}</div>
            </td>
        </tr>
    </table>
    <div class="filet"></div>

    @if ($indicateurs)
        <table class="indicateurs">
            <tr>
                @foreach ($indicateurs as $libelle => $valeur)
                    <td>{{ $libelle }}<div class="valeur">{{ $valeur }}</div></td>
                @endforeach
            </tr>
        </table>
    @endif

    @forelse ($sections as $section)
        <div class="section">
            <h2>{{ $section['titre'] }}</h2>
            @if (! empty($section['fiche']))
                <table class="grille">
                    @foreach (array_chunk($section['fiche'], 2, true) as $paire)
                        <tr>
                            @foreach ($paire as $terme => $valeur)
                                <td class="terme">{{ $terme }}</td><td class="valeur">{{ blank($valeur) ? 'Non renseigné' : $valeur }}</td>
                            @endforeach
                            @if (count($paire) === 1)
                                <td class="terme"></td><td class="valeur"></td>
                            @endif
                        </tr>
                    @endforeach
                </table>
            @endif
            @foreach ($section['tableaux'] ?? [] as $tableau)
                {{-- Tableau court gardé d'un seul tenant : son en-tête ne reste pas seul en bas de page. --}}
                <div @class(['solidaire' => count($tableau['lignes']) <= 8])>
                @if ($tableau['titre'])
                    <h3>{{ $tableau['titre'] }}</h3>
                @endif
                @if ($tableau['lignes'] === [])
                    <div class="vide">{{ $tableau['vide'] }}</div>
                @else
                    <table class="grille">
                        <thead>
                            <tr>
                                @foreach ($tableau['entetes'] as $entete)
                                    <th>{{ $entete }}</th>
                                @endforeach
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($tableau['lignes'] as $ligne)
                                <tr>
                                    @foreach ($ligne as $cellule)
                                        @php
                                            [$principal, $precision] = is_array($cellule) ? $cellule : [$cellule, null];
                                        @endphp
                                        <td>
                                            {!! nl2br(e($texte($principal))) !!}
                                            @if (filled($precision))
                                                <div class="precision">{!! nl2br(e($texte($precision))) !!}</div>
                                            @endif
                                        </td>
                                    @endforeach
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                @endif
                </div>
            @endforeach
        </div>
    @empty
        <div class="vide">Votre rôle ne donne accès à aucune partie de ce dossier.</div>
    @endforelse
</body>
</html>
