<?php

namespace App\Services;

use App\Http\Services\CatalogueSanctions;
use App\Http\Services\ReadmissionService;
use App\Http\Services\RemboursementCautionService;
use App\Models\AssignationChambre;
use App\Models\Campagne;
use App\Models\Chambre;
use App\Models\DepartureRequest;
use App\Models\EtatDesLieux;
use App\Models\Etudiant;
use App\Support\Telephone;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/**
 * Props de la page React « Tableau de bord » de l'espace étudiant (Etudiant/TableauDeBord).
 * Trois vues : résident (chambre confirmée), ancien résident (séjour clôturé, sans nouvelle demande en cours)
 * ou suivi de la demande d'hébergement.
 * Seules les valeurs affichées sont envoyées au navigateur, déjà formatées.
 */
class EtudiantDashboard
{
    /**
     * États du dossier (DossierWorkflow) pour lesquels l'étudiant attend encore sa chambre : message
     * « En attente d'attribution de chambre » sur le tableau de bord. Une proposition (`pre_attribue`) a son propre
     * encadré de réponse ; un dossier refusé, annulé, expiré ou en brouillon n'attend pas de chambre.
     */
    public const ETATS_ATTENTE_ATTRIBUTION = ['soumis', 'incomplet', 'en_etude', 'eligible', 'confirme', 'accepte'];

    /** Statuts legacy de la demande (synchronisés par DossierWorkflow) : libellé et teinte du KPI. */
    private const STATUTS = [
        'Acceptée' => ['Acceptée', 'green'],
        'En_verification' => ['En vérification', 'blue'],
        'En_attente' => ['En attente', 'amber'],
        'Refusée' => ['Refusée', 'red'],
    ];

    /**
     * @param  array{stats?: array, paiements?: mixed, prochainPaiement?: ?array}  $paiementData
     */
    public function props(Etudiant $etudiant, ?Campagne $campagne, array $paiementData, iterable $ordres): array
    {
        $demande = $etudiant->derniereDemande;
        $statut = $demande?->statut_demande;
        $demandes = collect($etudiant->demandes ?? []);
        $assignations = collect($etudiant->assignationsChambre ?? []);
        $aAccepte = $statut === 'Acceptée' || $demandes->count() > 1;
        // Une affectation terminée (sortie, expulsion, réaffectation) ne fait plus de l'étudiant un résident.
        $confirmees = $assignations->where('statut', 'confirmee');
        $assignation = $demande ? $confirmees->firstWhere('campagne_id', $demande->campagne_id) : null;
        $ancien = $confirmees->isEmpty() ? $this->ancienResident($etudiant, $demande, $paiementData, $ordres, $demandes, $assignations) : null;
        [$libelle, $ton] = self::STATUTS[$statut] ?? [$statut ? ucfirst(str_replace('_', ' ', $statut)) : 'Aucune demande', 'neutral'];

        return [
            'anneeAcademique' => $campagne?->annee_campagne ?? getAnneeUniversitaire(date('Y-m-d')),
            'statut' => ['code' => $statut, 'libelle' => $libelle, 'ton' => $ton],
            'resident' => $aAccepte && $assignation
                ? $this->resident($etudiant, $assignation, $paiementData, $ordres, $demandes, $assignations)
                : null,
            'ancienResident' => $ancien,
            'demande' => $ancien || ($aAccepte && $assignation) ? null : $this->demande($demande, $campagne, $statut),
        ];
    }

