<?php

namespace App\Models\Concerns;

use App\Services\AccesCitesAdministrateur;
use Illuminate\Database\Eloquent\Builder;

trait LimiteAuxCitesAutorisees
{
    protected static function bootLimiteAuxCitesAutorisees(): void
    {
        static::addGlobalScope('acces_cites_administrateur', function (Builder $query): void {
            $acces = app(AccesCitesAdministrateur::class);
            if ($cites = $acces->cites()) {
                $acces->filtrer($query, $cites);
            }
        });
    }
}
