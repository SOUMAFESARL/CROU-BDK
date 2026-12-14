<?php

namespace App\Services;

use App\Http\Services\CautionResident;
use App\Http\Services\RemboursementCautionService;
use App\Models\DepartureRequest;
use App\Models\Etudiant;
use App\Models\RemboursementCaution;

/**
 * Onglet « Remboursement de caution » de la page React « Mes demandes » (Etudiant/MesDemandes) : formulaire de demande
 * au départ, calcul (caution, retenues, montant à rembourser), avancement du dossier et reçu de remboursement.
 * Seules les valeurs affichées sont envoyées ; l'action `store` revérifie tout (RemboursementCautionService::demander).
 */
class EtudiantRemboursementCaution
{
    /** Teinte du badge de chaque étape du dossier. */
    private const TONS = [
        RemboursementCaution::DEMANDE => 'info',
        RemboursementCaution::A_VERIFIER => 'warning',
        RemboursementCaution::VALIDE => 'info',
        RemboursementCaution::VERSE => 'success',
        RemboursementCaution::REJETE => 'danger',
        RemboursementCaution::SANS_OBJET => 'neutral',
    ];

    /** Message affiché à l'étudiant pour chaque étape. */
    private const MESSAGES = [
        RemboursementCaution::DEMANDE => 'Votre demande est enregistrée. Le montant sera calculé après l’état des lieux de sortie de votre chambre.',
        RemboursementCaution::A_VERIFIER => 'Le montant de votre remboursement est calculé. Le service de l’hébergement le vérifie avant de lancer le versement.',
        RemboursementCaution::VALIDE => 'Votre remboursement est validé : le versement va être effectué selon le mode choisi.',
        RemboursementCaution::VERSE => 'Votre caution vous a été remboursée. Téléchargez votre reçu ci-dessous.',
        RemboursementCaution::REJETE => 'Votre demande a été rejetée. Corrigez vos informations et déposez une nouvelle demande.',
        RemboursementCaution::SANS_OBJET => 'Les retenues de votre décompte de sortie couvrent la totalité de la caution : aucun montant ne vous est dû.',
    ];

    public function __construct(private RemboursementCautionService $remboursements) {}

    public function props(Etudiant $etudiant): array
    {
        $id = (string) $etudiant->getKey();
        $this->remboursements->synchroniser($id);

        ['sortie' => $sortie, 'dossier' => $courant, 'raison' => $raison] = $this->remboursements->eligibilite($etudiant);
        $dossiers = RemboursementCaution::with(['decompte', 'demandeSortie.chambre.cite', 'demandeSortie.chambre.batiment'])
            ->where('etudiant_id', $id)->latest('created_at')->get();
        $affiche = ($courant ? $dossiers->firstWhere('id_remboursement', $courant->getKey()) : null) ?? $dossiers->first();

        return [
            'dossier' => $affiche ? $this->dossier($affiche) : null,
            'formulaire' => $raison === null && $sortie ? $this->formulaire($etudiant, $sortie, $courant) : null,
            // Pourquoi le formulaire n'est pas proposé (aucune sortie, aucune caution…), quand aucun dossier ne l'explique.
            'message' => $raison !== null && ! $affiche ? $raison : null,
            'precedents' => $dossiers->reject(fn ($d) => $d->is($affiche))->map(fn (RemboursementCaution $d) => [
                'id' => $d->id_remboursement,
                'reference' => $d->reference,
                'statut' => ['libelle' => $d->statut_label, 'ton' => self::TONS[$d->statut] ?? 'neutral'],
                'montant' => $d->montant_verse !== null ? formatSystemAmount((float) $d->montant_verse) : ($d->montantDu() !== null ? formatSystemAmount($d->montantDu()) : null),
                'date' => ($d->date_versement ?? $d->date_demande ?? $d->created_at)?->format('d/m/Y'),
                'recuUrl' => $d->statut === RemboursementCaution::VERSE ? route('etudiants.remboursement-caution.recu', $d->getKey()) : null,
            ])->values()->all(),
        ];
    }

