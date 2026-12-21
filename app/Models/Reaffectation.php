<?php

namespace App\Models;

use App\Models\Concerns\LimiteAuxCitesAutorisees;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/**
 * Réaffectation d'un résident dans une nouvelle chambre, ou permutation de chambre entre deux résidents
 * (docs/notes/reaffectations.md). Toute modification passe par App\Http\Services\ReaffectationService.
 */
class Reaffectation extends Model
{
    use LimiteAuxCitesAutorisees;
    public const REAFFECTATION = 'reaffectation';

    public const PERMUTATION = 'permutation';

    public const TYPES = [
        self::REAFFECTATION => 'Réaffectation',
        self::PERMUTATION => 'Permutation',
    ];

    /** Quand l'étudiant souhaite changer de chambre. */
    public const PRISES_EN_CHARGE = [
        'immediate' => 'Dans l’immédiat',
        'date' => 'À une date précise',
    ];

    public const MOTIFS = [
        'sante' => 'Raison de santé',
        'conflit' => 'Conflit entre colocataires',
        'autre' => 'Autre motif',
    ];

    /** Permutation demandée par un étudiant : le second étudiant doit d'abord donner son accord. */
    public const ATTENTE_ACCORD = 'attente_accord';

    public const EN_ATTENTE = 'en_attente';

    public const VALIDEE = 'validee';

    public const REJETEE = 'rejetee';

    /** Permutation refusée par le second étudiant. */
    public const REFUS_TIERS = 'refus_tiers';

    public const ANNULEE = 'annulee';

    public const STATUTS = [
        self::ATTENTE_ACCORD => 'Accord de l’autre étudiant attendu',
        self::EN_ATTENTE => 'En attente de traitement',
        self::VALIDEE => 'Acceptée',
        self::REJETEE => 'Rejetée',
        self::REFUS_TIERS => 'Refusée par l’autre étudiant',
        self::ANNULEE => 'Annulée',
    ];

    /** Demandes encore ouvertes : bloquent une nouvelle demande des étudiants concernés. */
    public const OUVERTS = [self::ATTENTE_ACCORD, self::EN_ATTENTE];

    protected $table = 'reaffectations';

    protected $primaryKey = 'id_reaffectation';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $guarded = [];

    protected $casts = [
        'traite_at' => 'datetime',
        'execute_at' => 'datetime',
        'reponse_tiers_at' => 'datetime',
        'date_souhaitee' => 'date',
    ];

    protected static function boot()
    {
        parent::boot();

        static::creating(function (self $reaffectation) {
            if (empty($reaffectation->id_reaffectation)) {
                $reaffectation->id_reaffectation = (string) Str::uuid();
            }
            if (empty($reaffectation->numero)) {
                do {
                    $numero = sprintf('REA-%s-%05d', date('Y'), random_int(0, 99999));
                } while (self::query()->where('numero', $numero)->exists());
                $reaffectation->numero = $numero;
            }
        });
    }

    /** Demandes ouvertes qui concernent l'étudiant, comme demandeur ou comme second étudiant d'une permutation. */
    public function scopeOuvertesPour(Builder $query, string $etudiantId): Builder
    {
        return $query->whereIn('statut', self::OUVERTS)
            ->where(fn ($q) => $q->where('etudiant_id', $etudiantId)->orWhere('etudiant_tiers_id', $etudiantId));
    }

    public function etudiant(): BelongsTo
    {
        return $this->belongsTo(Etudiant::class, 'etudiant_id', 'id_etudiant');
    }

    public function tiers(): BelongsTo
    {
        return $this->belongsTo(Etudiant::class, 'etudiant_tiers_id', 'id_etudiant');
    }

    public function chambreOrigine(): BelongsTo
    {
        return $this->belongsTo(Chambre::class, 'chambre_origine_id', 'id_chambre');
    }

    public function chambreTiers(): BelongsTo
    {
        return $this->belongsTo(Chambre::class, 'chambre_tiers_id', 'id_chambre');
    }

    public function chambreDestination(): BelongsTo
    {
        return $this->belongsTo(Chambre::class, 'chambre_destination_id', 'id_chambre');
    }

    public function citeOrigine(): BelongsTo
    {
        return $this->belongsTo(Cite::class, 'cite_origine_id', 'id_cite');
    }

    public function litOrigine(): BelongsTo
    {
        return $this->belongsTo(Lit::class, 'lit_origine_id');
    }

    public function litDestination(): BelongsTo
    {
        return $this->belongsTo(Lit::class, 'lit_destination_id');
    }

    public function etapes(): HasMany
    {
        return $this->hasMany(ReaffectationEtape::class, 'reaffectation_id', 'id_reaffectation')->orderBy('id');
    }

    public function estOuverte(): bool
    {
        return in_array($this->statut, self::OUVERTS, true);
    }
}
