<?php
namespace App\Models;

use App\Models\Concerns\LimiteAuxCitesAutorisees;

use Illuminate\Database\Eloquent\Model;

class AdmissionDerogation extends Model
{
    use LimiteAuxCitesAutorisees;
    public $incrementing = false;
    protected $keyType = 'string';
    protected $guarded = [];
    protected $casts = ['eligibility' => 'array', 'decided_at' => 'datetime'];
}
