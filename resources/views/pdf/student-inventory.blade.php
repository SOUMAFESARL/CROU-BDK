<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    @php
        $entree = $inventory->type_etat === 'entree';
        $typeLabel = $entree ? 'd’entrée' : 'de sortie';
    @endphp
    <title>État des lieux {{ $typeLabel }}</title>
    {{-- État des lieux d'entrée ou de sortie (StudentInventoryPdfService) : même document pour l'espace étudiant et l'admin (Départs). --}}
    <style>
        @page { margin: 14mm 14mm 20mm; }
        body { font-family: DejaVu Sans, sans-serif; font-size: 9.5px; color: #1f2328; line-height: 1.35; }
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
        .alerte { margin-bottom: 10px; padding: 6px 8px; border: 1px solid #faab04; background: #fff7e6; color: #7a5200; font-size: 9px; }
        h2 { margin: 0 0 5px; font-size: 10px; font-weight: normal; color: #006400; text-transform: uppercase; letter-spacing: 0.5px; page-break-after: avoid; }
        h3 { margin: 8px 0 3px; font-size: 9.5px; font-weight: normal; color: #1f2328; page-break-after: avoid; }
        .bloc { margin-bottom: 12px; }
        .grille td { padding: 4px 6px; border: 1px solid #e6e9e2; vertical-align: top; }
        .grille td.terme { width: 18%; background: #f8f8f8; color: #54595f; }
        .synthese { margin-bottom: 12px; padding: 8px 12px; background: #ebf8de; border: 1px solid #86bb46; }
        .synthese td { padding: 0; vertical-align: middle; }
        .synthese .libelle { color: #54595f; }
        .synthese .valeur { text-align: right; color: #006400; font-size: 11px; }
        .elements { table-layout: fixed; }
        .elements th, .elements td { padding: 3px 6px; border: 1px solid #e6e9e2; text-align: left; vertical-align: top; word-wrap: break-word; }
        .elements th { background: #ebf8de; color: #006400; font-weight: normal; }
        .elements tr { page-break-inside: avoid; }
        .etat-bon { color: #006400; }
        .etat-moyen { color: #9a6700; }
        .etat-mauvais { color: #b42318; }
        .vide { color: #54595f; }
        .observation { padding: 6px 8px; border: 1px solid #e6e9e2; background: #f8f8f8; white-space: pre-line; word-wrap: break-word; }
        .photos { table-layout: fixed; }
        .photos td { width: 33.33%; padding: 3px; vertical-align: top; text-align: center; }
        .photos .cadre { border: 1px solid #e6e9e2; background: #f8f8f8; padding: 4px; page-break-inside: avoid; }
        .photos img { max-width: 160px; max-height: 120px; }
        .photos .legende { margin-top: 3px; font-size: 8px; color: #54595f; }
        .signatures { page-break-inside: avoid; }
        .signatures td { width: 50%; padding: 6px 8px; border: 1px solid #e6e9e2; vertical-align: top; }
        .signatures .qui { color: #54595f; }
        .signatures .zone { height: 70px; padding-top: 6px; }
        .signatures img { max-height: 64px; max-width: 200px; }
        .mention { margin-top: 6px; font-size: 8.5px; color: #54595f; }
        .pied { position: fixed; bottom: -12mm; left: 0; right: 0; font-size: 8px; color: #54595f; border-top: 1px solid #e6e9e2; padding-top: 4px; padding-right: 70px; }
    </style>
</head>
<body>
    @php
        // Logo intégré au document (data URI) ; un logo introuvable sur ce serveur n'est pas affiché.
        $logo = systemLogoDocument();
        $reference = $inventory->getKey();
        $dateConstat = $inventory->date_etat?->format('d/m/Y');
        $etats = ['bon' => 'Bon', 'moyen' => 'Moyen', 'mauvais' => 'Mauvais'];
        $elements = $inventory->pieces->flatMap->elements;
        $synthese = collect($etats)->map(fn ($libelle, $etat) => $libelle.' : '.$elements->where('etat', $etat)->count())->join(' · ');
        $nonRenseignes = $elements->count() - $elements->whereIn('etat', array_keys($etats))->count();
        // Photos par pièce : celles des éléments (légendées) puis celles de la pièce.
        $photosParPiece = $inventory->pieces->mapWithKeys(fn ($piece) => [
            $piece->getKey() => $piece->elements->filter(fn ($element) => filled($element->photo))
                ->map(fn ($element) => ['src' => $elementPhotos[$element->getKey()] ?? null, 'legende' => $element->name_element])
                ->values()
                ->concat($piece->images->map(fn ($image) => ['src' => $photos[$image->getKey()] ?? null, 'legende' => $piece->name_piece]))
                ->values(),
        ])->filter(fn ($liste) => $liste->isNotEmpty());
    @endphp

    <div class="pied">
        {{ systemAppName() }} — État des lieux {{ $typeLabel }} n° {{ $reference }} édité le {{ now()->format('d/m/Y à H:i') }}. Conservez ce document : il peut vous être demandé.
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
            <td class="numero">
                <div class="titre">État des lieux {{ $typeLabel }}</div>
                <div class="ref">Chambre {{ $inventory->chambre?->numero_chambre ?? '—' }}</div>
                <div class="date">{{ $dateConstat ? 'Constat du '.$dateConstat : 'Date du constat non renseignée' }}</div>
            </td>
        </tr>
    </table>
    <div class="filet"></div>

    @if (! $signatures['crou'] || ! $signatures['etudiant'])
        <div class="alerte">Document en cours de validation : une ou plusieurs signatures sont absentes ou indisponibles.</div>
    @endif

    <div class="bloc">
        <h2>Résident et logement</h2>
        <table class="grille">
            <tr>
                <td class="terme">Résident</td><td>{{ $inventory->etudiant?->name ?: 'Non renseigné' }}</td>
                <td class="terme">Matricule</td><td>{{ $inventory->etudiant?->matricule ?: 'Non renseigné' }}</td>
            </tr>
            <tr>
                <td class="terme">Cité</td><td>{{ $inventory->cite?->name ?: 'Non renseignée' }}</td>
                <td class="terme">Bâtiment</td><td>{{ $inventory->batiment?->name ?: '—' }}</td>
            </tr>
            <tr>
                <td class="terme">Chambre</td><td @if (! $entree) colspan="3" @endif>{{ $inventory->chambre?->numero_chambre ?: '—' }}</td>
                {{-- Les clés ne sont plus relevées à la sortie. --}}
                @if ($entree)
                    <td class="terme">Clés remises</td><td>{{ $inventory->nbre_cle_recus ?? 'Non renseigné' }}</td>
                @endif
            </tr>
        </table>
    </div>

    @if ($elements->isNotEmpty())
        <div class="synthese">
            <table>
                <tr>
                    <td class="libelle">{{ $elements->count() }} élément{{ $elements->count() > 1 ? 's' : '' }} contrôlé{{ $elements->count() > 1 ? 's' : '' }}{{ $nonRenseignes ? ' (dont '.$nonRenseignes.' non renseigné'.($nonRenseignes > 1 ? 's' : '').')' : '' }}</td>
                    <td class="valeur">{{ $synthese }}</td>
                </tr>
            </table>
        </div>
    @endif

    <div class="bloc">
        <h2>État des pièces et équipements</h2>
        @forelse ($inventory->pieces as $piece)
            <h3>{{ $loop->iteration }}. {{ $piece->name_piece }}</h3>
            <table class="elements">
                <thead><tr><th style="width: 32%;">Élément</th><th style="width: 16%;">État constaté</th><th>Observations</th></tr></thead>
                <tbody>
                    @forelse ($piece->elements as $element)
                        <tr>
                            <td>{{ $element->name_element }}</td>
                            <td class="{{ isset($etats[$element->etat]) ? 'etat-'.$element->etat : 'vide' }}">{{ $etats[$element->etat] ?? ($element->etat ?: 'Non renseigné') }}</td>
                            <td class="{{ $element->observation ? '' : 'vide' }}">{{ $element->observation ? \Illuminate\Support\Str::limit($element->observation, 500) : '—' }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="3" class="vide">Aucun élément renseigné pour cette pièce.</td></tr>
                    @endforelse
                </tbody>
            </table>
        @empty
            <div class="observation vide">Aucune pièce renseignée.</div>
        @endforelse
    </div>

    <div class="bloc">
        <h2>Observations générales</h2>
        <div class="observation">{{ $inventory->observation_generale ?: 'Aucune observation générale.' }}</div>
    </div>

    <div class="bloc">
        <h2>Photographies du constat</h2>
        @forelse ($photosParPiece as $pieceId => $liste)
            <h3>{{ $inventory->pieces->firstWhere(fn ($piece) => $piece->getKey() === $pieceId)?->name_piece }}</h3>
            <table class="photos">
                @foreach ($liste->chunk(3) as $rangee)
                    <tr>
                        @foreach ($rangee as $photo)
                            <td>
                                <div class="cadre">
                                    @if ($photo['src'])
                                        <img src="{{ $photo['src'] }}" alt="Photographie du constat">
                                    @else
                                        <div class="vide">Photographie indisponible</div>
                                    @endif
                                    <div class="legende">{{ $photo['legende'] }}</div>
                                </div>
                            </td>
                        @endforeach
                        @for ($i = $rangee->count(); $i < 3; $i++)
                            <td></td>
                        @endfor
                    </tr>
                @endforeach
            </table>
        @empty
            <div class="observation vide">Aucune photographie jointe à cet état des lieux.</div>
        @endforelse
    </div>

    <div class="signatures">
        <h2>Signatures</h2>
        <table>
            <tr>
                @foreach (['crou' => 'Pour le CROU', 'etudiant' => 'Le résident'] as $cle => $libelle)
                    <td>
                        <div class="qui">{{ $libelle }}</div>
                        <div class="zone">
                            @if ($signatures[$cle])
                                <img src="{{ $signatures[$cle] }}" alt="Signature">
                            @else
                                <span class="vide">Signature en attente ou indisponible</span>
                            @endif
                        </div>
                    </td>
                @endforeach
            </tr>
        </table>
        <div class="mention">Copie des informations et signatures enregistrées pour cet état des lieux.</div>
    </div>
</body>
</html>
