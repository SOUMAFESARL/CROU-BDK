<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/**
 * Catégorie d'équipements de base (Mobilier, Sanitaires…), enregistrée dans l'onglet « Équipements de base » de la
 * page « Types de chambre » ; elle regroupe les cases du formulaire des types de chambre.
 */
class CategorieEquipementBase extends Model
{
    protected $table = 'categories_equipement_base';

    protected $primaryKey = 'id_categorie';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $guarded = [];

    protected static function boot()
    {
        parent::boot();

        static::creating(function (self $categorie) {
            $categorie->id_categorie = $categorie->id_categorie ?: (string) Str::uuid();
        });
        static::saving(function (self $categorie) {
            $categorie->libelle = EquipementBase::nettoyer((string) $categorie->libelle);
            $categorie->cle = EquipementBase::cle($categorie->libelle);
        });
    }

    public function equipements(): HasMany
    {
        return $this->hasMany(EquipementBase::class, 'categorie_id', 'id_categorie');
    }
}
