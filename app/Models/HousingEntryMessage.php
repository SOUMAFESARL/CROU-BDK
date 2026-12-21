<?php
namespace App\Models;

use App\Models\Concerns\LimiteAuxCitesAutorisees;
use Illuminate\Database\Eloquent\Model;
class HousingEntryMessage extends Model {
    use LimiteAuxCitesAutorisees;
    protected $guarded=[];
    protected $casts=['details'=>'array','sent_at'=>'datetime','read_at'=>'datetime'];
}
