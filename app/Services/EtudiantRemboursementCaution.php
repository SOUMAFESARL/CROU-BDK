<?php

namespace App\Services;

use App\Http\Services\CautionResident;
use App\Http\Services\RemboursementCautionService;
use App\Models\DepartureRequest;
use App\Models\Etudiant;
use App\Models\RemboursementCaution;

/**
 * Onglet « Remboursement de caution » de la page React « Mes demandes » (Etudiant/MesDemandes) : dossier ouvert après la
 * signature de l'état des lieux de sortie, demande de l'étudiant après la clôture d'une campagne, nouvelle demande après un rejet, validation du remboursement par l'étudiant après celle du service, calcul (caution, retenues, montant à
 * rembourser), avancement du dossier et reçu de remboursement. Seules les valeurs affichées sont envoyées ; les actions
 * `store` et `valider` revérifient tout (RemboursementCautionService::demander / confirmer).
 */
class EtudiantRemboursementCaution
{
    /** Teinte du badge (statut affiché « Remboursé » / « Non remboursé », l'étape étant détaillée par le message). */
    private const TONS = [
        RemboursementCaution::VERSE => 'success',
        RemboursementCaution::REJETE => 'danger',
        RemboursementCaution::SANS_OBJET => 'neutral',
        RemboursementCaution::REPORTE => 'neutral',
    ];

    /** Message affiché à l'étudiant pour chaque étape. */
    private const MESSAGES = [
        RemboursementCaution::DEMANDE => 'Votre demande est enregistrée. Elle sera traitée une fois l’état des lieux de sortie de votre chambre réalisé et signé par vous.',
        RemboursementCaution::VALIDE => 'Votre remboursement est validé : il vous sera remis en espèces, sur présentation de votre pièce d’identité et de la référence du dossier. Votre espace étudiant sera fermé après ce versement : téléchargez vos documents avant.',
        RemboursementCaution::VERSE => 'Votre caution vous a été remboursée. Consultez votre reçu ci-dessous.',
        RemboursementCaution::REJETE => 'Votre demande a été rejetée. Corrigez vos informations et déposez une nouvelle demande.',
        RemboursementCaution::SANS_OBJET => 'Les retenues de votre décompte de sortie couvrent la totalité de la caution : aucun montant ne vous est dû.',
        RemboursementCaution::REPORTE => 'Vous avez été réadmis sans récupérer votre caution : elle est conservée pour votre nouveau séjour (aucune nouvelle caution ne vous a été demandée) et vous sera remboursée à votre prochain départ.',
    ];

    public function __construct(private RemboursementCautionService $remboursements) {}

