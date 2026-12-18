<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * Lien temporaire de demande par dérogation (`DemandeParDerogation`) pour un ou plusieurs étudiants (`beneficiaires`,
 * désignés par matricule ou numéro de table, une demande chacun), valable jusqu'à `expire_at`, révocable. Seule
 * l'empreinte SHA-256 du jeton est conservée (`jeton`).
 */
class LienDemandeDerogation extends Model
{
    protected $table = 'liens_demande_derogation';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $guarded = [];

    protected $casts = [
        'expire_at' => 'datetime',
        'utilise_at' => 'datetime',
        'revoque_at' => 'datetime',
        'envois' => 'array',
    ];

    protected static function boot()
    {
        parent::boot();
        static::creating(function (self $lien) {
            $lien->id ??= (string) Str::uuid();
        });
    }

    public static function empreinte(string $jeton): string
    {
        return hash('sha256', $jeton);
    }

    /** `en_attente`, `utilise`, `revoque` ou `expire`. */
    public function statut(): string
    {
        return match (true) {
            $this->utilise_at !== null => 'utilise',
            $this->revoque_at !== null => 'revoque',
            $this->expire_at->isPast() => 'expire',
            default => 'en_attente',
        };
    }

    public function campagne()
    {
        return $this->belongsTo(Campagne::class, 'campagne_id', 'id_campagne');
    }

    public function etudiant()
    {
        return $this->belongsTo(Etudiant::class, 'etudiant_id', 'id_etudiant');
    }

    /** Étudiants autorisés (matricule ou numéro de table) ; le lien est utilisé quand tous ont déposé. */
    public function beneficiaires()
    {
        return $this->hasMany(BeneficiaireLienDerogation::class, 'lien_id');
    }
}
