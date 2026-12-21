<?php
namespace App\Models;

use App\Models\Concerns\LimiteAuxCitesAutorisees;
use Illuminate\Database\Eloquent\Model;
class DossierTransition extends Model {
    use LimiteAuxCitesAutorisees;
    public $timestamps=false;
    protected $guarded=[];
    protected $casts=['details'=>'array','created_at'=>'datetime'];
}
