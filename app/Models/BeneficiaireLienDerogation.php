<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * Étudiant autorisé par un lien de demande par dérogation (`LienDemandeDerogation`), désigné par son matricule ou son
 * numéro de table (`identifiant`, en majuscules et sans espace). Chaque numéro ne sert qu'une fois (`utilise_at`).
 */
class BeneficiaireLienDerogation extends Model
{
    protected $table = 'liens_demande_derogation_beneficiaires';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $guarded = [];

    protected $casts = [
        'utilise_at' => 'datetime',
    ];

    protected static function boot()
    {
        parent::boot();
        static::creating(function (self $beneficiaire) {
            $beneficiaire->id ??= (string) Str::uuid();
        });
    }

    public function lien()
    {
        return $this->belongsTo(LienDemandeDerogation::class, 'lien_id');
    }

    public function etudiant()
    {
        return $this->belongsTo(Etudiant::class, 'etudiant_id', 'id_etudiant');
    }
}
