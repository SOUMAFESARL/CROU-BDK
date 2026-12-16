# Intégration mobile de la demande d’admission CROU

## Parcours

1. Charger `GET /api/V1/auth/admission` avec `Accept: application/json`. Ce point d’entrée public ne demande aucun jeton. Utiliser l’URL de l’environnement CROU, avec le segment `V1` en majuscules.
2. Si `data.campagne` vaut `null`, désactiver le dépôt et afficher qu’aucune campagne n’est ouverte. Sinon afficher l’année et la date limite fournies.
3. Construire l’assistant **Identité → Études → Situation → Adresse → Documents** à partir des référentiels de la réponse. À la dernière étape, demander à l’étudiant de certifier l’exactitude de ses informations, comme sur le web. Cette case est contrôlée dans l’interface.
4. Envoyer `POST /api/V1/auth/register` sans jeton, en `multipart/form-data` avec `Accept: application/json`. Laisser la bibliothèque HTTP générer le séparateur multipart. Désactiver le bouton pendant l’envoi.
5. Afficher la confirmation et proposer la fiche PDF lorsque le lien est fourni. Pour une demande soumise, suivre le message renvoyé et orienter vers la page publique `/resultats` après publication des listes définitives.

## Données d’initialisation

Toutes les clés ci-dessous se trouvent dans `data`.

| Clé | Structure et usage |
|---|---|
| `campagne` | `null` ou `{id, annee, dateLimite}`. Date d’affichage `JJ/MM/AAAA`. |
| `genres`, `groupesSanguins`, `filieres`, `regions` | Listes de `{id, libelle}`. Traiter les identifiants comme des chaînes. |
| `typesPiece` | Liste de `{id, libelle}`. Le choix peut désigner un document obligatoire de campagne. À défaut, le serveur renvoie les types de pièce d’identité. |
| `niveaux` | Liste ordonnée du plus bas au plus haut, chaque entrée contient `{id, libelle, terminale}`. |
| `villes` | `{id, libelle, region}`. Filtrer sur l’identifiant de la région sélectionnée. |
| `documents` | `{slug, nom, requis, bachelier, formats}`. `formats` contient des extensions minuscules sans point. |
| `typesBac` | `{id, libelle, bareme}`. `general` sur 400, `technique` sur 480. |
| `tailleMaxDocumentOctets` | 2 097 152 octets par document. |

## Champs du dépôt

| Étape | Clé multipart | Saisie |
|---|---|---|
| Campagne | `id_campagne` | Obligatoire. Utiliser `data.campagne.id`. |
| Identité | `genre` | Obligatoire. ID de `genres`. |
| Identité | `nom`, `prenoms` | Obligatoires. 100 et 150 caractères maximum. Le serveur normalise le nom et compose le nom d’affichage. |
| Identité | `date_naissance`, `lieu_naissance` | Obligatoires. Date antérieure à aujourd’hui, au format `AAAA-MM-JJ`. Lieu de 255 caractères maximum. |
| Identité | `nationalite` | Obligatoire. 100 caractères maximum. |
| Identité | `telephone`, `email` | Obligatoires. Téléphone ivoirien à 10 chiffres, à transmettre en texte pour conserver le zéro initial. Le serveur normalise les séparateurs et l’indicatif +225. E-mail valide. |
| Identité | `type_piece`, `num_piece`, `date_exp_piece` | Obligatoires. ID de `typesPiece`, numéro en texte, date au format `AAAA-MM-JJ`. |
| Identité | `groupe_sanguin` | Facultatif. ID de `groupesSanguins`. |
| Études | `niveau_precedent`, `niveau` | Obligatoires. IDs de `niveaux`. Le niveau actuel exclut la Terminale et ne peut pas être inférieur au précédent. |
| Études | `filiere` ou `filiere_autre` | Exiger l’un des deux dans l’interface, comme sur le web. ID de `filieres` ou texte libre de 150 caractères maximum. |
| Études | `matricule` | Obligatoire hors parcours Terminale. Texte de 50 caractères maximum. |
| Études | `type_bac`, `ville_bac`, `num_table_bac` | Obligatoires après la Terminale uniquement. Type issu de `typesBac`, ville de 150 caractères maximum, numéro de 50 caractères maximum. Le serveur normalise le numéro de table en majuscules. |
| Études | `moyenne` | À exiger dans l’interface lors d’un envoi, comme sur le web. Note brute entre 1 et le barème après la Terminale. Moyenne de 1 à 20 dans les autres cas. Utiliser un point décimal. Le serveur accepte une valeur absente et convertit la note du bac sur 20 à l’enregistrement. |
| Études | `credit_valider` | Facultatif hors Terminale. Entier compris entre 0 et 60. |
| Situation | `boursier` | `1` pour oui, `0` pour non. |
| Adresse | `region` ou `region_autre` | Un ID de `regions` ou un texte libre de 150 caractères maximum. |
| Adresse | `ville` ou `ville_autre` | Un ID de la région sélectionnée ou un texte libre de 150 caractères maximum. Si la région est saisie librement, envoyer `ville_autre`. |
| Adresse | `adresse`, `distance` | Adresse obligatoire, 255 caractères maximum. Distance facultative. Reprendre la saisie positive en kilomètres du web et transmettre un nombre avec point décimal. |
| Documents | Un fichier par `slug` | Chaque fichier est une partie multipart au premier niveau avec le slug comme nom de champ. Aucun objet `documents` imbriqué. Suivre `requis`, `bachelier`, `formats` et la taille maximum. |
| Mode | `save_as_draft` | Facultatif. Omettre pour le dépôt normal. `1` crée un brouillon si l’application propose cette action. Les mêmes validations de dépôt s’appliquent. |

