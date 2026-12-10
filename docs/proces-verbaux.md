# Procès-verbaux de délibération

Page **Gestion hébergement › Procès-verbaux** (`/admin/gestion-hebergement/proces-verbaux`, route `admin.hebergement.proces_verbaux.index`, page React `Admin/Hebergement/ProcesVerbaux/Index`).

Chaque import est une **liste** (un procès-verbal) rattachée à une ou plusieurs **campagnes** et nommée par un **titre**. Toutes les listes sont regroupées dans la **liste globale** ; l’**historique** des imports permet de retirer une liste importée avec toutes ses lignes.

## Import d’une liste

Bouton **Importer une liste** : un seul écran (`resources/js/components/proces-verbaux/import-dialog.tsx`) avec

- le **modèle Excel** à télécharger (`…/proces-verbaux/modele`), en haut du formulaire ;
- **Titre de la liste** (obligatoire, 150 caractères max.) ;
- **Campagnes concernées** (au moins une, 50 au maximum, sélection multiple avec recherche ; campagnes non supprimées, sans doublon) : la liste et ses lignes, enregistrées une seule fois, relèvent de chacune de ces campagnes ;
- le **fichier** `.xlsx` ou `.csv` (séparateur `;` ou `,`), 10 Mo et 10 000 lignes au maximum.

Colonnes du modèle (en-têtes à conserver) :

| Colonne | Obligatoire | Règle |
| --- | --- | --- |
| Matricule | oui | 50 caractères max., espaces retirés, en majuscules |
| Civilité | oui | `Homme` ou `Femme` (libellés de la table `genre`) ; « M. », « Monsieur », « H » / « Mme », « Mlle », « Madame », « F » acceptés |
| Nom étudiant | oui | 100 caractères max. |
| Prénoms étudiant | oui | 150 caractères max. |
| Filière | oui | texte libre (150 caractères max.) |
| Niveau | oui | texte libre (100 caractères max.) |
| Rang | non | entier ≥ 1 ; « 1er », « 3e », « 2 ex » acceptés |
| Moyenne | oui | entre 0 et 20, virgule ou point |
| % d’UE validées | oui | entre 0 et 100 ; « 85 », « 85 % » ou cellule Excel au format pourcentage (0,85) |
| Crédits validés | oui | entier entre 0 et 60 ; « 48 » ou « 48/60 » |
| Année | oui | année académique `2025-2026` (`2025/2026` accepté, années consécutives) |

En-têtes alternatifs acceptés : `civilite`, `genre`, `sexe`, `nom`, `prenoms`, `annee_academique`, `pourcentage_ue`, `credits`, `classement`, etc. (`App\Http\Services\ProcesVerbaux\ImportProcesVerbaux::ALIAS`).

Règles :

- Un étudiant ne figure qu’**une fois par campagne et par année** : une ligne dont le matricule figure déjà (plus haut dans le fichier, ou dans une autre liste rattachée à l’une des campagnes choisies) est refusée. Pour remplacer une liste, la retirer de l’historique puis la réimporter.
- Les lignes invalides ou en double sont listées dans une fenêtre (« Ligne N : … ») sans bloquer les autres.
- Aucune ligne valide : la liste n’est pas créée.
- Une colonne du modèle absente bloque tout l’import.

Deux indicateurs cliquables (campagne affichée) servent de sélecteur de vue : **Étudiants** (liste globale) et **Listes importées** (historique).

## Liste globale (indicateur « Étudiants »)

Lignes de toutes les listes importées. Filtres : campagne (par défaut la plus récente ayant des listes, ou « Toutes les campagnes »), liste importée, filière, niveau, recherche (matricule, nom, prénoms). Tri : filière, niveau, rang, nom. Colonnes « Civilité » et « Crédits validés » (affichés « 48/60 ») : « — » pour les listes importées avant l’ajout de ces colonnes. Une ligne peut être supprimée individuellement. Pagination : 50 lignes par page ; le tableau affiche 10 lignes et défile verticalement (en-tête figé).

**Exporter** (en-tête de page, vue « Étudiants », droit `export`) : télécharge toutes les lignes de la liste globale telle qu’affichée (mêmes filtres et même tri, sans pagination) — `…/proces-verbaux/export/excel` (classeur .xlsx, valeurs numériques) ou `…/export/pdf` (A4 paysage, ouvert dans un nouvel onglet, en-tête de l’établissement, campagne, liste et filtres appliqués). Colonnes : N°, matricule, civilité, nom, prénoms, filière, niveau, rang, moyenne, % d’UE validées, crédits validés, année, liste d’origine. Bouton désactivé quand aucune ligne ne correspond.

## Historique (indicateur « Listes importées »)

Listes importées de la campagne affichée, la plus récente d’abord : titre, fichier d’origine, campagnes, nombre d’étudiants, date et auteur de l’import. Actions : **Voir les lignes** (liste globale filtrée sur la liste, sous la campagne affichée si la liste en relève, sinon « Toutes les campagnes ») et **Retirer la liste** (supprime la liste et toutes ses lignes, après confirmation).