    /**
     * Étudiant dont le séjour est clôturé et qui n'a pas déposé de nouvelle demande : rappel du dernier séjour et accès
     * à la réadmission. Null sinon (jamais logé, ou demande de réadmission déjà déposée : vue « demande »).
     */
    private function ancienResident(Etudiant $etudiant, $demande, array $paiementData, iterable $ordres, Collection $demandes, Collection $assignations): ?array
    {
        if ($demande && ! in_array($demande->etat_dossier, ['cloture', 'attribue_definitif'], true)) {
            return null;
        }
        $depart = DepartureRequest::with(['chambre.batiment', 'chambre.cite', 'settlement'])
            ->where('etudiant_id', $etudiant->getKey())->where('statut', 'cloturee')
            ->latest('updated_at')->first();
        if (! $depart && $demande?->etat_dossier !== 'cloture') {
            return null;
        }

        $assignation = ($depart ? $assignations->firstWhere('id_assignation', $depart->assignation_id) : null)
            ?? $assignations->sortByDesc('date_fin')->first();
        $chambre = $depart?->chambre ?? $assignation?->chambre;
        $sortie = $assignation?->date_fin ?? $depart?->date_sortie_prevue;
        $decompte = $depart?->settlement;
        $edl = $decompte?->etat_des_lieux_id ? EtatDesLieux::find($decompte->etat_des_lieux_id, ['etat_des_lieux_id', 'signature_etudiant']) : null;
        $stats = $paiementData['stats'] ?? [];
        $debit = (float) ($decompte?->solde_debiteur ?? 0);
        // Clôture d'une campagne : caution conservée pour la réadmission tant que l'étudiant ne demande pas son remboursement.
        $conservee = $depart !== null && $depart->remboursementSurDemande() && app(RemboursementCautionService::class)->conservations([$depart]) !== [];

        return [
            'chambre' => $chambre?->numero_chambre,
            'batiment' => $chambre?->batiment?->name,
            'residence' => $chambre?->cite?->name ?? $chambre?->batiment?->cite?->name,
            'sortieLe' => $sortie ? formatDateFr(Carbon::parse($sortie)->format('Y-m-d')) : null,
            'motif' => $depart ? ($depart->motif === 'expulsion' ? 'Expulsion' : (EtudiantDemandes::MOTIFS_SORTIE[$depart->motif] ?? null)) : null,
            'resteAPayer' => formatSystemAmount((float) ($stats['total_impayes'] ?? 0)),
            'nbImpayes' => (int) ($stats['nb_impayes'] ?? 0),
            'caution' => $decompte ? formatSystemAmount((float) $decompte->caution_a_restituer) : null,
            'cautionRestitueeLe' => $decompte?->date_restitution ? $decompte->date_restitution->format('d/m/Y') : null,
            'cautionARestituer' => ! $conservee && $decompte !== null && (float) $decompte->caution_a_restituer > 0 && ! $decompte->date_restitution,
            'cautionConservee' => $conservee,
            // Retenues supérieures à la caution : somme encore due par l'étudiant.
            'soldeDebiteur' => $debit > 0 ? formatSystemAmount($debit) : null,
            'edlASigner' => $edl !== null && blank($edl->signature_etudiant),
            'readmission' => $this->readmission($etudiant),
            'activites' => $this->activites($paiementData['paiements'] ?? [], $ordres, $demandes, $assignations),
            'urls' => [
                'readmission' => route('etudiants.readmission'),
                'etatDesLieux' => $edl ? route('etudiants.dashboard', ['section' => 'etat-lieux']) : null,
                'decompte' => $decompte ? route('etudiants.remboursement-caution.decompte', $depart->getKey()) : null,
                'paiements' => route('etudiants.dashboard', ['section' => 'paiements']),
                // Demande et suivi du remboursement de la caution (Mes demandes › Remboursement de caution).
                'remboursement' => route('etudiants.dashboard', ['section' => 'demandes', 'onglet' => 'caution']),
            ],
        ];
    }

    /**
     * Campagnes où l'étudiant peut déposer une réadmission (règles de ReadmissionService, revérifiées à l'envoi) ;
     * à défaut, `message` explique pourquoi il ne le peut pas.
     *
     * @return array{campagnes: list<array{libelle: string, dateLimite: ?string}>, message: ?string}
     */
    private function readmission(Etudiant $etudiant): array
    {
        $ouvertes = [];
        $message = null;
        foreach (Campagne::where('statut', 'active')->get() as $campagne) {
            // Campagne réservée aux nouvelles admissions : elle ne concerne pas l'ancien résident.
            if ($campagne->readmission !== null && ! $campagne->readmission) {
                continue;
            }
            try {
                app(ReadmissionService::class)->ensureCanApply($etudiant, $campagne);
                $ouvertes[] = [
                    'libelle' => collect([$campagne->libelle, $campagne->annee_campagne])->filter()->unique()->implode(' – ') ?: 'Campagne en cours',
                    'dateLimite' => $campagne->date_echeance_demande ? formatDateFr($campagne->date_echeance_demande->format('Y-m-d')) : null,
                ];
            } catch (ValidationException $e) {
                $message ??= collect($e->errors())->flatten()->first();
            }
        }

        return [
            'campagnes' => $ouvertes,
            'message' => $ouvertes ? null : ($message ?? 'Aucune campagne de réadmission n’est ouverte pour le moment. Vous pourrez déposer votre demande ici dès son ouverture.'),
        ];
    }

