<?php

namespace App\Support;

use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Export .csv lisible tel quel dans Excel (poste en français) :
 * - BOM UTF-8 en tête de fichier, sinon Excel lit le fichier en Windows-1252 (« RÃ©sident » au lieu de « Résident ») ;
 * - séparateur « ; », séparateur de liste d'Excel en français (avec « , » tout tient dans la première colonne) ;
 * - montants avec une virgule décimale (« 15000,50 »), reconnus comme des nombres ;
 * - texte qui commence comme une formule (=, +, -, @) précédé d'une apostrophe : le tableur ne l'exécute pas.
 */
class CsvExport
{
    public const SEPARATEUR = ';';

    /**
     * @param  list<string>  $entetes
     * @param  iterable<array<int, scalar|null>>  $lignes
     */
    public static function download(string $nomFichier, array $entetes, iterable $lignes): StreamedResponse
    {
        return response()->streamDownload(function () use ($entetes, $lignes) {
            $flux = fopen('php://output', 'w');
            fwrite($flux, "\xEF\xBB\xBF");
            fputcsv($flux, $entetes, self::SEPARATEUR, escape: '');
            foreach ($lignes as $ligne) {
                fputcsv($flux, array_map(self::cellule(...), array_values($ligne)), self::SEPARATEUR, escape: '');
            }
            fclose($flux);
        }, $nomFichier, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /** Montant écrit avec une virgule décimale, sans séparateur de milliers (« 15000 », « 15000,5 »). */
    public static function montant(float|int|string|null $valeur): string
    {
        if ($valeur === null || $valeur === '') {
            return '';
        }
        $nombre = (float) $valeur;

        return floor($nombre) == $nombre
            ? number_format($nombre, 0, ',', '')
            : rtrim(rtrim(number_format($nombre, 2, ',', ''), '0'), ',');
    }

    private static function cellule(mixed $valeur): mixed
    {
        // Nombres (y compris « -1500,5 » écrit par montant()) et tiret « - » des valeurs absentes : laissés tels quels.
        if (! is_string($valeur) || $valeur === '-' || preg_match('/^-?\d+([.,]\d+)?$/', $valeur)) {
            return $valeur;
        }

        return preg_match('/^[=+\-@\t\r]/', $valeur) ? "'".$valeur : $valeur;
    }
}
