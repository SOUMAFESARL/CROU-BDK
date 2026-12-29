<?php

namespace App\Models;

use App\Models\Concerns\LimiteAuxCitesAutorisees;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * Dossier de remboursement de la caution d'un étudiant qui quitte la cité (une sortie de chambre = un dossier).
 * Le circuit est géré par App\Http\Services\RemboursementCautionService ; les montants viennent du décompte de sortie.
 */
class RemboursementCaution extends Model
{
    use LimiteAuxCitesAutorisees;
    protected $table = 'remboursements_caution';

    protected $primaryKey = 'id_remboursement';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $guarded = [];

    protected $casts = [
        'montant_verse' => 'decimal:2',
        'date_demande' => 'datetime',
        'date_calcul' => 'datetime',
        'date_validation' => 'datetime',
        'date_confirmation' => 'datetime',
        'date_rejet' => 'datetime',
        'date_versement' => 'datetime',
        'historique' => 'array',
    ];

    /** En attente de l'état des lieux de sortie (aucun décompte). */
    public const DEMANDE = 'demande';

    /** Décompte établi : montant calculé, à vérifier par le service. */
    public const A_VERIFIER = 'a_verifier';

    /** Montant validé par le service : l'étudiant doit valider le remboursement depuis son espace. */
    public const A_CONFIRMER = 'a_confirmer';

    /** Validé par le service puis par l'étudiant : versement ordonné. */
    public const VALIDE = 'valide';

    public const VERSE = 'verse';

    public const REJETE = 'rejete';

    /** Retenues égales ou supérieures à la caution : rien à rembourser. */
    public const SANS_OBJET = 'sans_objet';

    /** Étudiant réadmis sans avoir récupéré sa caution : elle est reportée sur le nouveau séjour (CautionResident). */
    public const REPORTE = 'reporte';

    public const STATUTS = [
        self::DEMANDE => 'État des lieux à faire',
        self::A_VERIFIER => 'Montant à valider',
        self::A_CONFIRMER => 'Réponse de l’étudiant attendue',
        self::VALIDE => 'Versement à effectuer',
        self::VERSE => 'Remboursé',
        self::REJETE => 'Demande rejetée',
        self::SANS_OBJET => 'Aucun montant dû',
        self::REPORTE => 'Caution reportée (réadmission)',
    ];

    /** Seul mode de versement : l'administration rembourse la caution en espèces. */
    public const MODE_VERSEMENT = 'especes';

    /** Libellés des modes (valeurs de `paiements.methode_paiement`) : affichage des dossiers antérieurs à la règle « espèces ». */
    public const MODES = [
        'orange_money' => 'Orange Money',
        'mtn_money' => 'MTN Money',
        'moov_money' => 'Moov Money',
        'virement' => 'Virement bancaire',
        'especes' => 'Espèces',
    ];

    public const MODES_MOBILES = ['orange_money', 'mtn_money', 'moov_money'];

    /** Dossiers en cours de traitement (montant calculé, pas encore versé). */
    public const OUVERTS = [self::A_VERIFIER, self::A_CONFIRMER, self::VALIDE];

    protected static function booted(): void
    {
        static::creating(function (self $remboursement) {
            $remboursement->id_remboursement ??= (string) Str::uuid();
            $remboursement->reference ??= self::nouvelleReference();
        });
    }

    /** « RC-2026-4F7K2Q » : unique, lisible au guichet. */
    public static function nouvelleReference(): string
    {
        do {
            $reference = 'RC-'.now()->format('Y').'-'.Str::upper(Str::random(6));
        } while (self::where('reference', $reference)->exists());

        return $reference;
    }

    public function etudiant(): BelongsTo
    {
        return $this->belongsTo(Etudiant::class, 'etudiant_id', 'id_etudiant');
    }

    public function demandeSortie(): BelongsTo
    {
        return $this->belongsTo(DepartureRequest::class, 'demande_sortie_id', 'id_demande_sortie');
    }

    public function decompte(): BelongsTo
    {
        return $this->belongsTo(DepartureSettlement::class, 'decompte_id', 'id_decompte');
    }

    public function paiement(): BelongsTo
    {
        return $this->belongsTo(Paiement::class, 'paiement_id', 'id_paiement');
    }

    public function getStatutLabelAttribute(): string
    {
        return self::STATUTS[$this->statut] ?? (string) $this->statut;
    }

    /** Montant à rembourser selon le décompte de sortie (null tant que l'état des lieux n'est pas fait). */
    public function montantDu(): ?float
    {
        return $this->decompte ? round((float) $this->decompte->caution_a_restituer, 2) : null;
    }

    /**
     * Dernier refus du montant par l'étudiant et réponse du service (commentaire de la validation suivante), tant que le
     * dossier attend une décision de l'un ou de l'autre.
     *
     * @return array{date: ?string, motif: ?string, reponse: ?string}|null
     */
    public function refusEtudiant(): ?array
    {
        if (! in_array($this->statut, [self::A_VERIFIER, self::A_CONFIRMER], true)) {
            return null;
        }
        $historique = collect($this->historique ?? []);
        $rang = $historique->keys()->last(fn ($i) => ($historique[$i]['etape'] ?? null) === 'refuse');
        if ($rang === null) {
            return null;
        }
        $suite = $historique->slice($rang + 1);

        return [
            'date' => $historique[$rang]['date'] ?? null,
            'motif' => $historique[$rang]['commentaire'] ?? null,
            'reponse' => $suite->firstWhere('etape', 'valide')['commentaire'] ?? null,
        ];
    }

    /** Ajoute une étape au journal du dossier (sans enregistrer). */
    public function journaliser(string $etape, ?string $auteur, ?string $commentaire = null): void
    {
        $historique = $this->historique ?? [];
        $historique[] = ['etape' => $etape, 'date' => now()->toDateTimeString(), 'auteur' => $auteur, 'commentaire' => $commentaire];
        $this->historique = $historique;
    }
}
