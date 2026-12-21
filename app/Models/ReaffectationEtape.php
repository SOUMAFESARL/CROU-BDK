<?php

namespace App\Models;

use App\Models\Concerns\LimiteAuxCitesAutorisees;

use Illuminate\Database\Eloquent\Model;

/** Étape de l'historique d'une réaffectation ou d'une permutation (dépôt, accord, décision, exécution). */
class ReaffectationEtape extends Model
{
    use LimiteAuxCitesAutorisees;
    public const UPDATED_AT = null;

    protected $table = 'reaffectation_etapes';

    protected $guarded = [];

    protected $casts = ['created_at' => 'datetime'];
}
