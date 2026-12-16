# CROU Connect — audit fonctionnel du module Hébergement

**Date de l’analyse** · 14 décembre 2026
**Version examinée** · dépôt local CROU, commit `fc4c980`, avec les modifications locales d’admission mobile
**Périmètre** · espace étudiant, administration, API mobile, règles métier, données, droits et tests

## 1. Synthèse

CROU Connect dispose d’un parcours utilisable dans le code sur l’essentiel du cycle d’hébergement. Il couvre le parc immobilier, la candidature, les PV universitaires, le classement, la commission, la publication, les paiements, l’affectation, les contrats, les états des lieux, les signalements, les sanctions, les permutations, le départ et le calcul de la caution. Les documents demandent aussi une organisation précise des pouvoirs et des contrôles. C’est sur ce volet que se trouvent les écarts les plus importants.

| Priorité | Constat | Conséquence pour la recette |
|---|---|---|
| P0 | Les anciennes routes API disciplinaires étudiantes ne présentent pas de garde étudiant ni de vérification de propriété dans les actions examinées. | Sécuriser l’accès aux données disciplinaires avant d’exposer ces routes. |
| P1 | Le code de dérogation reconnaît le Sous-DAL et le Chef du service Logement habilités. Le référentiel exige l’autorisation du DG avec code unique par e-mail. | Vérifier et corriger la séparation des rôles avant validation du circuit des résultats. |
| P1 | Les paiements internes sont opérationnels dans le code. La saisie du numéro de quittance du Trésor, son unicité et son rapprochement avec une fiche préalable ne sont pas établis dans le parcours principal. | Valider le circuit comptable sur un paiement d’entrée complet, de la fiche à l’attribution. |
| P1 | Le catalogue disciplinaire comporte le blâme et la suspension. Les deux workflows les écartent et attribuent la décision au conseil de discipline. | Faire valider le catalogue actif et l’autorité de décision, puis tester les droits et l’historique. |
| P1 | L’attribution sécurise la capacité, les réservations et la compatibilité de la chambre. La validation par lot du DG et la remise de clé comme événement déclencheur d’occupation restent à démontrer. | Recetter séparément proposition, validation, contrat, état des lieux et remise de clé. |
| P2 | Le reporting existe. Les livrables institutionnels quotidiens, mensuels, trimestriels et annuels sont partiellement couverts. | Valider les formats, les ventilations et le rapprochement sur un jeu comptable de référence. |

**Lecture de la couverture.** « Réalisé » désigne une fonctionnalité identifiable dans le code. « Partiel » signale une règle ou une étape manquante ou non démontrée. « Écart » indique une différence documentée avec le référentiel. « Non repéré » signifie qu’aucune mise en œuvre probante n’a été trouvée dans le périmètre examiné. Ces statuts décrivent l’état du dépôt et ne constituent pas une attestation de mise en production.

## 2. Référentiels et méthode

- **[G] Guide des processus et des profils – CROU Connect, module Hébergement**, version du 1er décembre 2026. Cartographie T1 à T8 et P1 à P6, responsabilités et questions au S/DAL.
- **[P] Workflow du pilotage et du contrôle**, version du 2 décembre 2026. Gouvernance de campagne, séparation des décisions, finance, états de contrôle et clôture.
- **[V] Workflow de la vie résidentielle**, version du 2 décembre 2026. Entrée, loyers, signalements, absences, visites, discipline, sortie et réadmission.

- **[H] Workflow v3 d’admission et de réadmission du CROU de Bondoukou**, fichier `workflow_hebergement_crou_v3_valide_sdal.html`. Phases A, D, R, M, C, Q, B et E, lues dans le logigramme intégré.
- **[P-HTML] Workflow du pilotage et du contrôle**, fichier `workflow-pilotage.html`. Version textuelle des logigrammes G, C, V, F, R et B. Elle complète les repères du DOCX [P].
- **[V-HTML] Workflow de la vie résidentielle**, fichier `workflow-vie-residentielle-simple.html`. Version textuelle des logigrammes I, L, M, A, V, C, D, X et R. Elle complète les repères du DOCX [V].

Les six fichiers ont servi de sources métier. Leurs descriptions et logigrammes ont été examinés, avec extraction du texte des images par OCR. Les documents de premier rang cités par les workflows n’étaient pas fournis séparément. L’arbitrage suit donc **la hiérarchie telle qu’elle est rapportée par [P] et [V]**. Le règlement intérieur prime, puis l’entretien S/DAL du 3 novembre, puis le comité du 19 novembre. Les notes, le guide et les propositions viennent ensuite. Ainsi, l’autorité disciplinaire retenue dans ce rapport est le conseil présidé par le Directeur. Les paiements électroniques sont une possibilité future dans le référentiel opérationnel, sous réserve de mise en service convenue avec le Trésor.

Le rapprochement a porté sur les routes, contrôleurs, services, permissions, migrations, interfaces et tests. Les liens ci-dessous renvoient aux preuves locales. Les valeurs de capacité, quotas, loyers et délais indiquées dans les documents sont des références métier. Les paramètres effectifs de l’instance, les comptes réels, les données personnelles, les contrats opérateurs et les règles d’exploitation n’ont pas été contrôlés.

