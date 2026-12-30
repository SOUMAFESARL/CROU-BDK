<?php
namespace App\Models;

use App\Models\Concerns\LimiteAuxCitesAutorisees;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
class DepartureRequest extends Model {
    use LimiteAuxCitesAutorisees;
    protected $primaryKey='id_demande_sortie'; public $incrementing=false; protected $keyType='string'; protected $guarded=[];
    protected $casts=['date_demande'=>'date','date_sortie_prevue'=>'date','date_decision'=>'datetime'];
    protected static function booted():void{static::creating(fn($m)=>$m->id_demande_sortie??=(string)Str::uuid());}

    public function etudiant(){return $this->belongsTo(Etudiant::class,'etudiant_id','id_etudiant');}
    public function assignation(){return $this->belongsTo(AssignationChambre::class,'assignation_id','id_assignation');}
    public function chambre(){return $this->belongsTo(Chambre::class,'chambre_id','id_chambre');}
    public function settlement(){return $this->hasOne(DepartureSettlement::class,'demande_sortie_id','id_demande_sortie');}

    /**
     * Le remboursement de la caution attend-il une demande de l'étudiant ? Oui si la sortie vient de la clôture d'une
     * campagne (`campagne_cloturee_id`) : sans demande, la caution est conservée pour sa réadmission. Non si l'étudiant
     * ou l'administration a demandé la sortie, ou si elle résulte d'une expulsion : le dossier s'ouvre automatiquement.
     */
    public function remboursementSurDemande(): bool
    {
        return $this->campagne_cloturee_id !== null && $this->sanction_id === null;
    }

    /**
     * Motif de sortie saisi librement (ou choisi parmi les propositions) : un libellé ou un code proposé est ramené
     * à son code (statistiques des départs), sinon le texte saisi est conservé tel quel.
     *
     * @param  array<string, string>  $motifs  propositions code => libellé
     */
    public static function motifSaisi(string $saisie, array $motifs): string
    {
        $texte = trim((string) preg_replace('/\s+/u', ' ', $saisie));
        $cle = fn (string $valeur) => mb_strtolower(Str::ascii(str_replace(['’', "'", '-'], ' ', $valeur)));

        foreach ($motifs as $code => $libelle) {
            if ($texte === $code || $cle($texte) === $cle($libelle)) {
                return $code;
            }
        }

        return $texte;
    }
}
