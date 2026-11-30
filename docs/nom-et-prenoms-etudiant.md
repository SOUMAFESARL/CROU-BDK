# Nom et prénoms de l’étudiant

Depuis le 30/11/2026, le nom et les prénoms sont saisis et affichés **séparément**.

## Données

- Colonnes `etudiants.nom` (100) et `etudiants.prenoms` (150), migration `2026_11_30_000001`. Les fiches existantes ont été reprises depuis `name` : **premier mot = nom**, le reste = prénoms (à corriger depuis la fiche pour un nom composé).
- `etudiants.name` est conservé et recomposé automatiquement en « Nom Prénoms » (`Etudiant::synchroniserNomPrenoms`, à l’enregistrement) : l’API mobile, les e-mails, les SMS, les contrats et les reçus continuent de l’utiliser.
- Une fiche créée par l’API mobile (qui n’envoie que `name`) n’a pas de nom séparé : l’affichage découpe `name` (premier mot = nom). Si l’API modifie `name` d’une fiche qui a les colonnes séparées, elles sont redécoupées.
- Lecture : `$etudiant->nomPrenoms()` (`['nom' => …, 'prenoms' => …]`), `$etudiant->nom_affiche`, `$etudiant->prenoms_affiche` ; pour une ligne SQL, `App\Support\NomEtudiant::deLigne($ligne)`.

## Saisie

| Formulaire | Champs |
| --- | --- |
| Demande d’hébergement (`/register`, `DemandeHebergementRequest`) | `nom`, `prenoms` obligatoires (`name` recomposé pour `EtudiantRequest`) |
| Admission directe (`admin.etudiant.admission_directe.store`) | `nom`, `prenoms` obligatoires |
| Import des résidents (modèle Excel) | colonnes `nom` et `prenoms` ; l’ancienne colonne unique `nom_prenoms` reste acceptée (premier mot = nom) |
| Modifier l’étudiant (`EtudiantEditionService`) | `nom`, `prenoms` obligatoires |

La demande de réadmission ne redemande pas l’identité (compte existant).

## Affichage

Colonnes **Nom** et **Prénoms** (`colonnesNomPrenoms`, `resources/js/components/etudiant/colonnes-nom.tsx`) dans les listes : demandes et listes provisoires/définitives, résultats d’admission, réclamations, résidents, départs et états des lieux, paiements, incidents disciplinaires, maintenance. Lignes Nom / Prénoms dans la fiche du dossier, l’attribution, la fiche de paiement, la fiche de demande (PDF), le profil étudiant et la page publique des résultats. Exports Excel/PDF des listes : colonnes « Nom » et « Prénoms ».