## 3. Processus transverses T1 à T8

| Processus | Couverture | Réalisé dans CROU | Écarts et vérifications |
|---|---|---|---|
| **T1 · Parc immobilier** | Réalisé, avec recette de configuration | Campus, cités, bâtiments, chambres, lits, types, équipements, stock et affectations. Les règles de disponibilité distinguent les places occupées, réservées et indisponibles. Contrôles de sexe, d’activité, de capacité et de PMR dans l’attribution. [Routes admin](../routes/admin.php), [règles d’attribution](../app/Http/Services/AttributionRules.php) | La configuration blocs A/B, chambres doubles et capacité effective doit être vérifiée en recette. Le moteur supporte aussi des configurations mixtes sous conditions. Le visa S/DAL sur les modifications du parc reste à démontrer. |
| **T2 · Profils et droits** | Partiel · P0/P1 | Comptes, rôles, modules, permissions serveur, menus et rattachement à des cités. Les tableaux de bord disposent d’un filtre de périmètre. [Permissions](admin-permissions.md), [périmètre des cités](../app/Services/HousingDashboardScope.php) | Recetter chacun des profils et chaque canal, y compris accès URL, exports et API. Vérifier le cloisonnement social, handicap et discipline. Les anciennes routes API disciplinaires constituent un écart concret détaillé en §5. |
| **T3 · Référentiels** | Largement réalisé | Niveaux ordonnés, filières, régions, villes, types de pièces, documents, types de chambre et de paiement, critères et catalogue disciplinaire paramétrable. [Routes admin](../routes/admin.php), [catalogue des sanctions](../app/Http/Services/CatalogueSanctions.php) | Référentiels clubs et types de bourse au niveau de détail attendu non établis. Vérifier la grille officielle des dommages, les valeurs reprises des documents et la procédure de validation du référentiel. |
| **T4 · Sélection** | Partiel | Jeux général, admission et réadmission, brouillon et mise en vigueur, seuils et places, conformités, classement et capacité de liste élargie. Classement avec priorité boursier configurable, mérite, catégories et départages. [Critères](../app/Http/Services/Eligibilite/CriteresCampagne.php), [classement](../app/Http/Services/Eligibilite/ClassementProvisoire.php) | Les commentaires du classement indiquent des catégories rattachées au groupe C6 faute de données et un critère excellence ignoré faute de donnée. Recetter cas sociaux, comité des résidents, quotas par catégorie, distance prise en compte et traitement d’un étudiant classé sans demande. |
| **T5 · Régime financier** | Partiel · P1 | Tarif par type de chambre, calendrier de campagne, types de paiement, traitement caution/avance/loyer et réadmission sans nouvelle caution dans le parcours de saisie. [Controller paiements](../app/Http/Controllers/admin/immobilier/vie_residentielle/PaiementController.php), [calendrier](../app/Services/CalendrierLoyer.php) | Faire vérifier 8 000 FCFA, 40 000 FCFA à l’admission et 24 000 FCFA à la réadmission comme scénario de référence. Approbation DG, gel du régime complet et séparation constatation/encaissement à prouver. |
| **T6 · Campagne** | Partiel | Statuts, périodes, volets et quotas, blocage du dépôt fermé, critères figés pendant une campagne active ou terminée, listes séparées par volet. [Modèle Campagne](../app/Models/Campagne.php), [critères](../app/Http/Services/Eligibilite/CriteresCampagne.php) | Le gel prouvé concerne les critères. La version en vigueur est modifiée en place avant gel. Le visa du comité sur les places et l’exception S/DAL avec ancienne/nouvelle valeur, motif et horodatage restent à tracer de bout en bout. |
| **T7 · Modèles et notifications** | Partiel, avec écart de diffusion | Fiche de demande, contrat, état des lieux, PV, résultats publiés, documents et modèles de communication. Notifications e-mail et plateforme sur certains parcours. [Documents](signatures-et-documents.md), [ordonnancement](../routes/console.php) | Les résultats se consultent publiquement après publication. La notification individuelle de résultat demandée par [G] n’est plus planifiée. Le code contient des modèles SMS. L’activation réelle des canaux et l’existence de la fiche numérotée spécifique au paiement à constater sont à confirmer. |
| **T8 · Audit et archives** | Partiel | Journal d’activité, historique de transitions, motifs de dérogation, traces des validations, clôture et statut étudiant archivé. [Dossier](../app/Http/Services/DossierWorkflow.php), [journal et routes](../routes/admin.php) | Vérifier journalisation effective en production, portée des exports, lecture seule des objets de campagne clos, conservation, purge contrôlée et accessibilité DG/S/DAL. Certaines opérations après clôture, comme loger un admis, restent métier. Il faut préciser quels objets sont gelés. |

## 4. Processus métier P1 à P6

### P1 · Admission et réadmission — largement réalisé, gouvernance à compléter

