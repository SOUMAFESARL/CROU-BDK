<?php

namespace App\Models;

use App\Models\Concerns\LimiteAuxCitesAutorisees;

use Illuminate\Database\Eloquent\Model;

class Lit extends Model
{
    use LimiteAuxCitesAutorisees;
    protected $table = 'lits';
    protected $guarded = [];

    public function chambre()
    {
        return $this->belongsTo(Chambre::class, 'chambre_id', 'id_chambre');
    }

    public function assignations()
    {
        return $this->hasMany(AssignationChambre::class, 'lit_id');
    }
}
