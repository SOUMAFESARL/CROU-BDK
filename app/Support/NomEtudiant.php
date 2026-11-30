<?php

namespace App\Support;

/**
 * Nom et prénoms d'un étudiant. Ils sont saisis séparément (colonnes `etudiants.nom` et `etudiants.prenoms`) ;
 * la colonne historique `name` garde « NOM Prénoms » pour l'API mobile, les e-mails et les documents.
 * Une fiche sans nom séparé (créée par l'API mobile, ou antérieure à la séparation) est découpée à l'affichage :
 * premier mot = nom, le reste = prénoms.
 */
final class NomEtudiant
{
    /** Espaces superflus retirés. */
    public static function nettoyer(?string $valeur): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', (string) $valeur));
    }

    /** Nom de famille saisi, espaces superflus retirés (la casse saisie est conservée). */
    public static function normaliserNom(?string $nom): string
    {
        return self::nettoyer($nom);
    }

    /** « NOM Prénoms » enregistré dans `name`. */
    public static function composer(?string $nom, ?string $prenoms): string
    {
        return trim(self::nettoyer($nom).' '.self::nettoyer($prenoms));
    }

    /**
     * Découpage d'un nom complet : premier mot = nom, le reste = prénoms.
     *
     * @return array{nom: string, prenoms: string}
     */
    public static function separer(?string $complet): array
    {
        $complet = self::nettoyer($complet);
        if ($complet === '') {
            return ['nom' => '', 'prenoms' => ''];
        }
        $morceaux = explode(' ', $complet, 2);

        return ['nom' => $morceaux[0], 'prenoms' => $morceaux[1] ?? ''];
    }

    /**
     * Nom et prénoms à afficher : colonnes séparées si renseignées, sinon découpage du nom complet.
     *
     * @return array{nom: string, prenoms: string}
     */
    public static function parties(?string $nom, ?string $prenoms, ?string $complet): array
    {
        $nom = self::nettoyer($nom);
        $prenoms = self::nettoyer($prenoms);

        return $nom !== '' || $prenoms !== '' ? ['nom' => $nom, 'prenoms' => $prenoms] : self::separer($complet);
    }

    /**
     * Nom et prénoms d'une ligne de requête (objet ou tableau) portant `nom`, `prenoms` et le nom complet sous `$cleComplet`.
     *
     * @return array{nom: string, prenoms: string}
     */
    public static function deLigne(object|array|null $ligne, string $cleComplet = 'name', string $cleNom = 'nom', string $clePrenoms = 'prenoms'): array
    {
        $ligne = (array) $ligne;

        return self::parties($ligne[$cleNom] ?? null, $ligne[$clePrenoms] ?? null, $ligne[$cleComplet] ?? null);
    }
}
