<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Contrat de location - {{ $contrat->reference ?? 'Chambre' }}</title>
    {{--
        Contrat de logement (StudentContractService::html) : PDF « Mon contrat », approbation dans l'espace étudiant
        (/etudiant/mon-contrat/approbation, affiché dans un cadre isolé) et fiche admin de l'étudiant.
        Charte : vert #006400, vert clair #86BB46 / #EBF8DE, gris #F8F8F8 / #54595F, rayons de 8px au plus.
        Mise en page compatible DomPDF (tableaux plutôt que flex) ; tailles en em, la page d'approbation agrandit le corps.
    --}}
    <style>
        @page { margin: 14mm 14mm 18mm; }

        * { margin: 0; padding: 0; box-sizing: border-box; }

        body {
            font-family: 'DM Sans', 'Segoe UI', 'DejaVu Sans', sans-serif;
            font-size: 10.5px;
            line-height: 1.6;
            color: #1f2328;
            background: #ffffff;
        }

        .page { max-width: 820px; margin: 0 auto; }

        strong, b { font-weight: 600; }

        table { width: 100%; border-collapse: collapse; }

        p { margin-bottom: 0.5em; }

        /* En-tête institutionnel */
        .institution td { vertical-align: middle; padding: 0; }
        .institution td.logo { width: 78px; }
        .institution img { height: 60px; width: auto; max-width: 70px; }
        .institution .nom { font-size: 1.35em; color: #006400; font-weight: 500; }
        .institution .sous-titre { margin-top: 2px; font-size: 0.85em; color: #54595f; }
        .filet { border-top: 2px solid #006400; margin: 10px 0 16px; }

        .titre { text-align: center; font-size: 1.5em; font-weight: 500; color: #1f2328; letter-spacing: 0.3px; }
        .sous-titre-doc { margin: 3px 0 18px; text-align: center; color: #54595f; font-size: 0.95em; }

        /* Parties */
        .parties { margin-bottom: 14px; padding: 12px 14px; border: 1px solid #e6e9e2; border-radius: 8px; background: #f8f8f8; }
        .parties p:last-child { margin-bottom: 0; }
        .convenu { margin: 0 0 6px; color: #006400; font-weight: 500; }

        /* Titres de sections */
        h2 {
            margin: 20px 0 8px;
            font-size: 0.95em;
            font-weight: 500;
            color: #006400;
            text-transform: uppercase;
            letter-spacing: 0.5px;
        }

        /* Récapitulatif */
        .grille { margin-bottom: 6px; }
        .grille td { padding: 5px 8px; border: 1px solid #e6e9e2; vertical-align: top; }
        .grille td.terme { width: 36%; background: #f8f8f8; color: #54595f; }
        .grille td.cle { color: #006400; }

        /* Articles */
        .article { margin-top: 16px; }
        .article-header { margin-bottom: 5px; padding-bottom: 4px; border-bottom: 1px solid #ebf8de; }
        .article-number {
            display: inline-block;
            min-width: 22px;
            padding: 2px 6px;
            margin-right: 6px;
            line-height: 1.3;
            vertical-align: 1px;
            border-radius: 4px;
            background: #006400;
            color: #ffffff;
            font-size: 0.9em;
            text-align: center;
        }
        .article-title { font-size: 1.15em; font-weight: 500; color: #006400; }
        .article-content { padding-left: 4px; line-height: 1.7; }
        .article-content ul, .article-content ol { padding-left: 20px; margin: 4px 0; }
        .article-content li { margin-bottom: 3px; }

        /* Valeurs propres au contrat */
        .highlight, .field-placeholder {
            padding: 0 4px;
            border-radius: 4px;
            background: #ebf8de;
            color: #006400;
        }

        /* Règlement intérieur */
        .rule-subsection { margin-top: 10px; padding: 2px 0 2px 10px; border-left: 2px solid #86bb46; }
        .rule-subsection-title { margin-bottom: 3px; font-weight: 500; color: #1f2328; }
        .rule-list { padding-left: 18px; margin: 3px 0 4px; }
        .rule-list li { margin-bottom: 3px; }

        /* Signatures */
        .signature-section { margin-top: 26px; padding-top: 16px; border-top: 1px solid #e6e9e2; page-break-inside: avoid; }
        .signature-grid td { width: 50%; padding: 0 16px; text-align: center; vertical-align: top; }
        .signature-grid .label { font-size: 1.1em; font-weight: 500; color: #006400; }
        .signature-grid .line { height: 60px; margin: 8px auto 4px; width: 80%; border-bottom: 1px solid #54595f; }
        .signature-grid .note { font-size: 0.85em; color: #54595f; }
        .signature-grid .date-line { margin-top: 10px; font-size: 0.9em; color: #54595f; }

        /* Pied de page */
        .footer { margin-top: 26px; padding-top: 8px; border-top: 1px solid #e6e9e2; text-align: center; font-size: 0.8em; color: #54595f; }
        .footer .confidentiel { margin-top: 2px; color: #86bb46; }

        .page-break { page-break-before: always; }
    </style>
</head>
<body>
@php($logo = systemLogoDocument())
<div class="page">

    {{-- En-tête --}}
    <table class="institution">
        <tr>
            @if (systemConfig('logo') && $logo)
                <td class="logo"><img src="{{ $logo }}" alt="Logo"></td>
            @endif
            <td>
                <div class="nom">{{ systemAppName() }}</div>
                <div class="sous-titre">{{ systemFullName() }} · Service Accueil et Logement</div>
            </td>
        </tr>
    </table>
    <div class="filet"></div>

    <div class="titre">Contrat de location de chambre</div>
    <div class="sous-titre-doc">Modèle standard — À compléter avant signature</div>

    {{-- Préambule --}}
    <div class="parties">
        <p>Entre les soussignés :</p>

        <p>
            <strong>Le Bailleur</strong>,
            <span class="field-placeholder">{{ $bailleur_nom ?? $config->app_name ?? '[NOM DU BAILLEUR]' }}</span>,
            représenté par <span class="field-placeholder">{{ $bailleur_representant ?? '[REPRÉSENTANT]' }}</span>,
            demeurant dans la région de
            <span class="field-placeholder">{{ $config->region->name ?? '[RÉGION]' }}</span>,
            précisément dans la ville de
            <span class="field-placeholder">{{ $config->ville->name ?? '[VILLE]' }}</span>,
            ci-après dénommé(e) <strong>« le Bailleur »</strong>,
        </p>

        <p><strong>Et</strong></p>

        <p>
            <strong>L’étudiant</strong>,
            <span class="field-placeholder">{{ $locataire_nom ?? '[NOM ET PRÉNOM DU LOCATAIRE]' }}</span>,
            né(e) le <span class="field-placeholder">{{ $locataire_naissance ?? '[DATE DE NAISSANCE]' }}</span>,
            matricule <span class="field-placeholder">{{ $locataire_matricule ?? '[MATRICULE]' }}</span>,
            demeurant actuellement à <span class="field-placeholder">{{ $locataire_adresse_actuelle ?? '[ADRESSE ACTUELLE]' }}</span>
            dans le bâtiment <span class="field-placeholder">{{ $batiment_designation ?? '[BÂTIMENT ACTUEL]' }}</span>,
            ci-après dénommé(e) <strong>« le Locataire »</strong>,
        </p>
    </div>

    <p class="convenu">Il a été convenu ce qui suit :</p>

    {{-- Récapitulatif des conditions --}}
    <h2>Récapitulatif des conditions</h2>
    <table class="grille">
        <tr><td class="terme">Locataire</td><td class="cle">{{ $locataire_nom ?? '[NOM ET PRÉNOM DU LOCATAIRE]' }}</td></tr>
        <tr><td class="terme">Chambre louée</td><td class="cle">{{ $chambre_designation ?? '[NUMÉRO / DÉSIGNATION]' }}</td></tr>
        <tr><td class="terme">Surface</td><td>{{ $surface ?? '[SURFACE EN M²]' }}</td></tr>
        <tr><td class="terme">Adresse du logement</td><td>{{ $adresse_logement ?? '[ADRESSE COMPLÈTE]' }}</td></tr>
        <tr><td class="terme">Date d’entrée</td><td>{{ $date_entree ?? '[DATE D’ENTRÉE]' }}</td></tr>
        <tr><td class="terme">Durée du contrat</td><td>{{ $duree ?? '[DURÉE]' }}</td></tr>
        <tr><td class="terme">Loyer mensuel</td><td class="cle">{{ $loyer_mensuel ?? '[MONTANT]' }}</td></tr>
        <tr><td class="terme">Charges comprises</td><td>{{ $charges_comprises ?? '[OUI / NON - DÉTAIL]' }}</td></tr>
        <tr><td class="terme">Dépôt de garantie</td><td class="cle">{{ $depot_garantie ?? '[MONTANT]' }}</td></tr>
        <tr><td class="terme">Jour de paiement</td><td>{{ $jour_paiement ?? '[EX. LE 5 DE CHAQUE MOIS]' }}</td></tr>
    </table>

    {{-- Article 1 --}}
    <div class="article">
        <div class="article-header">
            <span class="article-number">1</span>
            <span class="article-title">Objet du contrat</span>
        </div>
        <div class="article-content">
            <p>
                Le Bailleur loue au Locataire, qui accepte, une chambre
                <span class="highlight">{{ $chambre_type ?? 'meublée' }}</span>
                désignée <span class="highlight">{{ $chambre_designation ?? '[NUMÉRO / DÉSIGNATION]' }}</span>,
                d’une surface d’environ <span class="highlight">{{ $surface ?? '[SURFACE]' }}</span> m²,
                située à l’adresse <span class="highlight">{{ $adresse_logement ?? '[ADRESSE COMPLÈTE]' }}</span>,
                ainsi que l’usage des parties communes (cuisine, salle de bain, salon) partagées avec les autres occupants.
            </p>
        </div>
    </div>

    {{-- Article 2 --}}
    <div class="article">
        <div class="article-header">
            <span class="article-number">2</span>
            <span class="article-title">Durée du contrat</span>
        </div>
        <div class="article-content">
            <p>
                Le présent contrat est conclu pour une durée de
                <span class="highlight">{{ $duree ?? '[DURÉE]' }}</span>,
                à compter du <span class="highlight">{{ $date_entree ?? '[DATE D’ENTRÉE]' }}</span>.
                Il pourra être renouvelé par accord exprès des deux parties ou résilié dans les conditions prévues à l’article 8.
            </p>
        </div>
    </div>

    {{-- Article 3 --}}
    <div class="article">
        <div class="article-header">
            <span class="article-number">3</span>
            <span class="article-title">Loyer et charges</span>
        </div>
        <div class="article-content">
            <ol>
                <li>
                    Le Locataire s’engage à verser un loyer mensuel de
                    <span class="highlight">{{ $loyer_mensuel ?? '[MONTANT]' }}</span>,
                    payable d’avance le <span class="highlight">{{ $jour_paiement ?? '[JOUR]' }}</span>
                    de chaque mois, par <span class="highlight">{{ $mode_paiement ?? '[MODE DE PAIEMENT]' }}</span>.
                </li>
                <li>
                    Les charges suivantes sont <span class="highlight">{{ $charges_incluses ?? 'incluses' }}</span>
                    dans le loyer : <span class="highlight">{{ $detail_charges ?? '[DÉTAIL DES CHARGES]' }}</span>.
                </li>
                <li>
                    Tout retard de paiement supérieur à <span class="highlight">{{ $delai_retard ?? '15' }}</span> jours
                    pourra entraîner l’application de pénalités ou la résiliation du contrat.
                </li>
            </ol>
        </div>
    </div>

    {{-- Article 4 --}}
    <div class="article">
        <div class="article-header">
            <span class="article-number">4</span>
            <span class="article-title">Dépôt de garantie</span>
        </div>
        <div class="article-content">
            <p>
                À la signature du présent contrat, le Locataire verse un dépôt de garantie d’un montant de
                <span class="highlight">{{ $depot_garantie ?? '[MONTANT]' }}</span>,
                destiné à couvrir d’éventuels manquements aux obligations locatives.
                Ce dépôt sera restitué dans un délai de <span class="highlight">{{ $delai_restituion ?? '30' }}</span> jours
                après la restitution des lieux, déduction faite des sommes dues le cas échéant.
            </p>
        </div>
    </div>

    {{-- Article 5 --}}
    <div class="article">
        <div class="article-header">
            <span class="article-number">5</span>
            <span class="article-title">Obligations du Locataire</span>
        </div>
        <div class="article-content">
            <ul>
                <li>Occuper les lieux paisiblement et y habiter personnellement ;</li>
                <li>Payer le loyer et les charges aux échéances convenues ;</li>
                <li>Entretenir la chambre et signaler sans délai toute dégradation ou panne ;</li>
                <li>Respecter le règlement intérieur annexé au présent contrat (Article 7) ;</li>
                <li>Ne pas sous-louer ni céder le contrat sans accord écrit du Bailleur.</li>
            </ul>
        </div>
    </div>

    {{-- Article 6 --}}
    <div class="article">
        <div class="article-header">
            <span class="article-number">6</span>
            <span class="article-title">Obligations du Bailleur</span>
        </div>
        <div class="article-content">
            <ul>
                <li>Délivrer une chambre décente, en bon état d’usage et de réparation ;</li>
                <li>Assurer la jouissance paisible des lieux loués ;</li>
                <li>Effectuer les réparations autres que locatives ;</li>
                <li>Restituer le dépôt de garantie dans les conditions prévues à l’article 4.</li>
            </ul>
        </div>
    </div>

    {{-- Article 7 – Règlement intérieur --}}
    <div class="article">
        <div class="article-header">
            <span class="article-number">7</span>
            <span class="article-title">Règlement intérieur (annexe)</span>
        </div>
        <div class="article-content">
            <p>
                Le présent règlement fait partie intégrante du contrat. Le non-respect de ses dispositions peut constituer un motif de résiliation.
            </p>

            <div class="rule-subsection">
                <div class="rule-subsection-title">7.1 Vie collective et nuisances</div>
                <ul class="rule-list">
                    <li>Respecter le calme entre <span class="highlight">{{ $heure_silence_debut ?? '22h' }}</span>
                        et <span class="highlight">{{ $heure_silence_fin ?? '7h' }}</span> ;</li>
                    <li>Limiter le bruit (musique, appareils, visites) en toutes circonstances ;</li>
                    <li>Maintenir la propreté des parties communes après chaque usage.</li>
                </ul>
            </div>

            <div class="rule-subsection">
                <div class="rule-subsection-title">7.2 Visites et invités</div>
                <ul class="rule-list">
                    <li>Les visites sont autorisées de <span class="highlight">{{ $plage_visites ?? '8h à 22h' }}</span>
                        sous réserve d’en informer le Bailleur ;</li>
                    <li>Les nuitées d’invités sont limitées à <span class="highlight">{{ $nb_nuitees ?? '3' }}</span>
                        par mois, sauf accord contraire.</li>
                </ul>
            </div>

            <div class="rule-subsection">
                <div class="rule-subsection-title">7.3 Usage des équipements</div>
                <ul class="rule-list">
                    <li>Usage de la cuisine, du réfrigérateur et des équipements communs :
                        <span class="highlight">{{ $modalites_equipements ?? '[MODALITÉS]' }}</span> ;</li>
                    <li>Connexion internet/Wi-Fi :
                        <span class="highlight">{{ $conditions_internet ?? '[CONDITIONS]' }}</span> ;</li>
                    <li>Interdiction de fumer dans les lieux :
                        <span class="highlight">{{ $fumeur_autorise ?? 'NON, sauf zones autorisées' }}</span>.</li>
                </ul>
            </div>

            <div class="rule-subsection">
                <div class="rule-subsection-title">7.4 Sécurité</div>
                <ul class="rule-list">
                    <li>Ne pas dupliquer les clés sans autorisation du Bailleur ;</li>
                    <li>Signaler immédiatement toute anomalie (fuite, panne électrique, intrusion) ;</li>
                    <li>Respecter les consignes de sécurité incendie affichées dans le logement.</li>
                </ul>
            </div>

            <div class="rule-subsection">
                <div class="rule-subsection-title">7.5 Animaux</div>
                <p>
                    Les animaux domestiques sont <span class="highlight">{{ $animaux_autorises ?? 'NON AUTORISÉS' }}</span>,
                    sous réserve, le cas échéant, des conditions suivantes :
                    <span class="highlight">{{ $conditions_animaux ?? '[CONDITIONS PARTICULIÈRES]' }}</span>.
                </p>
            </div>

            <div class="rule-subsection">
                <div class="rule-subsection-title">7.6 Dispositions diverses</div>
                <p>
                    <span class="highlight">{{ $dispositions_diverses ?? '[RÈGLES SPÉCIFIQUES : PARKING, BUANDERIE, POUBELLES, ETC.]' }}</span>
                </p>
            </div>
        </div>
    </div>

    {{-- Article 8 --}}
    <div class="article">
        <div class="article-header">
            <span class="article-number">8</span>
            <span class="article-title">Résiliation</span>
        </div>
        <div class="article-content">
            <ol>
                <li>
                    Le Locataire peut résilier le contrat à tout moment moyennant un préavis de
                    <span class="highlight">{{ $preavis_locataire ?? '1 mois' }}</span>,
                    notifié par <span class="highlight">{{ $mode_notification ?? 'lettre recommandée' }}</span>.
                </li>
                <li>
                    Le Bailleur peut résilier le contrat en cas de manquement grave (impayés, troubles de voisinage,
                    non-respect du règlement intérieur) après mise en demeure restée sans effet pendant
                    <span class="highlight">{{ $delai_mise_demeure ?? '15 jours' }}</span>.
                </li>
            </ol>
        </div>
    </div>

    {{-- Article 9 --}}
    <div class="article">
        <div class="article-header">
            <span class="article-number">9</span>
            <span class="article-title">Litiges</span>
        </div>
        <div class="article-content">
            <p>
                En cas de différend, les parties s’efforceront de trouver une solution amiable.
                À défaut, le litige sera porté devant
                <span class="highlight">{{ $juridiction ?? 'le tribunal compétent de [VILLE]' }}</span>.
            </p>
        </div>
    </div>

    {{-- Article 10 --}}
    <div class="article">
        <div class="article-header">
            <span class="article-number">10</span>
            <span class="article-title">Dispositions complémentaires</span>
        </div>
        <div class="article-content">
            <p>
                <span class="highlight">{{ $dispositions_complementaires ?? '[CLAUSES SUPPLÉMENTAIRES NÉGOCIÉES ENTRE LES PARTIES]' }}</span>
            </p>
        </div>
    </div>

    {{-- Signatures --}}
    <div class="signature-section">
        <p style="text-align: center; margin-bottom: 14px;">
            Fait à <span class="highlight">{{ $lieu_signature ?? '[LIEU]' }}</span>,
            le <span class="highlight">{{ $date_signature ?? date('d/m/Y') }}</span>,
            en deux exemplaires originaux.
        </p>

        <table class="signature-grid">
            <tr>
                <td>
                    <div class="label">Le CROU</div>
                    <div class="line">&nbsp;</div>
                    <div class="note">(nom, signature et cachet)</div>
                    <div class="date-line">Lu et approuvé</div>
                </td>
                <td>
                    <div class="label">L’étudiant</div>
                    <div class="line">&nbsp;</div>
                    <div class="note">(nom et signature)</div>
                    <div class="date-line">Lu et approuvé, précédé de la mention « Bon pour accord »</div>
                </td>
            </tr>
        </table>
    </div>

    {{-- Pied de page --}}
    <div class="footer">
        Contrat de location de chambre — {{ systemAppName() }} — Généré le {{ $date_signature ?? date('d/m/Y') }}
        <div class="confidentiel">Document confidentiel — Ne pas diffuser</div>
    </div>

</div>
</body>
</html>
