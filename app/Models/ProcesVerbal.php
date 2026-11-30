<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/** Ligne d'un procès-verbal de délibération importé (un étudiant, une année académique, une campagne). */
class ProcesVerbal extends Model
{
    protected $table = 'proces_verbaux';

    protected $primaryKey = 'id_proces_verbal';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $guarded = [];

    protected $casts = [
        'rang' => 'integer',
        'moyenne' => 'float',
        'pourcentage_ue' => 'float',
        'credits_valides' => 'integer',
    ];

    protected static function boot()
    {
        parent::boot();

        static::creating(function (ProcesVerbal $pv) {
            if (empty($pv->id_proces_verbal)) {
                $pv->id_proces_verbal = (string) Str::uuid();
            }
        });
    }

    /** Liste importée d'origine. */
    public function import(): BelongsTo
    {
        return $this->belongsTo(ProcesVerbalImport::class, 'import_id', 'id_import');
    }
}
