<?php
namespace App\Models;

use App\Models\Concerns\LimiteAuxCitesAutorisees;
use Illuminate\Database\Eloquent\Model;
class StudentContractApproval extends Model {
    use LimiteAuxCitesAutorisees;
    public $incrementing = false;
    protected $keyType = 'string';
    protected $guarded = [];
    protected $casts = ['approved_at'=>'datetime'];
}