| Étape | Réalisé | Réserve |
|---|---|---|
| Dépôt | Formulaire web et API d’admission alignés dans l’arbre local. Nom et prénoms, Terminale, barèmes du bac, pièces dynamiques, fiche PDF signée, comptes existants et réadmission authentifiée. Voies d’import et d’admission directe côté administration. | Dépôt hors connexion horodaté puis synchronisé non repéré. L’admission directe et l’import sont des outils de régularisation ou de saisie, dont l’équivalence au guichet prévu doit être recettée. Identifiants envoyés selon le parcours, notamment le brouillon, et résultat public après publication. |
| Recevabilité et PV | Import, concordance, contrôles de dossier, conduite et loyers selon les règles, décision automatique conditionnée au PV et au barème actif, avec échéance différée possible. | Prouver le blocage de transmission en cas de non-concordance, la correction tracée et l’accusé de réception S/DAL. La séparation entre dépôt et recevabilité doit rester lisible pour le candidat. |
| Classement | Liste provisoire, limite de capacité, catégories, critères, mérite, rangs et files d’attente. | Prouver chaque catégorie cible, le remplacement par le suivant dans les cas du document, la justification du rang et les règles des places non pourvues. |
| Commission | Écrans de décision, approbation, motifs, verrou de la liste et PV exportable. Droits distincts d’approbation et de publication. | Le code démontre une autorisation par permissions. L’exclusivité DG et la séparation effective des comptes doivent être testées. Vérifier la composition de commission, le rôle sans voix du rapporteur et l’inscription des exceptions au PV. |
| Dérogation et réclamation | Dérogation avec motif et historique, réclamations avec périodes, traitement et reporting, statut publié consultable côté étudiant. | Le rôle explicitement reconnu en dérogation diffère de [P]. Le code unique DG et la double piste e-mail/journal ne sont pas repérés. La gouvernance de révision après réclamation reste à arbitrer. |

Preuves · [Contrat mobile](admission-mobile.md), [dépôt](../app/Http/Services/DepotAdmission.php), [PV](../app/Http/Services/ProcesVerbaux/ImportProcesVerbaux.php), [recevabilité](../app/Http/Services/Eligibilite/RecevabiliteDemandes.php), [publication](../app/Http/Services/Eligibilite/ResultatsAdmission.php), [dérogations](../app/Http/Services/AdmissionDerogationService.php), [réclamations](../app/Http/Services/ReclamationService.php).

### P2 · Paiement d’entrée — partiel, circuit Trésor à compléter

- Le code prend en charge les paiements avant attribution, les lignes caution et avance, les mois consécutifs du calendrier et le calcul du montant à partir du tarif. En réadmission, la saisie d’une nouvelle caution est refusée dans le parcours contrôlé.
- Le formulaire principal enregistre les lignes, le mode de paiement, les mois et les notes. Il ne reçoit pas un numéro de quittance du Trésor obligatoire. Un reçu interne ou une référence d’opérateur ne prouve pas l’existence du contrôle d’unicité d’une quittance externe.
- Le référentiel attend une fiche de paiement numérotée, une quittance externe, un contrôle de concordance puis l’ouverture de l’attribution. Il faut tracer ces quatre événements dans la recette et prouver le traitement d’un délai dépassé, du désistement et du retour au suivant.
- Les connecteurs Wave, MTN et CinetPay sont présents. Leur activation et le rapprochement avec le Trésor relèvent d’une décision d’exploitation. Les tests simulés n’attestent pas l’ouverture de ces canaux en production.

Preuves · [Paiements avant attribution](../app/Http/Services/PaiementsAvantAttribution.php), [saisie et rapport](../app/Http/Controllers/admin/immobilier/vie_residentielle/PaiementController.php), [intégration des paiements](payment-integration-status.md).

### P3 · Attribution et entrée — partiel sur la validation et les événements physiques

- Le service verrouille les opérations d’affectation et contrôle le parc, le genre, les restrictions de chambre, la capacité, les réservations et l’éligibilité PMR. Le code gère des lits et une compatibilité appliquée aux arrivées. Le formulaire d’attribution est dans **Résidents et contrats**. Les voies d’admission directe doivent être testées séparément des admissions ordinaires.
- Le contrat, son approbation étudiante, le rendez-vous et l’état des lieux sont présents. Les PDF, photos et approbations disposent de contrôles et d’API. Le référentiel exige un inventaire contradictoire en deux exemplaires à chaque nouvel octroi, y compris en réadmission.
- Le visa S/DAL suivi d’une validation DG par lot, le constat nominatif de remise de clé qui déclenche l’occupation et la règle des 15 jours avec justification ne sont pas démontrés par ces seuls écrans. Le registre du mobilier personnel et la visite médicale ne sont pas repérés comme parcours numériques dédiés.

Preuves · [Allocation](../app/Http/Services/AllocationChambreService.php), [droits d’attribution](attributions-securisees.md), [parcours d’entrée](../app/Http/Services/HousingEntryJourney.php), [états des lieux](api-etats-des-lieux-approbations.md).

### P4 · Vie résidentielle — fortement équipée, règles de gouvernance à reprendre

