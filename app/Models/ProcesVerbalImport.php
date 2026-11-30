<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/** Liste de procès-verbal importée (titre, campagnes, fichier) : ses lignes rejoignent la liste globale. */
class ProcesVerbalImport extends Model
{
    protected $table = 'proces_verbaux_imports';

    protected $primaryKey = 'id_import';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $guarded = [];

    protected static function boot()
    {
        parent::boot();

        static::creating(function (ProcesVerbalImport $import) {
            if (empty($import->id_import)) {
                $import->id_import = (string) Str::uuid();
            }
        });
    }

    public function lignes(): HasMany
    {
        return $this->hasMany(ProcesVerbal::class, 'import_id', 'id_import');
    }

    /** Table de liaison liste ↔ campagnes (une liste peut concerner plusieurs campagnes). */
    public const TABLE_CAMPAGNES = 'proces_verbaux_import_campagnes';

    public function campagnes(): BelongsToMany
    {
        return $this->belongsToMany(Campagne::class, self::TABLE_CAMPAGNES, 'import_id', 'campagne_id', 'id_import', 'id_campagne')->withTrashed();
    }

    public function auteur(): BelongsTo
    {
        return $this->belongsTo(User::class, 'importe_par', 'id_user')->withTrashed();
    }
}
