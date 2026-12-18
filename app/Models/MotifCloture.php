<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

/**
 * Motif de clôture proposé dans « Libérer chambre » (paramètres de clôture).
 * Les demandes de sortie enregistrent le libellé du motif (ou un code historique de `CODES`), pas son identifiant :
 * modifier ou supprimer un motif ne change pas les demandes déjà enregistrées.
 * La suppression est douce et exige un motif (`supprimer`).
 */
class MotifCloture extends Model
{
    use SoftDeletes;

    protected $table = 'motifs_cloture';

    protected $primaryKey = 'id_motif';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $guarded = [];

    /** Codes historiques des demandes de sortie et leur libellé (motifs proposés avant le paramétrage). */
    public const CODES = [
        'fin_etudes' => 'Fin d’études',
        'demenagement' => 'Déménagement',
        'stage' => 'Stage professionnel',
        'raison_personnelle' => 'Raison personnelle',
        'autre' => 'Autre',
    ];

    protected static function boot()
    {
        parent::boot();

        static::creating(function (self $motif) {
            $motif->id_motif = $motif->id_motif ?: (string) Str::uuid();
        });
        static::saving(function (self $motif) {
            $motif->libelle = self::nettoyer((string) $motif->libelle);
            $motif->cle = self::cle($motif->libelle);
        });
    }

    /** Espaces superflus retirés. */
    public static function nettoyer(string $libelle): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $libelle));
    }

    /** Clé de comparaison : sans casse, accents, apostrophes ni tirets (« Fin d'études » = « fin d’etudes »). */
    public static function cle(string $libelle): string
    {
        $texte = mb_strtolower(Str::ascii(str_replace(['’', "'", '-'], ' ', self::nettoyer($libelle))));

        return trim((string) preg_replace('/\s+/', ' ', $texte));
    }

    /** Libellé d'un motif enregistré sur une demande (code historique ou texte saisi). */
    public static function libelleDe(?string $motif): ?string
    {
        if ($motif === null || trim($motif) === '') {
            return null;
        }

        return self::CODES[$motif] ?? ucfirst(str_replace('_', ' ', $motif));
    }

    /**
     * Suppression douce avec l'auteur et le motif ; la clé est vidée pour qu'un motif du même libellé
     * puisse être recréé (mise à jour directe : `saving` recalculerait la clé).
     */
    public function supprimer(string $motif, ?string $auteur = null): void
    {
        static::withoutTrashed()->whereKey($this->getKey())->update([
            'cle' => null,
            'supprime_par' => $auteur,
            'motif_suppression' => trim($motif),
            'deleted_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * Ajoute à la liste un motif saisi dans « Libérer chambre » s'il n'y figure pas encore
     * (un code historique est ramené à son libellé).
     */
    public static function retenir(string $saisie, ?string $auteur = null): ?self
    {
        $libelle = self::nettoyer(self::CODES[self::nettoyer($saisie)] ?? $saisie);
        if ($libelle === '') {
            return null;
        }

        return static::firstOrCreate(['cle' => self::cle($libelle)], [
            'libelle' => $libelle,
            'created_by' => $auteur,
        ]);
    }
}