| Domaine | État observé | Attendu restant |
|---|---|---|
| Loyers | Calendrier, paiements, avances, impayés, quittances/reçus internes et consultation étudiante. Le contrôle de réadmission sait compter les mois soldés et les avances imputables. | Quittance du Trésor, registre par mois et rapprochement de détail. Retenir la règle [P/V] sans pénalité de retard ni expulsion en cours d’année pour le seul impayé. Un rappel simple reste à arbitrer. |
| Maintenance | Déclarations web/API, ordres de travail, interventions, suivi et états du parc. | Vérifier le guichet concierge, la séparation entre constat Sécurité et travaux SDPM, la vérification de clôture, l’affectation des coûts et les urgences. Le mode hors ligne n’a pas été repéré. |
| Discipline | Déclarations, rapports, transitions, historique, sanctions et notation de conduite. Les retraits sont enregistrés et la note peut intervenir sur la réadmission selon les règles. | Le catalogue contient blâme et suspension. Vérifier le conseil, la récidive annuelle, le PV, le recours au Directeur, les fautes graves, la mise en demeure et l’exécution. Corriger la garde de l’API étudiante. |
| Annonces | Diffusion web/e-mail et audiences ciblées. Traitement planifié dans le code. | Vérifier qu’un gestionnaire ne peut publier que pour sa cité et que les contenus ouverts au public sont explicitement autorisés. |
| Absences, visiteurs et visites | Aucun module structuré repéré pour les trois circuits. | Décider de la numérisation des fiches d’absence et médicale, du contrôle à 22 h, du registre des visiteurs et du suivi des visites inopinées. |
| Changement et permutation | Demandes de réaffectation, accord du tiers pour permutation, traitement administratif et contrôles transactionnels. | Valider le décideur S/DAL, la règle de même cité, les cas dérogatoires et l’effet sur l’état des lieux et la caution. La comparaison de chambres ne remplace pas un inventaire croisé. |

Preuves · [Conformité des loyers](../app/Http/Services/Eligibilite/ConformiteDemande.php), [maintenance](../app/Http/Services/InterventionService.php), [discipline](../app/Http/Services/CatalogueSanctions.php), [conduite](../app/Http/Services/NoteConduite.php), [annonces](diffusion-annonces.md), [réaffectations](../app/Http/Services/ReaffectationService.php).

### P5 · Départ, caution et réadmission — largement réalisé, règlement externe à confirmer

- Les demandes de sortie, leur traitement, les états des lieux de sortie et le décompte sont présents. Les règles de clôture prennent en compte les délais, les pièces et les impayés selon le paramétrage. Le calcul de la caution se fonde sur les montants versés et les décomptes précédents. Il distingue retenues, montant à rendre et solde débiteur.
- La clôture et l’archivage sont en place dans le parcours. Vérifier les trois origines du départ, l’état des lieux contradictoire et la reprise de clé, la remise en disponibilité effective ou le maintien en maintenance et la libération de fin d’année pour travaux.
- Le calcul d’un décompte ne démontre pas le remboursement effectif par l’Agence comptable. Il faut rapprocher la référence, le montant, la date et le statut du remboursement et confirmer les retenues et délais. Tester aussi l’absence de double remboursement après plusieurs séjours.
- La réadmission authentifiée contrôle campagne, séjour clôturé et sanctions au dépôt. Les loyers, crédits et conduite sont évalués dans la conformité. Les 10 mois soldés et 100 % des UE doivent être recettés à l’étape de recevabilité, avec les exceptions décidées par le CROU. Le scénario d’un résident souhaitant candidater avant la clôture de son séjour doit être confirmé avec le S/DAL.

Preuves · [Règles de sortie](../app/Http/Services/DepartureClosureRules.php), [caution](../app/Http/Services/CautionResident.php), [réadmission](../app/Http/Services/ReadmissionService.php), [tests des loyers de réadmission](../tests/Feature/LoyersReadmissionTest.php).

### P6 · Pilotage et contrôle — tableaux présents, livrables institutionnels partiels

| Produit demandé | État observé | Contrôle restant |
|---|---|---|
| Rapport journalier de campagne | Indicateurs campagnes et période personnalisable, cohortes et ventilation disponibles selon les écrans. | Prouver le rapport journalier automatique avec jour et cumul, filles/garçons et catégories, puis ses destinataires. |
| Commission et PV | Listes, filtres, compteurs et PV exportable. | Valider demandeurs, recevables et retenus par catégorie et sexe, places restantes, et motif des exceptions dans le PDF final. |
| Encaissements et impayés | Rapport financier et reporting de campagne, mois, cité. Exports de paiements. | Prouver le même état PDF/Excel par cité **et** bâtiment, limité aux mois pertinents après avance. Contrôler les totaux contre des quittances externes. |
| Rapprochement trimestriel | Filtres et exports constituent une base. | Circuit de rapprochement, validation des écarts, historique des corrections, version figée et périmètre de l’Agence comptable non démontrés. |
| Occupation, signalements, discipline et départs | Tableaux opérationnels et statistiques, filtrage de cité et permissions. | Valider les métriques, seuils d’alerte et destinataires. Les soldes et l’occupation affichés sur une période ne constituent pas toujours une photographie historique. |
| Audit, réclamations, bilan annuel | Journal et statistiques des réclamations présents. | Vérifier l’accès nominatif, l’intégrité, la conservation, le contenu d’un éventuel bilan annuel et le format de diffusion au comité. |

