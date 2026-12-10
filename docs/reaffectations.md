# Réaffectations et permutations de chambre

Un résident peut changer de chambre pour **raison de santé**, **conflit entre colocataires** ou **autre motif** :

- **réaffectation** : il est installé dans une nouvelle chambre, choisie par le service ;
- **permutation** : deux résidents échangent leurs chambres (et leurs lits).

Code : `App\Http\Services\ReaffectationService` (règles et exécution), modèles `Reaffectation` et `ReaffectationEtape`, migrations `2026_12_10_000001_create_reaffectations_tables.php` et `2026_12_10_000002_add_reaffectations_permissions.php`. L'API mobile n'est pas concernée (à ajouter plus tard par le responsable de l'API si besoin).

## Ce qui change lors de l'exécution

L'assignation du résident (`assignation_chambres`) est **conservée** : contrat approuvé, loyers, caution, rendez-vous d'entrée et dossier y restent rattachés. Seuls `chambre_id` et `lit_id` changent, `type_assignation` passe à `reaffectation` (indicateur « réaffectation(s) » de Vie résidentielle) et une ligne est ajoutée dans `commentaires`.

- Les loyers **non soldés** du séjour (`solde_restant > 0`) suivent la nouvelle chambre (`chambre_id`, `cite_id`), sinon le paiement en ligne ne les retrouverait plus ; les loyers soldés gardent la chambre où ils ont été dus. Les montants ne sont pas recalculés.
- L'occupation des deux chambres est recalculée (`Chambre::actualiserOccupation`).
- La chambre et le lit de départ, la chambre et le lit d'arrivée, la cité de départ et chaque étape sont gardés dans `reaffectations` / `reaffectation_etapes`.
- L'état des lieux des chambres n'est pas automatique : il reste à faire avec « Départs & état des lieux » si le service le souhaite.

## Règles

Communes :

- le résident doit avoir un séjour actif (`AssignationChambre::actives()`) ;
- pas de demande de sortie en attente : elle bloque le dépôt, la décision directe et l'exécution (l'inverse n'est pas contrôlé : `dashboardController::storeDepartureRequest`, partagé avec l'API, n'a pas été modifié) ;
- une seule demande ouverte (`en_attente`) par étudiant, comme demandeur ou comme second étudiant.

Réaffectation : la nouvelle chambre passe par `AttributionRules::verifier` (chambre, bâtiment et cité actifs, chambre « disponible », place libre, PMR, sexe aux trois niveaux et sexe des occupants, sanction bloquante) — sans contrôle de campagne ; le lit est choisi par `LitService::choisir` (premier lit libre par défaut).

Permutation : chaque résident doit pouvoir entrer dans la chambre de l'autre, la place libérée étant comptée comme libre (`ReaffectationService::erreursPermutation`) : chambre active et en service (« disponible » ou « occupée »), PMR, sexe de la chambre / du bâtiment / de la cité et des occupants restants, sanction bloquante. Les deux résidents ne doivent pas déjà partager la même chambre.

Tous les verrous (étudiants puis chambres) sont pris dans un ordre fixe, dans la transaction de la décision.

## Côté étudiant

`/etudiant/dashboard?section=demandes&onglet=reaffectation`, onglet « Réaffectation / permutation » après « Sortie de chambre » (props `reaffectation` de `App\Services\EtudiantReaffectations`, contrôleur `etudiant\ReaffectationController`).

L'onglet affiche l'**historique de toutes les demandes** de l'étudiant, sous forme de tableau (demande, motif, date de dépôt, statut ; la prise en charge souhaitée est dans « Voir le suivi »), avec un statut simplifié — « En attente », « Acceptée » (exécutée), « Rejetée » (par le service, avec le motif), « Annulée » — et, par ligne, l'œil « Voir le suivi » (fenêtre : chambres, explications, commentaire du service, étapes) et « Annuler la demande ». Le bouton « Nouvelle demande » ouvre le formulaire dans une fenêtre modale ; il est grisé, avec la raison, quand une demande est déjà en attente (déposée par l'étudiant ou permutation le concernant), qu'une sortie est en cours ou sans chambre occupée.

Assistant en 3 étapes (cases à cocher à choix unique pour le type et la prise en charge) :

1. **Demande** : réaffectation ou permutation ; motif (santé, conflit entre colocataires, autre) — « Autre motif » exige une précision (150 caractères, `motif_precision`) ; prise en charge souhaitée : « Dans l'immédiat » ou « À une date précise » (date postérieure à aujourd'hui, `prise_en_charge` / `date_souhaitee`) ;
2. **Explications** : texte obligatoire (10 à 2 000 caractères) ; pour une permutation, matricule de l'autre étudiant (casse et espaces indifférents) ;
3. **Confirmation** : récapitulatif et certification des informations.

La date souhaitée est une indication pour le service : la validation exécute le changement de chambre immédiatement. Elle est affichée dans la liste, le détail, la fenêtre « Traiter » et l'export. La précision du motif est aussi demandée dans la fenêtre admin « Nouvelle réaffectation ». Colonnes ajoutées par la migration `2026_12_10_000003_add_precisions_to_reaffectations.php`.

Une permutation est d'abord contrôlée (même message générique si les règles ne sont pas respectées, pour ne rien révéler de la situation de l'autre étudiant), puis part **directement au service Accueil et Logements** : l'accord de l'autre étudiant n'est pas demandé. L'autre étudiant la voit dans son historique (« En attente ») ; les explications du demandeur ne lui sont pas montrées. Les permutations qui attendaient encore un accord ont été transmises au service par la migration `2026_12_10_000004_supprimer_accord_permutation_reaffectations.php`.