    private function dossier(RemboursementCaution $d): array
    {
        $calcul = $this->remboursements->calcul($d);
        $chambre = $d->demandeSortie?->chambre;
        $echeance = $this->remboursements->echeance($d);
        $ouvert = in_array($d->statut, [RemboursementCaution::A_VERIFIER, RemboursementCaution::VALIDE], true);
        $f = fn (?float $montant) => $montant !== null ? formatSystemAmount($montant) : null;

        return [
            'id' => $d->id_remboursement,
            'reference' => $d->reference,
            'statut' => ['code' => $d->statut, 'libelle' => $d->statut_label, 'ton' => self::TONS[$d->statut] ?? 'neutral'],
            'message' => self::MESSAGES[$d->statut] ?? null,
            'origine' => $d->origine,
            'sortie' => [
                'chambre' => $chambre?->numero_chambre,
                'residence' => $chambre?->cite?->name ?? $chambre?->batiment?->name,
                'date' => $d->demandeSortie?->date_sortie_prevue?->format('d/m/Y'),
            ],
            'calcul' => [
                'estimation' => $calcul['estimation'],
                'caution' => $f($calcul['caution']),
                'preavis' => $calcul['preavis'] ? [
                    'requis' => $calcul['preavis']['requis'],
                    'effectif' => $calcul['preavis']['effectif'],
                    'penalite' => $f($calcul['preavis']['penalite']),
                    'applique' => $calcul['preavis']['penalite'] > 0,
                ] : null,
                'degradations' => array_map(fn ($r) => ['libelle' => $r['libelle'], 'montant' => $f($r['montant'])], $calcul['degradations']),
                'totalRetenues' => $f($calcul['total_retenues']),
                'aRembourser' => $f($calcul['a_rembourser']),
                'soldeDebiteur' => $calcul['solde_debiteur'] > 0 ? $f($calcul['solde_debiteur']) : null,
            ],
            // « Quand » : versé le…, ou au plus tard le… (décompte + délai de restitution du contrat).
            'echeance' => $ouvert && $echeance ? $echeance->format('d/m/Y') : null,
            'enRetard' => $ouvert && $echeance?->isPast(),
            'delaiJours' => $this->remboursements->delaiJours(),
            'coordonnees' => [
                'mode' => RemboursementCaution::MODES[$d->mode_versement] ?? null,
                'telephone' => $d->telephone_versement,
                'titulaire' => $d->titulaire,
                'banque' => $d->banque,
                // RIB masqué : seuls les 4 derniers caractères sont affichés.
                'rib' => $d->rib ? str_repeat('•', max(0, strlen($d->rib) - 4)).substr($d->rib, -4) : null,
            ],
            'versement' => $d->statut === RemboursementCaution::VERSE ? [
                'montant' => $f((float) $d->montant_verse),
                'mode' => RemboursementCaution::MODES[$d->mode_reglement] ?? ucfirst(str_replace('_', ' ', (string) $d->mode_reglement)),
                'reference' => $d->reference_versement,
                'date' => $d->date_versement?->format('d/m/Y'),
            ] : null,
            'motifRejet' => $d->statut === RemboursementCaution::REJETE ? $d->motif_rejet : null,
            'etapes' => $this->remboursements->etapes($d),
            'urls' => [
                'recu' => $d->statut === RemboursementCaution::VERSE ? route('etudiants.remboursement-caution.recu', $d->getKey()) : null,
                'decompte' => $d->decompte_id ? route('etudiants.documents.settlement', $d->demande_sortie_id) : null,
            ],
        ];
    }

    private function formulaire(Etudiant $etudiant, DepartureRequest $sortie, ?RemboursementCaution $dossier): array
    {
        $sortie->loadMissing(['chambre.cite', 'chambre.batiment']);
        $decompte = $sortie->settlement;
        $montant = $decompte ? (float) $decompte->caution_a_restituer : app(CautionResident::class)->disponible((string) $etudiant->getKey());

        return [
            'url' => route('etudiants.remboursement-caution.store'),
            'apresRejet' => $dossier?->statut === RemboursementCaution::REJETE,
            // Dossier ouvert par le service sans coordonnées : l'étudiant indique seulement où recevoir le versement.
            'completer' => $this->remboursements->aCompleter($dossier),
            'nom' => $etudiant->name,
            'matricule' => $etudiant->matricule,
            'telephone' => $etudiant->telephone1,
            'sortie' => [
                'chambre' => $sortie->chambre?->numero_chambre,
                'residence' => $sortie->chambre?->cite?->name ?? $sortie->chambre?->batiment?->name,
                'date' => $sortie->date_sortie_prevue?->format('d/m/Y'),
                'cloturee' => $sortie->statut === 'cloturee',
            ],
            'montant' => formatSystemAmount($montant),
            'montantDefinitif' => $decompte !== null,
            'modes' => collect(RemboursementCaution::MODES)->map(fn ($libelle, $code) => ['code' => $code, 'libelle' => $libelle])->values()->all(),
        ];
    }
}
