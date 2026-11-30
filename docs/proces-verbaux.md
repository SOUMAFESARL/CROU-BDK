# Procès-verbaux de délibération

Page **Gestion hébergement › Procès-verbaux** (`/admin/gestion-hebergement/proces-verbaux`, route `admin.hebergement.proces_verbaux.index`, page React `Admin/Hebergement/ProcesVerbaux/Index`).

Chaque import est une **liste** (un procès-verbal) rattachée à une **campagne** et nommée par un **titre**. Toutes les listes sont regroupées dans la **liste globale** ; l’**historique** des imports permet de retirer une liste importée avec toutes ses lignes.

## Import d’une liste

Bouton **Importer une liste** : un seul écran (`resources/js/components/proces-verbaux/import-dialog.tsx`) avec

- **Titre de la liste** (obligatoire, 150 caractères max.) ;
- **Campagne concernée** (obligatoire, campagne non supprimée) ;
- le **modèle Excel** à télécharger (`…/proces-verbaux/modele`) ;
- le **fichier** `.xlsx` ou `.csv` (séparateur `;` ou `,`), 10 Mo et 10 000 lignes au maximum.

Colonnes du modèle (en-têtes à conserver) :

| Colonne | Obligatoire | Règle |
| --- | --- | --- |
| Matricule | oui | 50 caractères max., espaces retirés, en majuscules |
| Nom étudiant | oui | 100 caractères max. |
| Prénoms étudiant | oui | 150 caractères max. |
| Filière | oui | texte libre (150 caractères max.) |
| Niveau | oui | texte libre (100 caractères max.) |
| Rang | non | entier ≥ 1 ; « 1er », « 3e », « 2 ex » acceptés |
| Moyenne | oui | entre 0 et 20, virgule ou point |
| % d’UE validées | oui | entre 0 et 100 ; « 85 », « 85 % » ou cellule Excel au format pourcentage (0,85) |
| Année | oui | année académique `2025-2026` (`2025/2026` accepté, années consécutives) |

En-têtes alternatifs acceptés : `nom`, `prenoms`, `annee_academique`, `pourcentage_ue`, `classement`, etc. (`App\Http\Services\ProcesVerbaux\ImportProcesVerbaux::ALIAS`).

Règles :

- Un étudiant ne figure qu’**une fois par campagne et par année** : une ligne dont le matricule figure déjà (plus haut dans le fichier, ou dans une autre liste de la campagne) est refusée. Pour remplacer une liste, la retirer de l’historique puis la réimporter.
- Les lignes invalides ou en double sont listées dans une fenêtre (« Ligne N : … ») sans bloquer les autres.
- Aucune ligne valide : la liste n’est pas créée.
- Une colonne du modèle absente bloque tout l’import.

Deux indicateurs cliquables (campagne affichée) servent de sélecteur de vue : **Étudiants** (liste globale) et **Listes importées** (historique).

## Liste globale (indicateur « Étudiants »)

Lignes de toutes les listes importées. Filtres : campagne (par défaut la plus récente ayant des listes, ou « Toutes les campagnes »), liste importée, filière, niveau, recherche (matricule, nom, prénoms). Tri : filière, niveau, rang, nom. Une ligne peut être supprimée individuellement.

## Historique (indicateur « Listes importées »)

Listes importées de la campagne affichée, la plus récente d’abord : titre, fichier d’origine, campagne, nombre d’étudiants, date et auteur de l’import. Actions : **Voir les lignes** (liste globale filtrée sur la liste) et **Retirer la liste** (supprime la liste et toutes ses lignes, après confirmation).

## Données

Migration `2026_11_30_000002` :

- `proces_verbaux_imports` (modèle `App\Models\ProcesVerbalImport`) : `id_import` (UUID), `titre`, `campagne_id`, `fichier`, `importe_par`, horodatage ;
- `proces_verbaux` (modèle `App\Models\ProcesVerbal`) : `id_proces_verbal` (UUID), `import_id`, `campagne_id`, `matricule`, `nom`, `prenoms`, `filiere`, `niveau`, `rang`, `moyenne`, `pourcentage_ue`, `annee`, horodatage ; unicité `(campagne_id, matricule, annee)`.

Les procès-verbaux ne sont pas encore reliés au classement des demandes (critères « % de crédits », « moyenne du PV », « rang du PV » de `CriteresCampagne`) : le rapprochement se fera par la campagne et le matricule.

## Droits

Module `hebergement.proces_verbaux` (migration `2026_11_30_000003`, accordé au rôle 1) :

| Route | Permission |
| --- | --- |
| `admin.hebergement.proces_verbaux.index` | `hebergement.proces_verbaux.view` |
| `.modele`, `.import` | `hebergement.proces_verbaux.import` |
| `.destroy` (une ligne), `.destroy_import` (une liste de l’historique) | `hebergement.proces_verbaux.delete` |

Tests : `tests/Feature/ProcesVerbauxPageTest.php`.