## Données

Migration `2026_11_30_000002` :

- `proces_verbaux_imports` (modèle `App\Models\ProcesVerbalImport`) : `id_import` (UUID), `titre`, `fichier`, `importe_par`, horodatage ;
- `proces_verbaux_import_campagnes` (relation `ProcesVerbalImport::campagnes()`, migration `2026_11_30_000005`) : `import_id`, `campagne_id`, clé `(import_id, campagne_id)` — campagnes d’une liste ;
- `proces_verbaux` (modèle `App\Models\ProcesVerbal`) : `id_proces_verbal` (UUID), `import_id`, `matricule`, `civilite` (`Homme`/`Femme`, nullable, migration `2026_11_30_000006`), `nom`, `prenoms`, `filiere`, `niveau`, `rang`, `moyenne`, `pourcentage_ue`, `credits_valides` (sur 60, nullable, migration `2026_11_30_000004`), `annee`, horodatage ; unicité `(import_id, matricule, annee)`. La campagne d’une ligne est celle(s) de sa liste ; l’unicité par campagne et par année est contrôlée à l’import.

La migration `2026_11_30_000005` reprend la campagne de chaque liste existante dans `proces_verbaux_import_campagnes`, puis retire `campagne_id` des tables `proces_verbaux_imports` et `proces_verbaux`.

## Concordance des demandes avec le PV

Dès qu’une demande est déposée (et à chaque calcul des listes, donc aussi pour un PV importé après la demande), les valeurs saisies par l’étudiant sont comparées à sa ligne du PV (`App\Http\Services\ProcesVerbaux\ConcordanceProcesVerbal`, critère « Concordance avec le PV » de `ConformiteDemande`) ; la liste provisoire est ensuite générée selon les critères de la campagne, parmi les demandes concordantes.

- **Croisement** : matricule du compte étudiant (espaces retirés, majuscules) = matricule de la ligne, parmi les listes rattachées à la campagne de la demande. Plusieurs années pour un même matricule : celle de l’année académique précédente de la demande, sinon la plus récente.
- **Valeurs comparées** : civilité (genre du compte), nom et prénoms (sans accents ni casse, ordre des mots indifférent), filière (nom ou code de la filière de la demande), niveau (niveau précédent de la demande, nom ou abréviation ; « Licence 1 » = « L1 »), moyenne (au centième), crédits validés. Une colonne vide dans le PV (liste importée avant son ajout) n’est pas comparée ; une valeur non renseignée par l’étudiant est un écart.
- **Écart** : critère non conforme (« Écart avec le PV — Moyenne : 14/20 (PV : 12,5/20) ; … », affiché sur la fiche du dossier) → la demande passe dans « Demandes irrecevables ». Elle peut être corrigée (« Modifier les informations ») ou dérogée.
- **Pas de contrôle** : étudiant sans matricule, étudiant venant de la Terminale (nouveau bachelier, absent des PV universitaires), matricule absent des PV de la campagne (ou aucun PV importé) : les critères s’appliquent aux valeurs saisies.

**Rang du PV → catégorie C2** (« Rangs et places réservées » du paramétrage général, « Rang par filière », N premiers) : dans la liste provisoire de réadmission, les N candidats recevables les mieux classés au PV de chaque groupe (filière et niveau précédent de la demande, ou filière seule selon le paramétrage) passent en C2, après C1 (écoles sur concours) ; un premier du PV qui n’a pas fait de demande laisse sa place au suivant. Ordre en C2 : boursiers d’abord si la priorité est retenue, rang du PV croissant, puis moyenne. Les autres candidats (au-delà des N premiers, ou sans ligne au PV) restent en C6. Le rang est affiché dans la colonne « Mérite » (« Rang 3 au PV ») et dans l’export (« C2 · Mérite par filière (rang 3 au PV) ») ; `ClassementProvisoire::retenusC2`. Le % d’UE validées ne sert pas encore au classement.

## Campagne sans PV

Une campagne sans liste de PV rattachée n’a ni validation ni rejet automatique de ses demandes (elles restent dans « Toutes les demandes », voir `docs/cycle-dossier-hebergement.md`) ; le classement reprend dès qu’une liste lui est rattachée. Retirer la dernière liste d’une campagne suspend de nouveau le classement automatique.

## Droits

Module `hebergement.proces_verbaux` (migrations `2026_11_30_000003` et `2026_11_30_000007` pour l’export, accordés au rôle 1) :

| Route | Permission |
| --- | --- |
| `admin.hebergement.proces_verbaux.index` | `hebergement.proces_verbaux.view` |
| `.modele`, `.import` | `hebergement.proces_verbaux.import` |
| `.export` (Excel, PDF) | `hebergement.proces_verbaux.export` |
| `.destroy` (une ligne), `.destroy_import` (une liste de l’historique) | `hebergement.proces_verbaux.delete` |

Tests : `tests/Feature/ProcesVerbauxPageTest.php`, `tests/Feature/ConcordanceProcesVerbalTest.php` (concordance des demandes).