Preuves · [Reporting](reporting-hebergement.md), [calcul des rapports](../app/Services/HousingReportingService.php), [rapport financier](../app/Services/RapportFinancier.php), [contrôleur campagnes](../app/Http/Controllers/admin/immobilier/campagnes_admission/CampagnesAdmissionController.php).

## 5. Profils, séparation des tâches et confidentialité

La présence d’une permission dans Laravel démontre que le contrôle est prévu à l’endroit examiné. La conformité d’un profil suppose aussi que ses permissions effectives, son périmètre, les exports et les accès directs soient cohérents. La recette doit utiliser des comptes de test distincts et vérifier les refus autant que les autorisations.

| Profil du guide | Opérations à recetter | État ou contrôle nécessaire |
|---|---|---|
| **Directeur général** | Consultation globale, validation du régime financier, listes et attributions, autorisation des dérogations. | Permissions et écrans existent. Confirmer l’exclusivité de la validation finale et mettre le circuit de dérogation au niveau exigé. |
| **S/DAL** | Paramétrage, PV, arbitrage, transmission, réclamations, rapports. | Modules présents. Vérifier la traçabilité du visa et que le rôle ne peut se substituer au DG sur le forçage cible. |
| **Assistante du S/DAL** | Préparation, consultation autorisée, aucune validation finale. | À tester sur la même liste et le même dossier qu’un compte S/DAL. |
| **Membre de commission** | Accès à la liste soumise, délibération et exceptions. | Tester les onglets et permissions de commission, les pièces accessibles et la traçabilité du PV. |
| **Responsable de l’Accueil** | Supervision des dossiers, pièces, registre et aide à la décision si autorisée. | Distinguer un éventuel assistant IA du moteur de règles et de scoring, qui est identifiable. Activation IA de ce profil non démontrée. |
| **Agent de l’Accueil** | Saisie et recevabilité, constatation sur quittance, aucune attribution. | Vérifier les refus sur attribution, champs sensibles et paiement en ligne. Compléter le constat Trésor. |
| **Chef du service Logement** | Parc, attribution autorisée et suivi de terrain. | Le conseil reste le décideur disciplinaire selon [P/V]. Le rôle est cité dans le contrôle de dérogation actuel, ce qui constitue un écart. |
| **Gestionnaire de cité** | Sa cité, contrat, états des lieux, maintenance, annonces et départs. | Tester un accès direct à un dossier d’une autre cité, en consultation, écriture et export. |
| **Concierge principal** | Clés, états des lieux et suivi du bâtiment. | Prouver la restriction au bâtiment et l’absence d’accès financier. |
| **Concierge coordonnateur** | Saisie des signalements, périmètre bâtiment. | Vérifier l’orientation, l’historique et la séparation des droits avec le principal. |
| **Superviseur Sécurité et infrastructures** | Constat des pannes, inventaire et transmission à SDPM. | Vérifier ses seuls droits sur le parc, l’accès aux rapports transmis et l’absence de droit de décision disciplinaire. |
| **Responsable Communication** | Publication après validation DG. | Le code distingue approbation et publication. Tester un refus avant approbation et l’impossibilité d’approuver avec le compte de publication. |
| **Super-administrateur** | Administration technique, profils, configuration. | Confirmer avec le CROU l’accès de maintenance aux données sensibles, le périmètre et l’audit en production. |
| **Agence comptable et Université** | Quittances et rapprochement pour l’une, PV et rôle observateur pour l’autre. | Maintenir le circuit externe tant qu’une consultation restreinte n’a pas été formellement retenue. |
| **Étudiant** | Son dossier, ses paiements, son contrat, sa chambre, ses demandes. | Des routes mobiles récentes utilisent une garde étudiant et des contrôles d’appartenance. Vérifier toutes les routes historiques et les accès aux pièces. |

### Écart de confidentialité prioritaire

Dans le groupe des incidents disciplinaires étudiants, les routes historiques examinées ne sont pas placées sous la garde `student.api`. Le contrôleur filtre ou crée sur l’identifiant fourni et contrôle l’existence d’une affectation pour une déclaration, sans rattacher l’identifiant au compte authentifié dans les actions lues. La visibilité de ces routes en production dépend du déploiement. La revue statique suffit à justifier une correction préventive et des tests d’accès anonyme, interétudiants et interprofils. Aucun accès à des données réelles n’a été tenté. [Routes API](../routes/api.php), [contrôleur disciplinaire étudiant](../app/Http/Controllers/api/discipline/StudentDisciplinaryReportController.php).

## 6. Couverture mobile

