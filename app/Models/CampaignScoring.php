<?php
namespace App\Models;

use App\Models\Concerns\LimiteAuxCitesAutorisees;
use Illuminate\Database\Eloquent\Model;
class CampaignScoring extends Model {
    use LimiteAuxCitesAutorisees;
    protected $guarded=[];
    protected $casts=['weights'=>'array','points'=>'array','distance_thresholds'=>'array','criteria'=>'array','minimum_score'=>'float','pmr_first'=>'boolean','active'=>'boolean'];
}