Le demandeur peut annuler sa demande tant qu'elle n'est pas traitée. Les étapes, la décision et le motif d'un rejet sont visibles dans l'onglet.

## Côté service Accueil et Logements

Menu **Gestion Hébergement › Réaffectations** (`/admin/gestion-hebergement/reaffectations`, contrôleur `admin\immobilier\reaffectations\ReaffectationController`, page `Admin/Hebergement/Reaffectations/Index`).

- **Indicateurs** : « Toutes les demandes », « À traiter », « Demandes acceptées » (exécutées), « Demandes refusées » (rejetées), selon la recherche et le type choisis. Un clic sur un indicateur filtre le tableau sur ses demandes (paramètre `onglet`, repris par les exports) ; « Toutes les demandes » retire ce filtre.
- **Historique** : toutes les demandes, quel que soit leur statut (affiché dans la liste) ; recherche (nom, matricule, numéro `REA-AAAA-00000`) et filtre par type. L'œil ouvre le détail et l'historique des étapes.
- **Traiter** (demande « À traiter ») : « Valider » exécute immédiatement la réaffectation (choix de la chambre — liste filtrée sur le sexe, le PMR et les lits libres — et du lit) ou la permutation ; « Rejeter » exige un motif, communiqué à l'étudiant.
- **Nouvelle réaffectation** : décision directe du service (conflit, raison de santé…) en 3 étapes (opération et résident, chambre ou second résident, description), exécutée à l'enregistrement, sans accord des étudiants.
- **Exporter** (au-dessus du tableau) : l'historique avec les filtres en cours, en CSV (séparateur `;`, UTF-8) ou en PDF à imprimer (`?format=pdf`, s'ouvre dans un nouvel onglet).

| Statut | Signification |
| --- | --- |
| `en_attente` | À traiter par le service |
| `validee` | Exécutée (« Exécutée ») |
| `rejetee` | Rejetée par le service (motif obligatoire) |
| `refus_tiers` | Refusée par l'autre étudiant (ancien circuit, conservé pour l'historique) |
| `annulee` | Annulée par le demandeur |

## Droits (module `hebergement.reaffectations`)

| Permission | Usage |
| --- | --- |
| `hebergement.reaffectations.view` | Page, historique, détail |
| `hebergement.reaffectations.traiter` | Valider ou rejeter une demande d'étudiant |
| `hebergement.reaffectations.create` | Réaffecter ou permuter directement |
| `hebergement.reaffectations.export` | Export CSV |

Test : `php artisan test --filter=ReaffectationsTest`