| Parcours | Couverture technique observée | Recette mobile |
|---|---|---|
| Admission | GET public des référentiels et POST multipart dans les modifications locales. Pièces, type de bac et lien signé couverts par des tests du dépôt. | Versionner ensemble API et formulaire mobile. Tester accès sans campagne, erreurs champ par champ, changement de parcours et relance après interruption. |
| Compte, dossier et réadmission | Authentification, jeton étudiant, dossier, transitions et réadmission. | Recetter les règles de propriété, le suivi du statut, la cohérence des états et les refus intercomptes. |
| Entrée, contrat, états des lieux et documents | Routes authentifiées pour les données, PDF et approbations selon le parcours. | Tester cycle résident, contrat non approuvé, accès à une ancienne affectation, signature et fichier téléchargé. |
| Paiements | Données des paiements et API des moyens et transactions en ligne. | Tester avec simulation puis, si autorisé, comptes marchands de recette. Vérifier cohérence entre le solde web et mobile. |
| Maintenance et sortie | Routes étudiantes de dépôt et suivi. | Tester l’affectation active, les pièces et les données d’une autre cité. |
| Discipline, réaffectation, réclamations et résultats | Les incidents ont une API historique. Le Web dispose des parcours de réaffectation, de réclamation et de publication. | Protéger les incidents. Définir les API natives supplémentaires si ces écrans sont prévus dans l’application. Les routes web restent utilisables pour le parcours prévu dans le guide d’intégration. |

L’audit porte sur le serveur et ses interfaces. Il ne confirme pas que chaque fonctionnalité est livrée dans une version distribuée de l’application mobile. [Documentation mobile](api-mobile-etudiant.md), [admission mobile](admission-mobile.md), [routes](../routes/api.php).

## 7. Arbitrages métier à formaliser

| Sujet | Décision à obtenir |
|---|---|
| Sélection et quotas | Seuil pour les écoles sur concours, rang par filière ou par filière et niveau, âge comme condition ou départage, base du quota social, quota comité des résidents et places non pourvues. Vérifier le comportement programmé lorsqu’il matérialise déjà une hypothèse. |
| Finances | Délai et mode de constat, grâce éventuelle, retour au suivant, rappel sans pénalité, format et destinataires du rapprochement trimestriel, mise en service éventuelle de paiements électroniques. |
| Dérogations | Délégation DG éventuelle, durée du code, inscription au PV et contenu de la double trace. |
| Réclamations | Délai, circuit de révision, responsabilité de la décision, accès au suivi et métriques. |
| Discipline | Barème de déduction, remise annuelle, seuil et rôle dans la réadmission, durée de conservation de l’avertissement, récidive, recours et délai. |
| Exploitation résidentielle | Fiches d’absence et médicale, visiteurs, visites, délais d’urgence, modification de chambre et inventaires croisés. |
| Sortie | Préavis, loyer du mois entamé, grille de retenues, remboursement, exclusion ou non-réadmission, dates de libération et devenir des biens pendant les travaux. |
| Pilotage et archives | Indicateurs transmis au DG, seuils d’alerte, bilan annuel, droits de maintenance sur les données sensibles et durée de conservation. |

Les points déjà tranchés dans [P/V] sont à recetter comme règles, notamment le conseil de discipline, la séparation des tâches de publication, l’état mensuel et le rapprochement trimestriel, les trois mois de caution et le nouvel inventaire pour un réadmis à chaque octroi.

## 8. Plan de recette et ordre de traitement

| Lot | Critère d’acceptation principal |
|---|---|
| **P0 · Accès sensibles** | Les requêtes anonymes ou visant un autre étudiant sont refusées. Les permissions couvrent le web, l’API, les fiches PDF et les exports. Un gestionnaire est limité à sa cité et un concierge à son bâtiment. |
| **P1 · Décisions et publication** | Deux comptes distincts exécutent validation DG et publication. Une dérogation est impossible sans autorisation conforme, motif, code requis et journal. Une liste non approuvée ne peut être publiée. |
| **P1 · Entrée financière** | Une fiche numérotée est rapprochée d’une quittance unique. Un doublon et un montant incohérent sont bloqués. Le dossier d’admission à 40 000 FCFA et celui de réadmission à 24 000 FCFA sont testés avec le régime de référence. |
| **P1 · Attribution et discipline** | Deux demandes concurrentes ne consomment pas la même dernière place sur la base de production de recette. La validation et la remise de clé sont traçables. Les sanctions actives et leurs effets suivent le référentiel validé. |
| **P2 · Cohérence du séjour** | Tester une permutation acceptée puis refusée, une maintenance avec indisponibilité, un départ avec restitution et un départ avec dette, puis la réadmission avec 9 et 10 mois soldés et avec les crédits requis. |
| **P2 · Pilotage** | Le rapport D et le cumul sont rapprochés des dossiers sources. Les états mensuel et trimestriel concordent avec le registre, y compris PDF/Excel et ventilation cité/bâtiment. |
| **P3 · Extensions** | Après arbitrage, spécifier le hors-ligne, les absences, les visiteurs, le registre médical et le bilan annuel avec leurs règles de conservation. |

## 9. Vérifications et limites

