<?php

namespace App\Support;

/**
 * Type de baccalauréat d'un nouveau bachelier (niveau précédent = Terminale) : il fixe le barème de la note au bac,
 * sur 400 pour l'enseignement général et sur 480 pour l'enseignement technique. La note est enregistrée sur 20
 * (`demande.moyenne`, comme les moyennes) et restituée sur le barème de son type. Une demande antérieure à ce choix
 * (`demande.type_bac` vide) est lue comme un bac de l'enseignement général (note saisie sur 400).
 */
final class TypeBac
{
    public const GENERAL = 'general';

    public const TECHNIQUE = 'technique';

    /** Barème de la note au bac par type. */
    public const BAREMES = [self::GENERAL => 400, self::TECHNIQUE => 480];

    public const LIBELLES = [self::GENERAL => 'Enseignement général', self::TECHNIQUE => 'Enseignement technique'];

    /** Types acceptés. */
    public static function valeurs(): array
    {
        return array_keys(self::BAREMES);
    }

    /** Type connu, sinon enseignement général (demandes antérieures au choix du type). */
    public static function normaliser(?string $type): string
    {
        return array_key_exists((string) $type, self::BAREMES) ? (string) $type : self::GENERAL;
    }

    /** Barème de la note au bac du type (400 par défaut). */
    public static function bareme(?string $type): int
    {
        return self::BAREMES[self::normaliser($type)];
    }

    public static function libelle(?string $type): string
    {
        return self::LIBELLES[self::normaliser($type)];
    }

    /** Note au bac saisie sur le barème du type → note sur 20 enregistrée. */
    public static function versVingt(float $note, ?string $type): float
    {
        return round($note * 20 / self::bareme($type), 2);
    }

    /** Note enregistrée sur 20 → note au bac sur le barème du type. */
    public static function depuisVingt(float $moyenne, ?string $type): float
    {
        return round($moyenne * self::bareme($type) / 20, 2);
    }
}
