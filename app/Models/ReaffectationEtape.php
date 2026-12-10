<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Étape de l'historique d'une réaffectation ou d'une permutation (dépôt, accord, décision, exécution). */
class ReaffectationEtape extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'reaffectation_etapes';

    protected $guarded = [];

    protected $casts = ['created_at' => 'datetime'];
}