- **Suite PHPUnit complète en environnement de test SQLite** · 817 tests, 6 377 assertions, 9 erreurs et 26 échecs. PHPUnit signale aussi 1 test ignoré, 1 test risqué et 1 dépréciation. Le résultat global est donc rouge.
- **Suite ciblée Hébergement** · 82 tests et 522 assertions, 1 échec. Le test de confirmation PMR par un agent reçoit HTTP 403 alors qu’il attend une réussite. Il faut vérifier le profil de test et les droits réellement attendus pour cet acte.
- Les sorties montrent, entre autres, une extension PHP ZIP absente pour un export Excel, des tests de scoring appelant un ancien contrôleur absent, des fixtures SQLite incomplètes et des attentes divergentes sur le parcours étudiant. Les échecs de la suite ne permettent pas d’attribuer automatiquement une anomalie à la production. Il faut distinguer dépendance d’environnement, test à actualiser et défaut métier.
- Aucun déploiement, appel à un opérateur de paiement ou essai en production n’a été effectué. Les mises en service, les profils réels, les verrouillages MySQL en concurrence, le cron et les documents exportés restent des vérifications de recette.
- Les conclusions « non repéré » peuvent être révisées si un écran, une branche, une intégration externe ou un paramétrage de production documenté est fourni.

## 10. Décision de recette

Le périmètre fonctionnel est suffisamment avancé pour une recette métier de bout en bout. La conformité au référentiel reste à établir sur les contrôles d’accès, l’autorité de décision, la quittance du Trésor et les événements d’entrée et de sortie. Les lots ci-dessus permettent de valider les parcours déjà disponibles tout en isolant les décisions à faire confirmer par le CROU.

## 11. Traçabilité des workflows HTML

Les identifiants ci-dessous sont ceux des logigrammes. La numérotation des phases HTML est propre à chaque fichier. Par exemple, **P4 dans [H]** désigne le paiement d’entrée, rattaché à **P2 dans [G]**.

### 11.1. Admission et réadmission [H]

| Étapes | Règle documentée | Couverture et point de contrôle |
|---|---|---|
| A1–A4 | Le comité fixe les places et quotas, la saisie est soumise au visa S/DAL, puis l’ouverture gèle les paramètres. | **Partiel.** Les places, les critères et leur gel sont implémentés. Le visa et l’historique complet des paramètres restent à démontrer. [Critères](../app/Http/Services/Eligibilite/CriteresCampagne.php) |
| D0–D2 | Dépôt en ligne, hors ligne ou à l’Accueil. Contrôle des pièces et des dix mois de loyer pour les réadmis, avec motif visible si irrecevable. | **Partiel.** Dépôt web/mobile, import et contrôle de conformité présents. Synchronisation hors ligne non repérée. Tester le motif visible avant et après publication, ainsi que le rattachement et l’horodatage des demandes papier. [Dépôt](../app/Http/Services/DepotAdmission.php), [conformité](../app/Http/Services/Eligibilite/ConformiteDemande.php) |
| R0–R3 | PV signé, import avec lignes rejetées, seuil d’UE, catégories concours, mérite, clubs, cas sociaux et comité, puis liste élargie avec k candidats par place. | **Partiel.** Import, conformité, rang et capacité de liste existent. Les catégories sans données métier ne bénéficient pas toutes d’un classement distinct. Tester le seuil et les quotas de chaque catégorie sur un PV de recette. [Import](../app/Http/Services/ProcesVerbaux/ImportProcesVerbaux.php), [classement](../app/Http/Services/Eligibilite/ClassementProvisoire.php) |
| R4–R6 | Si un classé n’a pas déposé, le S/DAL confirme le remplaçant suggéré. Une divergence avec le PV bloque la transmission. | **Partiel.** Pour la catégorie C2, le classement fait déjà passer le suivant lorsqu’un mieux classé au PV est sans demande. Un visa distinct du remplaçant n’est pas établi. La concordance rend un dossier non conforme en cas d’écart. Le blocage et la levée tracée à l’échelle de la liste complète sont à recetter. [Classement](../app/Http/Services/Eligibilite/ClassementProvisoire.php), [conformité](../app/Http/Services/Eligibilite/ConformiteDemande.php) |
| M1–M2 | Admission classée sur le mérite, l’éloignement du lieu du bac et la priorité aux boursiers, avec vérification S/DAL. | **Partiel.** Le mérite et la priorité paramétrable sont présents. Vérifier que la distance servant au classement est bien celle du lieu d’obtention du bac et que l’ordre des critères correspond à la version en vigueur. [Classement](../app/Http/Services/Eligibilite/ClassementProvisoire.php) |
| C0–C4 | Accusé de réception du rapporteur, avis de terrain en cas d’égalité, exceptions motivées et PV de délibération. | **Partiel.** Approbation, départages et PV existent. L’accusé nominatif, le recueil de l’avis du gestionnaire et du concierge, et l’inscription des exceptions dans le PV final restent à démontrer. [Contrôleur de campagne](../app/Http/Controllers/admin/immobilier/campagnes_admission/CampagnesAdmissionController.php) |
| C5–C7 | Validation DG, publication par la Communication, notification individuelle avec motif. | **Écart de diffusion et contrôle de rôles.** Approbation et publication disposent de droits distincts. Les résultats sont consultables sur la plateforme et la notification individuelle n’est plus planifiée. Le PDF est disponible côté administration. La publication sous forme d’image reste à confirmer. [Publication](../app/Http/Services/Eligibilite/ResultatsAdmission.php), [planification](../routes/console.php) |
| Q1–Q4 | Réclamation tracée, instruction S/DAL et révision éventuelle par la commission ou le DG. Le logigramme marque ce circuit comme restant à valider. | **Partiel, arbitrage.** Dépôt et traitement identifiés. Recetter le numéro de suivi, la réponse motivée et le passage obligatoire par le décideur habilité avant republication. [Réclamations](../app/Http/Services/ReclamationService.php) |
| B1–B8 | Fiche numérotée, quittance externe unique et cohérente, délai, désistement et proposition au suivant. | **Partiel.** Paiements d’entrée et admission manuelle depuis la file publiée identifiables. La promotion manuelle ne démontre pas le déclenchement automatique après échéance. Il reste à prouver le lien entre fiche, quittance et changement d’état du dossier. [Paiements d’entrée](../app/Http/Services/PaiementsAvantAttribution.php), [file publiée](../app/Http/Services/Eligibilite/ResultatsAdmission.php) |
| E1–E5 | Chambre compatible, visa S/DAL, validation DG par lot, contrat et état des lieux, remise de clé puis occupation. | **Partiel.** Les contrôles d’affectation et le parcours documentaire existent. Tester les conditions de passage entre réservation, validation, entrée et occupation. [Allocation](../app/Http/Services/AllocationChambreService.php), [entrée](../app/Http/Services/HousingEntryJourney.php) |

