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

    /**
     * Toutes les cités autorisées du compte, sans tenir compte de la cité choisie dans la barre du haut : historique
     * complet d'un étudiant (dossier, caution), qui a pu changer de cité.
     */
    public function scopeToutesCitesAutorisees(Builder $query): Builder
    {
        $acces = app(AccesCitesAdministrateur::class);
        $cites = $acces->citesAutorisees();

        return $query->withoutGlobalScope('acces_cites_administrateur')->when($cites !== [], fn (Builder $q) => $q
            ->whereIn($this->getQualifiedKeyName(), $acces->requete($this->getTable(), $cites)->select($this->getTable().'.'.$this->getKeyName())));
    }
}