L’année académique actuelle vient de la campagne. L’année précédente et le redoublement sont calculés côté serveur. L’égalité des deux niveaux indique un redoublement. L’application envoie `nom` et `prenoms` séparément.

### Parcours Terminale

Quand le niveau précédent porte `terminale: true`, afficher les champs bac et effacer `matricule` et `credit_valider`. La pièce `releve-notes-bac` est exigée quand elle figure dans la réponse avec `bachelier: true` et `requis: true`, même si elle n’a pas été sélectionnée dans la campagne. Hors Terminale, retirer les champs et le fichier propres au bac. Au changement de parcours ou de barème, revérifier la note avant l’envoi.

### Compte et campagne

- Un nouveau dossier crée un compte si les contrôles d’identité passent. L’e-mail, le téléphone, la pièce et le matricule sont soumis aux contrôles d’unicité applicables.
- Un compte existant sans séjour CROU peut recevoir une nouvelle demande. La reconnaissance se fait par e-mail et matricule concordants. Pour une fiche sans e-mail, il faut le matricule et le téléphone enregistré, avec une adresse e-mail disponible.
- Une seule demande par étudiant et campagne, quel que soit l’état de la précédente. Une chambre déjà proposée ou réservée et les restrictions disciplinaires peuvent bloquer un nouveau dépôt.
- Un étudiant hébergé actuellement ou par le passé passe par la réadmission authentifiée `GET/POST /api/V1/readmission` avec `Authorization: Bearer <token>`.
- Le serveur revérifie l’ouverture de la campagne au dépôt. Après une erreur de campagne, rafraîchir le formulaire.
- Les saisies libres approuvées par la validation sont rapprochées du référentiel existant ou ajoutées si nécessaire.

## Réponse et erreurs

```json
{
  "message": "Dossier soumis. …",
  "eligible": false,
  "etat_dossier": "soumis",
  "demande_id": "identifiant-du-dossier",
  "fiche_url": "https://crou.exemple/demande/identifiant-du-dossier/fiche?…"
}
```

- **200**. Le dépôt est enregistré. `eligible: false` à ce stade signifie que ce dépôt ne prononce pas l’éligibilité. Afficher `etat_dossier` et le message de confirmation.
- **Brouillon**. `fiche_url` vaut `null`. Les identifiants peuvent être envoyés par e-mail pour permettre la connexion et la soumission. Pour un compte existant avec un mot de passe, utiliser les identifiants habituels. Après connexion, consulter `GET /api/V1/dossiers/{demande}` et soumettre un brouillon via `POST /api/V1/dossiers/{demande}/transition` avec `{"etat":"soumis"}`.
- **PDF**. Ouvrir `fiche_url` telle quelle, paramètres de signature compris. Elle expire après deux heures. La version publique est restreinte lorsqu’une demande a été déposée sur un compte existant. Aucun mot de passe n’est envoyé pour une demande soumise.
- **422**. Lire `errors` sous la forme `{champ: ["message"]}`. Pour un fichier, la clé est son slug. Afficher les erreurs de champ sous la saisie et présenter les erreurs `id_campagne`, `campagne_id` ou `dossier` en tête du formulaire.
- **413**. Si l’hébergeur refuse la taille totale de la requête, informer l’étudiant et conserver ses saisies.
- **429**. Attendre selon `Retry-After` si présent. La lecture est limitée à 60 requêtes par minute et le dépôt à 10 par minute.
- **5xx ou interruption réseau**. Conserver la saisie et les fichiers sélectionnés. Éviter un renvoi automatique dont l’issue est inconnue. Un second dépôt pour la même campagne peut être refusé comme doublon.

### Mise à jour du client existant

`POST /api/V1/auth/register` reste le point d’entrée du dépôt et conserve les clés de succès existantes. L’ancien formulaire réduit doit être remplacé par le contrat ci-dessus. Les listes génériques de paramétrage et la route `campagne/derniere-campagne` peuvent encore servir à d’autres écrans. Pour ce formulaire, charger `auth/admission`.

## Exemple multipart

Les IDs d’exemple doivent être remplacés par ceux retournés par le GET. Ajouter les autres pièces requises sous leurs slugs respectifs.

```bash
curl -X POST "$CROU_BASE_URL/api/V1/auth/register" \
  -H 'Accept: application/json' \
  -F 'id_campagne=ID_CAMPAGNE' \
  -F 'genre=ID_CIVILITE' -F 'nom=Kouassi' -F 'prenoms=Aya' \
  -F 'date_naissance=2008-01-02' -F 'lieu_naissance=Bondoukou' \
  -F 'nationalite=Ivoirienne' -F 'telephone=0700000000' -F 'email=aya@example.test' \
  -F 'type_piece=ID_TYPE_PIECE' -F 'num_piece=PJ-112' -F 'date_exp_piece=2030-01-01' \
  -F 'niveau_precedent=ID_TERMINALE' -F 'niveau=ID_LICENCE_1' -F 'filiere=ID_FILIERE' \
  -F 'type_bac=technique' -F 'moyenne=300' -F 'ville_bac=Bondoukou' -F 'num_table_bac=26AB123' \
  -F 'boursier=0' -F 'region=ID_REGION' -F 'ville=ID_VILLE' -F 'adresse=Bondoukou' \
  -F 'releve-notes-bac=@releve.pdf' -F 'extrait-de-naissance=@extrait.pdf'
```
