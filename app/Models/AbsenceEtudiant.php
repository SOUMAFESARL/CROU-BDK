<?php

namespace App\Models;

use App\Models\Concerns\LimiteAuxCitesAutorisees;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

/**
 * Demande d'autorisation d'absence hors de Bondoukou d'un résident (docs/notes/absences-etudiants.md).
 * Toute modification passe par App\Http\Services\AbsenceService.
 */
class AbsenceEtudiant extends Model
{
    use LimiteAuxCitesAutorisees;
    use SoftDeletes;

    /** Deux semaines au plus : décision du gestionnaire de cité. */
    public const COURTE = 'courte';

    /** Plus de deux semaines : décision du chef de service Accueil et Logement. */
    public const LONGUE = 'longue';

    /** Durée maximale d'une absence courte, en jours. */
    public const JOURS_COURTE = 14;

    public const TYPES = [
        self::COURTE => 'Moins de 2 semaines',
        self::LONGUE => 'Plus de 2 semaines',
    ];

    /** Fonction du responsable qui décide, selon le type d'absence. */
    public const DECIDEURS = [
        self::COURTE => 'Gestionnaire de cité',
        self::LONGUE => 'Chef de service Accueil et Logement',
    ];

    public const EN_ATTENTE = 'en_attente';

    public const ACCORDEE = 'accordee';

    public const REJETEE = 'rejetee';

    public const ANNULEE = 'annulee';

    public const STATUTS = [
        self::EN_ATTENTE => 'En attente',
        self::ACCORDEE => 'Accordée',
        self::REJETEE => 'Rejetée',
        self::ANNULEE => 'Annulée',
    ];

    protected $table = 'absences_etudiants';

    protected $primaryKey = 'id_absence';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $guarded = [];

    protected $hidden = ['signature'];

    protected $casts = [
        'date_depart' => 'datetime',
        'date_retour' => 'datetime',
        'decide_at' => 'datetime',
    ];

    protected static function boot()
    {
        parent::boot();

        static::creating(function (self $absence) {
            if (empty($absence->id_absence)) {
                $absence->id_absence = (string) Str::uuid();
            }
            if (empty($absence->numero)) {
                do {
                    $numero = sprintf('ABS-%s-%05d', date('Y'), random_int(0, 99999));
                } while (self::withTrashed()->where('numero', $numero)->exists());
                $absence->numero = $numero;
            }
        });
    }

    /** Type qui correspond aux dates : celui choisi par l'étudiant doit être le même (deux semaines pile : courte). */
    public static function typePour(CarbonInterface $depart, CarbonInterface $retour): string
    {
        return $retour->lessThanOrEqualTo($depart->copy()->addDays(self::JOURS_COURTE)) ? self::COURTE : self::LONGUE;
    }

    /** Durée en jours et heures (« 3 jours et 5 h »). */
    public function duree(): string
    {
        $minutes = (int) $this->date_depart->diffInMinutes($this->date_retour, true);
        $jours = intdiv($minutes, 1440);
        $heures = intdiv($minutes % 1440, 60);

        return collect([
            $jours ? $jours.' jour'.($jours > 1 ? 's' : '') : null,
            $heures ? $heures.' h' : null,
        ])->filter()->implode(' et ') ?: ($minutes % 60).' min';
    }

    public function etudiant(): BelongsTo
    {
        return $this->belongsTo(Etudiant::class, 'etudiant_id', 'id_etudiant')->withTrashed();
    }

    public function chambre(): BelongsTo
    {
        return $this->belongsTo(Chambre::class, 'chambre_id', 'id_chambre');
    }

    /** Séjour de l'étudiant au moment de la demande. */
    public function assignation(): BelongsTo
    {
        return $this->belongsTo(AssignationChambre::class, 'assignation_id', 'id_assignation');
    }

    /** Numéro du lit occupé, null si le séjour a depuis changé de chambre. */
    public function numeroLit(): ?int
    {
        $lit = $this->assignation?->lit;

        return $lit && (string) $lit->chambre_id === (string) $this->chambre_id ? (int) $lit->numero : null;
    }

    public function cite(): BelongsTo
    {
        return $this->belongsTo(Cite::class, 'cite_id', 'id_cite');
    }
}