    public function props(Etudiant $etudiant): array
    {
        $id = (string) $etudiant->getKey();
        $this->remboursements->synchroniser($id);

        ['sortie' => $sortie, 'dossier' => $courant, 'raison' => $raison] = $this->remboursements->eligibilite($etudiant, exigerSignature: true);
        $dossiers = RemboursementCaution::with(['decompte', 'demandeSortie.chambre.cite', 'demandeSortie.chambre.batiment'])
            ->where('etudiant_id', $id)->latest('created_at')->get();
        $affiche = ($courant ? $dossiers->firstWhere('id_remboursement', $courant->getKey()) : null) ?? $dossiers->first();

        return [
            'dossier' => $affiche ? $this->dossier($affiche) : null,
            'formulaire' => $raison === null && $sortie ? $this->formulaire($etudiant, $sortie, $courant) : null,
            // Remboursement validé par le service : l'étudiant le valide à son tour (assistant prérempli).
            'validation' => $affiche?->statut === RemboursementCaution::A_CONFIRMER ? $this->validation($etudiant, $affiche) : null,
            // Pourquoi le formulaire n'est pas proposé (aucune sortie, aucune caution, signature attendue…), quand aucun
            // dossier de cette sortie ne l'explique.
            // Clôture d'une campagne : la caution est conservée tant que l'étudiant ne demande pas son remboursement.
            'message' => match (true) {
                $raison !== null => ! $affiche || ($sortie && $affiche->demande_sortie_id !== $sortie->getKey()) ? $raison : null,
                ! $courant && $sortie->remboursementSurDemande() => 'Votre caution est conservée pour votre prochaine réadmission. Pour la récupérer, demandez son remboursement.',
                default => null,
            },
            'precedents' => $dossiers->reject(fn ($d) => $d->is($affiche))->map(fn (RemboursementCaution $d) => [
                'id' => $d->id_remboursement,
                'reference' => $d->reference,
                'chambre' => $d->demandeSortie?->chambre?->numero_chambre,
                'statut' => ['libelle' => $this->libelle($d), 'ton' => self::TONS[$d->statut] ?? 'warning'],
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
        $f = fn (?float $montant) => $montant !== null ? formatSystemAmount($montant) : null;

        return [
            'id' => $d->id_remboursement,
            'reference' => $d->reference,
            'statut' => ['code' => $d->statut, 'libelle' => $this->libelle($d), 'ton' => self::TONS[$d->statut] ?? 'warning'],
            'message' => self::MESSAGES[$d->statut] ?? null,
            // Montant refusé par l'étudiant, puis réponse du service une fois le montant de nouveau validé.
            'refus' => ($refus = $d->refusEtudiant()) ? [
                'date' => $refus['date'] ? \Illuminate\Support\Carbon::parse($refus['date'])->format('d/m/Y') : null,
                'motif' => $refus['motif'],
                'reponse' => $refus['reponse'],
                'enExamen' => $d->statut === RemboursementCaution::A_VERIFIER,
            ] : null,
            'origine' => $d->origine,
            'deposeeLe' => ($d->date_demande ?? $d->created_at)?->format('d/m/Y'),
            'sortie' => [
                'chambre' => $chambre?->numero_chambre,
                'residence' => $chambre?->cite?->name ?? $chambre?->batiment?->name,
                'date' => $d->demandeSortie?->date_sortie_prevue?->format('d/m/Y'),
            ],
            'calcul' => [
                'estimation' => $calcul['estimation'],
                'caution' => $f($calcul['caution']),
                'degradations' => array_map(fn ($r) => ['libelle' => $r['libelle'], 'montant' => $f($r['montant'])], $calcul['degradations']),
                'loyers' => array_map(fn ($r) => ['libelle' => $r['libelle'], 'montant' => $f($r['montant'])], $calcul['loyers']),
                'totalRetenues' => $f($calcul['total_retenues']),
                'aRembourser' => $f($calcul['a_rembourser']),
                'soldeDebiteur' => $calcul['solde_debiteur'] > 0 ? $f($calcul['solde_debiteur']) : null,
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
                'decompte' => $d->decompte_id ? route('etudiants.remboursement-caution.decompte', $d->demande_sortie_id) : null,
            ],
        ];
    }

    /** Dans l'espace étudiant, le statut se résume à « Remboursé » ou « Non remboursé ». */
    private function libelle(RemboursementCaution $d): string
    {
        return $d->statut === RemboursementCaution::VERSE ? 'Remboursé' : 'Non remboursé';
    }

    /** Validation du remboursement par l'étudiant (versement en espèces : il n'accepte que le montant). */
    private function validation(Etudiant $etudiant, RemboursementCaution $d): array
    {
        $chambre = $d->demandeSortie?->chambre;

        return [
            'url' => route('etudiants.remboursement-caution.valider', $d->getKey()),
            'refusUrl' => route('etudiants.remboursement-caution.refuser', $d->getKey()),
            'nom' => $etudiant->name,
            'matricule' => $etudiant->matricule,
            'sortie' => [
                'chambre' => $chambre?->numero_chambre,
                'residence' => $chambre?->cite?->name ?? $chambre?->batiment?->name,
                'date' => $d->demandeSortie?->date_sortie_prevue?->format('d/m/Y'),
                'cloturee' => $d->demandeSortie?->statut === 'cloturee',
            ],
            'montant' => formatSystemAmount((float) ($d->montantDu() ?? 0)),
            'montantDefinitif' => true,
            'observations' => $d->observations,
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
            'nom' => $etudiant->name,
            'matricule' => $etudiant->matricule,
            'sortie' => [
                'chambre' => $sortie->chambre?->numero_chambre,
                'residence' => $sortie->chambre?->cite?->name ?? $sortie->chambre?->batiment?->name,
                'date' => $sortie->date_sortie_prevue?->format('d/m/Y'),
                'cloturee' => $sortie->statut === 'cloturee',
            ],
            'montant' => formatSystemAmount($montant),
            'montantDefinitif' => $decompte !== null,
            'avertissement' => $sortie->remboursementSurDemande()
                ? 'Une fois remboursée, votre caution n’est plus conservée : une nouvelle caution pourra vous être demandée à votre prochaine réadmission. Votre espace étudiant sera fermé après le versement.'
                : null,
            'observations' => null,
        ];
    }
}
