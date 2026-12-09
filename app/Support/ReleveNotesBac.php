<?php

namespace App\Support;

use App\Models\Document;

/**
 * Relevé de notes du bac : pièce jointe exigée à l'étape « Documents » du formulaire public de demande quand le niveau
 * précédent est la Terminale (nouveau bachelier), quels que soient les documents de la campagne ; jamais demandée sinon.
 * C'est un document du référentiel (`document`, slug `releve-notes-bac`, créé par la migration
 * 2026_12_09_000002) : son nom et ses formats se modifient dans le paramétrage des documents, et un document désactivé
 * ou supprimé n'est plus exigé. La pièce est enregistrée comme les autres pièces de la demande (`documents_etudiants`).
 */
final class ReleveNotesBac
{
    public const SLUG = 'releve-notes-bac';

    public const NOM = 'Relevé de notes du bac';

    /** Formats acceptés par le stockage des pièces (`DocumentEtudiantRepository::EXTENSIONS`). */
    private const FORMATS = ['pdf', 'jpg', 'jpeg', 'png'];

    /** Document du référentiel, s'il existe et est actif. */
    public static function document(): ?Document
    {
        $document = Document::query()->where('slug', self::SLUG)->first();
        if (! $document || ($document->statut ?? true) === false || filled($document->deleted_at ?? null)) {
            return null;
        }

        return $document;
    }

    /** Formats déclarés sur le document, limités à PDF/JPG/PNG (tous à défaut). */
    public static function formats(Document $document): array
    {
        $formats = collect(preg_split('/[\s,;|]+/', (string) $document->format_accepte))
            ->map(fn ($format) => strtolower(ltrim($format, '.')))
            ->intersect(self::FORMATS)
            ->values()
            ->all();

        return $formats ?: self::FORMATS;
    }
}
