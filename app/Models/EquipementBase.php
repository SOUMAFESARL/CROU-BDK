<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * Équipement de base proposé dans le formulaire des types de chambre (onglet « Équipements de base » de la page
 * « Types de chambre »), rangé ou non dans une catégorie (`CategorieEquipementBase`, facultative). Un type de chambre enregistre les libellés
 * cochés (`type_chambre.equipement`, JSON `{"Chaise":"Chaise", …}`), pas l'identifiant de l'équipement.
 */
class EquipementBase extends Model
{
    protected $table = 'equipements_base';

    protected $primaryKey = 'id_equipement_base';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $guarded = [];

    protected static function boot()
    {
        parent::boot();

        static::creating(function (self $equipement) {
            $equipement->id_equipement_base = $equipement->id_equipement_base ?: (string) Str::uuid();
        });
        static::saving(function (self $equipement) {
            $equipement->libelle = self::nettoyer((string) $equipement->libelle);
            $equipement->cle = self::cle($equipement->libelle);
        });
    }

    public function categorie(): BelongsTo
    {
        return $this->belongsTo(CategorieEquipementBase::class, 'categorie_id', 'id_categorie');
    }

    /** Espaces superflus retirés. */
    public static function nettoyer(string $libelle): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $libelle));
    }

    /** Clé de comparaison : sans casse, accents, apostrophes ni tirets (« Climatiseur » = « climatiseur »). */
    public static function cle(string $libelle): string
    {
        $texte = mb_strtolower(Str::ascii(str_replace(['’', "'", '-'], ' ', self::nettoyer($libelle))));

        return trim((string) preg_replace('/\s+/', ' ', $texte));
    }

    /** Libellés cochés d'un type de chambre (JSON `{"Chaise":"Chaise", …}` : seules les clés cochées comptent). */
    public static function coches(?string $json): array
    {
        return array_values(array_map('strval', array_keys(array_filter((array) (json_decode((string) $json, true) ?: [])))));
    }
}