### 11.2. Pilotage et vie résidentielle

| Source et étapes | Critère de recette ajouté par la lecture du logigramme |
|---|---|
| [P-HTML] G1–G7 | Tester la demande exceptionnelle de modification après ouverture, le motif, le visa et le journal ancienne valeur, nouvelle valeur, auteur et heure. Le gel des critères est déjà identifiable. |
| [P-HTML] C1–C6, V1–V12 | Contrôler le rapport jour/cumul, les statistiques de commission, le blocage de transmission, l’accusé S/DAL, la trace e-mail/journal du forçage et le déverrouillage de la publication après validation DG. Le tableau des réclamations est une proposition métier même si un reporting existe dans le code. |
| [P-HTML] F1–F10 | Recetter le registre étudiant × mois, le PDF et l’Excel par cité et bâtiment, puis un trimestre avec un écart corrigé et tracé. Le rappel simple est indiqué comme option à valider. |
| [P-HTML] R1–R10, B1–B6 | Recetter la visibilité par cité, les états du parc, les travaux de fin d’année et leur effet sur les indicateurs. Séparer le bilan annuel proposé de la clôture et de l’archivage attendus. |
| [V-HTML] I0–I6, L1–L11 | Tester la date de décision, les 15 jours et l’exception justifiée, les deux exemplaires de l’inventaire et la remise de clé. Sur le loyer, vérifier les mois acquis par avance et le signalement d’une quittance incohérente. |
| [V-HTML] M1–M8, A1–A4, V1–V2, C1–C4 | Vérifier l’escalade concierge, gestionnaire, Sécurité et SDPM, la fermeture et la remise en service de la chambre. Les circuits absence et visites restent non repérés sous forme structurée. Les permutations existent, avec les inventaires croisés et le visa à valider. |
| [V-HTML] D0–D8 | Vérifier la distinction constat, transmission et décision, l’avertissement écrit, la récidive dans l’année, le recours et la mise en demeure. Les points de conduite sont implémentés. Le barème applicable reste à confirmer. |
| [V-HTML] X0–X8, R0–R2 | Tester l’origine du départ, la reprise de clé, le décompte et la preuve du remboursement, ainsi que la continuité de la caution en réadmission. Le code exige un séjour clôturé au dépôt de réadmission. Le logigramme présente la vérification de réadmission en parallèle de la fin d’année. L’ordre effectif doit être validé. |

### 11.3. Divergences entre documents et décisions de lecture

| Sujet | Divergence | Règle retenue pour l’audit |
|---|---|---|
| Fréquence du rapprochement | [H] K1 mentionne une confrontation hebdomadaire pendant la campagne. [P] et [P-HTML] écartent explicitement cette fréquence au profit du trimestre. | État mensuel et confrontation trimestrielle. L’hebdomadaire demeure une divergence documentaire. |
| Autorité disciplinaire | [G] attribue la décision au Chef du service Logement. [P/V] et leurs HTML identifient le conseil présidé par le Directeur. | Conseil de discipline, avec recours auprès du Directeur. Distinguer constat, décision et exécution. |
| Exceptions en commission | [H] C3 prévoit des exceptions motivées au PV. [P-HTML] V6–V9 impose un circuit DG pour le forçage. | Un avis de commission et un forçage sont deux actes distincts. Le forçage doit conserver l’autorisation, le motif et le journal. L’inscription détaillée au PV reste soumise à l’arbitrage indiqué dans [P]. |
| Paramétrage financier et ouverture | [H] A2–A3 prévoit la saisie technique et un visa S/DAL. [P] G3 demande une validation financière DG. | Vérifier les deux visas à leurs périmètres respectifs. Le visa financier DG doit rester identifiable séparément. |
| Paiement électronique | [H] et [G] décrivent le guichet en espèces. [P/V] reconnaissent la possibilité électronique ultérieure. | Constater la présence des connecteurs dans le dépôt et vérifier la décision opérationnelle concernant leur activation. |