    private function resident(Etudiant $etudiant, AssignationChambre $assignation, array $paiementData, iterable $ordres, Collection $demandes, Collection $assignations): array
    {
        $chambre = $assignation->chambre;
        $stats = $paiementData['stats'] ?? [];
        // Soldes des loyers facturés + mois écoulés non payés et jamais facturés (relevé « Mes loyers »).
        $nonFactures = app(EtudiantPaiements::class)->moisNonFactures((string) $etudiant->getKey());
        $nbImpayes = (int) ($stats['nb_impayes'] ?? 0) + $nonFactures['nombre'];

        $logement = $etudiant->assignationActive ?? $assignation;

        return [
            'chambre' => $chambre?->numero_chambre,
            'lit' => $assignation->lit?->numero ? 'Lit '.$assignation->lit->numero : null,
            'batiment' => $chambre?->batiment?->name,
            'loyer' => formatSystemAmount($chambre?->typeChambre?->montant ?? 0),
            'resteAPayer' => formatSystemAmount((float) ($stats['total_impayes'] ?? 0) + $nonFactures['montant']),
            'nbImpayes' => $nbImpayes,
            'conduite' => $this->conduite($etudiant),
            'prochainPaiement' => $paiementData['prochainPaiement']['libelle'] ?? null,
            'activites' => $this->activites($paiementData['paiements'] ?? [], $ordres, $demandes, $assignations),
            'infos' => $this->informationsPratiques($logement->chambre),
            'urls' => [
                'paiements' => route('etudiants.dashboard', ['section' => 'paiements']),
                'maintenance' => route('etudiants.dashboard', ['section' => 'maintenance']),
                'contrat' => route('etudiants.pdfContrat'),
                'profil' => route('etudiants.profile'),
            ],
        ];
    }

    /**
     * KPI « Conduite » du résident : note de conduite (paramétrage des sanctions) sur la note initiale,
     * points retirés et teinte de la jauge de la page « Conduite et signalements ». Null sans module de sanctions.
     *
     * @return array{note: string, retires: string|null, ton: string}|null
     */
    private function conduite(Etudiant $etudiant): ?array
    {
        if (! Schema::hasTable('sanctions')) {
            return null;
        }
        $conduite = app(EtudiantConduite::class)->props($etudiant);
        $format = fn (float $points) => CatalogueSanctions::formatPoints($points);

        return [
            'note' => $format($conduite['note']).'/'.$format($conduite['initiale']),
            'retires' => $conduite['retires'] > 0 ? '−'.$format($conduite['retires']).' pt'.($conduite['retires'] > 1 ? 's' : '') : null,
            'ton' => ['success' => 'green', 'warning' => 'amber', 'danger' => 'red'][$conduite['ton']] ?? 'neutral',
        ];
    }

    public function informationsPratiques(?Chambre $chambre): array
    {
        $residence = $chambre?->cite ?? $chambre?->batiment?->cite;
        $responsable = $residence?->responsable;
        $services = [
            'wifi_gratuit' => 'Wi-Fi gratuit',
            'salle_etude' => 'Salle d’étude',
            'infirmerie' => 'Infirmerie',
            'restaurant' => 'Restaurant',
        ];
        $disponibles = array_filter($residence?->hasServices() ?? []);
        $telephones = collect([$residence?->telephone1, $residence?->telephone2, $residence?->telephone3])
            ->filter(fn ($numero) => filled($numero))
            ->unique(fn ($numero) => Telephone::normaliser($numero))
            ->values()->all();

        return [
            'residence' => $residence?->name,
            'adresse' => $residence?->adresse,
            'chambre' => $chambre?->numero_chambre ? 'Chambre '.$chambre->numero_chambre : null,
            'responsable' => $responsable?->name,
            'telephoneResponsable' => $responsable?->telephone_principal,
            'emailResponsable' => $responsable?->email,
            'telephones' => $telephones,
            'services' => array_values(array_intersect_key($services, $disponibles)),
        ];
    }

