<?php
namespace App\Models;

use App\Models\Concerns\LimiteAuxCitesAutorisees;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
class DepartureSettlement extends Model {
    use LimiteAuxCitesAutorisees;
    protected $primaryKey='id_decompte'; public $incrementing=false; protected $keyType='string'; protected $guarded=[];
    protected $casts=['retenues_degradations'=>'array','total_degradations'=>'decimal:2','retenues_loyers'=>'array','total_loyers'=>'decimal:2','total_retenues'=>'decimal:2','impute_caution'=>'decimal:2','caution_disponible'=>'decimal:2','caution_a_restituer'=>'decimal:2','caution_restituee'=>'decimal:2','solde_debiteur'=>'decimal:2','date_restitution'=>'datetime'];
    protected static function booted():void{static::creating(fn($m)=>$m->id_decompte??=(string)Str::uuid());}
}