    /** Cinq derniers événements : paiements, maintenance, demandes et attributions. */
    private function activites(iterable $paiements, iterable $ordres, Collection $demandes, Collection $assignations): array
    {
        $elements = fn ($source) => collect(is_object($source) && method_exists($source, 'getCollection') ? $source->getCollection() : $source)
            ->filter(fn ($item) => is_object($item));
        $libelleStatut = fn (string $statut) => (string) str($statut)->replace('_', ' ')->ucfirst();

        $activites = collect()
            ->merge($elements($paiements)->map(fn ($paiement) => [
                'date' => $paiement->date_paiement ?? $paiement->created_at,
                'icone' => 'credit-card',
                'fait' => $paiement->statut_paiement === 'valide',
                'texte' => 'Paiement de '.number_format((float) ($paiement->montant ?? 0), 0, ',', ' ').' '.systemCurrencySymbol(),
                'statut' => $paiement->statut_paiement === 'valide' ? 'Confirmé' : 'En attente',
            ]))
            ->merge($elements($ordres)->map(function ($ordre) use ($libelleStatut) {
                $statut = strtolower((string) ($ordre->statut ?? ''));

                return [
                    'date' => $ordre->created_at,
                    'icone' => 'wrench',
                    'fait' => in_array($statut, ['termine', 'terminee', 'cloture', 'resolu'], true),
                    'texte' => 'Demande de maintenance'.($ordre->numero_ot ? ' '.$ordre->numero_ot : ''),
                    'statut' => $libelleStatut($statut ?: 'soumise'),
                ];
            }))
            ->merge($elements($demandes)->map(function ($demande) use ($libelleStatut) {
                $statut = (string) ($demande->statut_demande ?? 'en attente');

                return [
                    'date' => $demande->date_demande ?? $demande->created_at,
                    'icone' => 'file-pen-line',
                    'fait' => str($statut)->ascii()->lower()->contains('accept'),
                    'texte' => 'Demande d’hébergement',
                    'statut' => $libelleStatut($statut),
                ];
            }))
            ->merge($elements($assignations)->map(fn ($assignation) => [
                'date' => $assignation->date_assignation ?? $assignation->created_at,
                'icone' => 'bed-double',
                'fait' => true,
                'texte' => 'Attribution de la chambre '.($assignation->chambre?->numero_chambre ?? 'non renseignée'),
                'statut' => 'Effectuée',
            ]));

        return $activites
            ->filter(fn ($activite) => ! empty($activite['date']))
            ->map(fn ($activite) => [...$activite, 'date' => Carbon::parse($activite['date'])])
            ->sortByDesc(fn ($activite) => $activite['date']->timestamp)
            ->take(5)
            ->map(fn ($activite) => [...$activite, 'date' => formatDateFr($activite['date']->format('Y-m-d'), true)])
            ->values()
            ->all();
    }

    private function demande($demande, ?Campagne $campagne, ?string $statut): array
    {
        $documents = collect($demande?->documents ?? []);
        $total = $documents->count();
        $valides = $documents->where('statut', 'valide')->count();
        $echeance = $campagne?->date_echeance_demande ? Carbon::parse($campagne->date_echeance_demande) : null;

        return [
            'existe' => (bool) $demande,
            'numero' => $demande?->numero_demande,
            'soumiseLe' => $demande?->date_demande ? formatDateFr($demande->date_demande, true) : null,
            'echeance' => $echeance ? formatDateFr($echeance->format('Y-m-d'), true) : null,
            'echeanceCourte' => $echeance ? formatDateFr($echeance->format('Y-m-d')) : null,
            // Fin de journée de l'échéance, pour le compte à rebours affiché côté navigateur.
            'echeanceIso' => $echeance?->copy()->endOfDay()->toIso8601String(),
            'moyenne' => $demande?->moyenne,
            'residenceSouhaitee' => $demande?->preference_residence,
            'enAttenteAttribution' => $demande !== null && in_array($demande->etat_dossier, self::ETATS_ATTENTE_ATTRIBUTION, true),
            'documentsPourcentage' => $total > 0 ? (int) round($valides / $total * 100) : 0,
            'documentsValides' => $valides,
            'documents' => $documents->map(fn ($document) => [
                'id' => (string) $document->getKey(),
                'nom' => $document->type_document ?: 'Document',
                'statut' => in_array($document->statut, ['valide', 'rejete'], true) ? $document->statut : 'en_attente',
            ])->values()->all(),
            'decision' => $this->decision($demande, $campagne),
            'acceptee' => $statut === 'Acceptée',
        ];
    }

    /**
     * Réponse attendue de l'étudiant, vérifiée par AcceptOrRefuseDemande : proposition de chambre d'un dossier
     * `pre_attribue` (ancien parcours), avec la pré-attribution exigée par DossierWorkflow.
     */
    public function decision($demande, ?Campagne $campagne): ?array
    {
        if (! $demande || $demande->etat_dossier !== 'pre_attribue' || ! $demande->assignation_id) {
            return null;
        }
        $proposition = AssignationChambre::with(['chambre.batiment', 'chambre.cite'])->find($demande->assignation_id);
        $chambre = $proposition?->chambre;

        return [
            'url' => route('etudiants.validation-demande', ['idDemande' => $demande->getKey()]),
            'assignationId' => (string) $demande->assignation_id,
            'chambre' => $chambre
                ? collect(['Chambre '.$chambre->numero_chambre, $chambre->batiment?->name, $chambre->cite?->name])->filter()->implode(' · ')
                : null,
            'annee' => $campagne?->annee_campagne,
            'limite' => $proposition?->date_fin ? formatDateFr($proposition->date_fin->format('Y-m-d'), true) : null,
        ];
    }
}
