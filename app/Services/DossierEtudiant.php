<?php

namespace App\Services;

use App\Http\Services\AbsenceService;
use App\Http\Services\CatalogueSanctions;
use App\Http\Services\CautionResident;
use App\Http\Services\Eligibilite\ConformiteDemande;
use App\Http\Services\Eligibilite\CriteresCampagne;
use App\Http\Services\Eligibilite\RecevabiliteDemandes;
use App\Http\Services\Eligibilite\ResultatsAdmission;
use App\Http\Services\FicheDemandeService;
use App\Http\Services\NoteConduite;
use App\Http\Services\ReaffectationService;
use App\Models\AbsenceEtudiant;
use App\Models\AdmissionDerogation;
use App\Models\AssignationChambre;
use App\Models\Chambre;
use App\Models\DemandeEtudiant;
use App\Models\DepartureRequest;
use App\Models\DisciplinaryReport;
use App\Models\DocumentEtudiant;
use App\Models\EtatDesLieux;
use App\Models\Etudiant;
use App\Models\HousingEntryAppointment;
use App\Models\Lit;
use App\Models\OrdreTravail;
use App\Models\Paiement;
use App\Models\ProcesVerbal;
use App\Models\Reaffectation;
use App\Models\Reclamation;
use App\Models\RemboursementCaution;
use App\Models\Sanction;
use App\Models\StudentContractApproval;
use App\Models\TypePaiement;
use App\Models\User;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Dossier complet d'un étudiant (Vie résidentielle › Vie étudiante, docs/notes/vie-etudiante.md) : tout ce que le système
 * connaît de lui depuis sa première demande, recevable ou non, un bloc par domaine.
 *
 * Lecture seule. Un bloc que l'agent n'a pas le droit de consulter vaut `null` et n'est pas lu en base ; ouvrir la page
 * ne donne aucun droit supplémentaire. Les liens (PDF, pages de gestion) suivent les droits de leur route.
 */
class DossierEtudiant
{
    /** Situations de la liste des étudiants (`?situation=`). */
    public const SITUATIONS = [
        'resident' => ['Résident', 'success'],
        'ancien' => ['Ancien résident', 'info'],
        'jamais_loge' => ['Jamais logé', 'neutral'],
    ];

    /** Statuts d'une demande (`?statut=` pour la dernière) : règles dans `demandesAuStatut`. */
    public const STATUTS_DEMANDE = [
        'recevable' => ['Recevable', 'success'],
        'irrecevable' => ['Irrecevable', 'danger'],
        'refusee' => ['Refusée', 'danger'],
    ];

    private const DEROGEE = ['Dérogée', 'info'];

    /** Classement de la dernière demande tant qu'elle n'a pas de statut (`RecevabiliteDemandes::classe`). */
    private const CLASSES = [
        RecevabiliteDemandes::RECEVABLE => ['Recevable', 'success'],
        RecevabiliteDemandes::VALIDEE => ['Recevable', 'success'],
        RecevabiliteDemandes::DEFINITIVE => ['Recevable', 'success'],
        RecevabiliteDemandes::EN_ATTENTE => ['Recevable', 'success'],
        RecevabiliteDemandes::REJETEE => ['Irrecevable', 'danger'],
        RecevabiliteDemandes::REFUSEE => ['Refusée', 'danger'],
        RecevabiliteDemandes::A_COMPLETER => ['À vérifier', 'warning'],
    ];

    /** Demandes sans recevabilité à afficher : l'état du dossier tient lieu de statut. */
    private const ETATS_SANS_SUITE = ['brouillon', 'annule', 'expire'];

    private const STATUTS_SANCTION = ['active' => ['En vigueur', 'danger'], 'levee' => ['Levée', 'neutral'], 'annulee' => ['Annulée', 'success']];

    private const STATUTS_RAPPORT = [
        'brouillon' => ['Brouillon', 'neutral'], 'transmis' => ['Transmis', 'warning'], 'en_cours' => ['En cours', 'info'],
        'retourne' => ['Retourné', 'warning'], 'decision_prise' => ['Décision prise', 'success'], 'cloture' => ['Clôturé', 'neutral'],
    ];

    private const GRAVITES = ['faible' => ['Faible', 'neutral'], 'moyenne' => ['Moyenne', 'warning'], 'grave' => ['Grave', 'danger'], 'critique' => ['Critique', 'danger']];

    private const PRIORITES = ['critique' => ['Critique', 'danger'], 'elevee' => ['Élevée', 'warning'], 'moyenne' => ['Moyenne', 'info'], 'faible' => ['Faible', 'neutral']];

    private const STATUTS_DOCUMENT = [
        DocumentEtudiant::STATUT_VALIDE => ['Validé', 'success'],
        DocumentEtudiant::STATUT_REJETE => ['Rejeté', 'danger'],
        DocumentEtudiant::STATUT_OBSOLETE => ['Obsolète', 'neutral'],
    ];

    public function __construct(private AdminAccess $access, private AdminViewAccess $vues) {}

    /** Étudiants d'une situation : logés (chambre attribuée), logés par le passé, jamais logés. */
    public static function filtrerSituation(Builder $etudiants, string $situation): Builder
    {
        return match ($situation) {
            'resident' => self::loges($etudiants),
            'ancien' => self::dejaLoges($etudiants)->whereNot(fn (Builder $q) => self::loges($q)),
            'jamais_loge' => $etudiants->whereNot(fn (Builder $q) => self::loges($q))->whereNot(fn (Builder $q) => self::dejaLoges($q)),
            default => $etudiants,
        };
    }

    /**
     * Situation de chacun de ces étudiants.
     *
     * @return array<string, string> clé de `SITUATIONS` par identifiant d'étudiant
     */
    public static function situations(array $etudiants): array
    {
        $situations = array_fill_keys($etudiants, 'jamais_loge');
        foreach (['ancien', 'resident'] as $situation) {
            foreach (self::filtrerSituation(Etudiant::query()->whereKey($etudiants), $situation)->pluck('id_etudiant') as $id) {
                $situations[$id] = $situation;
            }
        }

        return $situations;
    }

    /** Étudiants dont la dernière demande a ce statut (clé de `STATUTS_DEMANDE` ; vide : tous). */
    public static function filtrerStatutDemande(Builder $etudiants, string $statut): Builder
    {
        return $statut === '' ? $etudiants : $etudiants->whereHas('derniereDemande', fn (Builder $demande) => self::demandesAuStatut($demande, $statut));
    }

    /**
     * Statut de chacune de ces demandes ; une demande sans décision n'y figure pas.
     *
     * @return array<string, array{libelle: string, ton: string}> par identifiant de demande
     */
    public static function statutsDemandes(array $demandes): array
    {
        $statuts = [];
        foreach ($demandes === [] ? [] : self::STATUTS_DEMANDE as $statut => $badge) {
            foreach (self::demandesAuStatut(DemandeEtudiant::query()->whereKey($demandes), $statut)->pluck('id_demande') as $id) {
                $statuts[$id] = self::badge($badge);
            }
        }

        return $statuts;
    }

    /**
     * Demandes ayant ce statut :
     * - refusée : refusée ou annulée par un agent (même règle que `RecevabiliteDemandes::refusParAgent`) ;
     * - recevable : retenue (validée, admise à loger, logée) ou, sans suite sur son dossier, dérogée ou publiée recevable ;
     * - irrecevable : refusée automatiquement ou, sans suite sur son dossier, publiée non recevable.
     * Les autres (déposée sans décision, brouillon, annulée par l'étudiant, expirée…) n'ont pas de statut.
     */
    private static function demandesAuStatut(Builder $demandes, string $statut): Builder
    {
        $retenus = [RecevabiliteDemandes::ETAT_VALIDE, ...RecevabiliteDemandes::ETATS_ADMIS];
        $sansSuite = fn (Builder $q) => $q->whereNotIn('etat_dossier', [...$retenus, ...RecevabiliteDemandes::ETATS_REFUS, ...self::ETATS_SANS_SUITE]);
        $publiee = fn (array $resultats) => app(ResultatsAdmission::class)->disponible()
            ? DB::table(ResultatsAdmission::TABLE)->select('demande_id')->whereIn('resultat', $resultats) : [];
        $derogees = AdmissionDerogation::query()->select('demande_id')->where('status', 'approved');
        // Dernière transition du dossier : faite par un agent, vers l'état donné.
        $parAgent = fn (string $etat) => DB::table('dossier_transitions as t')->select('t.demande_id')
            ->where('t.acteur_type', 'admin')->where('t.nouvel_etat', $etat)
            ->whereNotExists(fn ($q) => $q->from('dossier_transitions as suivante')->whereColumn('suivante.demande_id', 't.demande_id')->whereColumn('suivante.id', '>', 't.id'));

        return match ($statut) {
            'refusee' => $demandes->where(function (Builder $q) use ($parAgent) {
                foreach (RecevabiliteDemandes::ETATS_REFUS as $etat) {
                    $q->orWhere(fn (Builder $e) => $e->where('etat_dossier', $etat)->whereIn('id_demande', $parAgent($etat)));
                }
            }),
            'recevable' => $demandes->where(fn (Builder $q) => $q->whereIn('etat_dossier', $retenus)
                ->orWhere(fn (Builder $e) => $sansSuite($e)->where(fn (Builder $d) => $d->whereIn('id_demande', $derogees)
                    ->orWhereIn('id_demande', $publiee([ResultatsAdmission::ADMIS, ResultatsAdmission::RECEVABLE_NON_ADMIS]))))),
            'irrecevable' => $demandes->where(fn (Builder $q) => $q
                ->where(fn (Builder $e) => $e->where('etat_dossier', 'refuse')->whereNotIn('id_demande', $parAgent('refuse')))
                ->orWhere(fn (Builder $e) => $sansSuite($e)->whereNotIn('id_demande', $derogees)
                    ->whereIn('id_demande', $publiee([ResultatsAdmission::NON_RECEVABLE])))),
        };
    }

    /** Chambre attribuée et séjour non terminé (même règle que `enCours`). */
    private static function loges(Builder $etudiants): Builder
    {
        return $etudiants->whereHas('assignationsChambre', fn (Builder $a) => $a->where('statut', 'confirmee')
            ->where(fn (Builder $q) => $q->whereNull('date_fin')->orWhere('date_fin', '>', now())));
    }

    /** Mêmes critères que `NouvelleDemandeService::estDejaResident`. */
    private static function dejaLoges(Builder $etudiants): Builder
    {
        return $etudiants->where(fn (Builder $q) => $q->whereIn(DB::raw('LOWER(statut_inscription)'), ['residents', 'archivee'])
            ->orWhereHas('demandes', fn (Builder $d) => $d->whereIn('etat_dossier', ['attribue_definitif', 'cloture']))
            ->orWhereHas('assignationsChambre', fn (Builder $a) => $a->where('statut', 'confirmee'))
            ->orWhereIn('id_etudiant', DepartureRequest::query()->select('etudiant_id')->where('statut', 'cloturee')));
    }

    private static function enCours(AssignationChambre $sejour): bool
    {
        return $sejour->statut === 'confirmee' && ! $sejour->date_fin?->isPast();
    }

    /** Props de la page `Admin/Hebergement/VieEtudiante/Show`. */
    public function props(Etudiant $etudiant, User $admin): array
    {
        $id = (string) $etudiant->getKey();
        $bloc = fn (string $nom, Closure $lire) => $this->vues->allows($admin, $nom) ? $lire() : null;
        $droit = fn (string $permission, Closure $lire) => $admin->hasPermission($permission) ? $lire() : null;
        $url = fn (string $route, mixed $parametres = []) => $this->access->allows($admin, $route) ? route($route, $parametres) : null;

        return [
            'etudiant' => [
                'id' => $id,
                ...$etudiant->nomPrenoms(),
                'matricule' => $etudiant->matricule,
                'num_table_bac' => $bloc('admissions.history', fn () => $etudiant->numeroTableBac()),
            ],
            'sanction_active' => (bool) $bloc('housing.discipline', fn () => $etudiant->statut_disciplinaire !== CatalogueSanctions::AUCUNE),
            'blocs' => [
                'identite' => $bloc('admissions.personal', fn () => $this->identite($etudiant)),
                'demandes' => $bloc('admissions.history', fn () => $this->demandes($etudiant, $admin, $url)),
                'documents' => $bloc('admissions.documents', fn () => $this->documents($id)),
                'reclamations' => $bloc('admissions.reclamations', fn () => $this->reclamations($id)),
                'deliberations' => $droit('hebergement.proces_verbaux.view', fn () => $this->deliberations($etudiant)),
                'sejours' => $bloc('housing.contracts', fn () => $this->sejours($id, $url)),
                'loyers' => $bloc('housing.finance', fn () => $this->loyers($id, $url)),
                'caution' => $bloc('housing.finance', fn () => $this->caution($id, $admin, $url)),
                'discipline' => $bloc('housing.discipline', fn () => $this->discipline($id)),
                'absences' => $droit('hebergement.absences.view', fn () => $this->absences($id, $url)),
                'reaffectations' => $droit('hebergement.reaffectations.view', fn () => $this->reaffectations($id)),
                'maintenance' => $bloc('housing.maintenance', fn () => $this->maintenance($id, $url)),
                'sorties' => $bloc('housing.departures', fn () => $this->sorties($id, $url)),
            ],
            'urls' => [
                'liste' => route('admin.hebergement.vie_residentielle.etudiants.index'),
                'pdf' => $url('admin.hebergement.vie_residentielle.etudiants.pdf', ['etudiant' => $id]),
            ],
        ];
    }

    private function identite(Etudiant $etudiant): array
    {
        $sante = collect(['allergies' => 'Allergies', 'maladies_chroniques' => 'Maladie chronique', 'autiste' => 'Autisme', 'pmr_confirme' => 'Mobilité réduite (PMR) confirmée'])
            ->filter(fn (string $libelle, string $champ) => (bool) $etudiant->{$champ});
        $joindre = fn (array $valeurs, string $separateur = ' · ') => collect($valeurs)->filter()->implode($separateur) ?: null;

        return [
            'civilite' => $etudiant->civilite?->name,
            'date_naissance' => $etudiant->date_naissance?->toDateString(),
            'lieu_naissance' => $etudiant->lieu_naissance,
            'nationalite' => $etudiant->nationalite,
            'telephones' => $joindre([$etudiant->telephone1, $etudiant->telephone2]),
            'emails' => $joindre([$etudiant->email1, $etudiant->email2]),
            'piece' => $joindre([$etudiant->typePiece?->name, $etudiant->numero_piece], ' n° '),
            'expiration_piece' => $etudiant->date_expiration?->toDateString(),
            'groupe_sanguin' => $etudiant->groupeSanguin?->name,
            'sante' => $joindre($sante->all()),
            'region' => $etudiant->region?->name,
            'ville' => $etudiant->ville?->name,
            'adresse' => $etudiant->adresse,
            'distance' => filled($etudiant->distance) ? (float) $etudiant->distance : null,
            'tuteur' => $joindre([$etudiant->name_tuteur, $etudiant->telephone_tuteur, $etudiant->adresse_tuteur]),
        ];
    }

    /** Toutes les demandes, de la plus récente à la première : l'essentiel par ligne, le détail étant dans la fiche (PDF). */
    private function demandes(Etudiant $etudiant, User $admin, Closure $url): array
    {
        $demandes = $etudiant->demandes()->with(['campagne', 'niveauEtudiantActuel'])->orderByDesc('created_at')->orderByDesc('id_demande')->get();
        $ids = $demandes->modelKeys();
        $resultats = app(ResultatsAdmission::class)->disponible()
            ? DB::table(ResultatsAdmission::TABLE)->whereIn('demande_id', $ids)->get()->keyBy('demande_id') : collect();
        $derogees = AdmissionDerogation::whereIn('demande_id', $ids)->where('status', 'approved')->pluck('demande_id')->all();
        $statuts = self::statutsDemandes($ids);
        $sejours = AssignationChambre::where('etudiant_id', $etudiant->getKey())->get(['campagne_id', 'created_at']);
        $derniere = (string) $etudiant->derniereDemande?->getKey();
        // La fiche reprend l'identité et les pièces : mêmes droits que ceux exigés par son contrôleur.
        $consultable = $this->vues->allows($admin, 'admissions.eligibility');
        $fiches = app(FicheDemandeService::class);

        return $demandes->map(function (DemandeEtudiant $demande) use ($etudiant, $resultats, $statuts, $derogees, $sejours, $derniere, $consultable, $fiches, $url) {
            $cle = (string) $demande->getKey();
            $resultat = $resultats->get($cle);

            return [
                'id' => $cle,
                'numero' => $demande->numero_demande,
                'campagne' => $demande->campagne?->annee_campagne ?? $demande->annee_academique_actuel,
                'volet' => ConformiteDemande::VOLETS[$resultat?->volet ?? $this->volet($demande, $sejours)] ?? null,
                'date' => $demande->created_at?->toDateString(),
                'niveau' => $demande->niveauEtudiantActuel?->name,
                'etat' => $demande->etat_dossier,
                // Sans décision, la dernière demande affiche son classement actuel : recalculé avec la situation actuelle de
                // l'étudiant, il ne vaut pas pour les demandes plus anciennes.
                'statut' => match (true) {
                    ! isset($statuts[$cle]) && in_array($demande->etat_dossier, self::ETATS_SANS_SUITE, true) => null,
                    in_array($cle, $derogees, true) && ($statuts[$cle]['libelle'] ?? null) !== self::STATUTS_DEMANDE['refusee'][0] => self::badge(self::DEROGEE),
                    isset($statuts[$cle]) => $statuts[$cle],
                    $cle === $derniere => self::badge(self::CLASSES[app(RecevabiliteDemandes::class)->classe($etudiant)] ?? null),
                    default => null,
                },
                'fiche' => $consultable && $fiches->disponible($demande)
                    ? $url('admin.hebergement.campagnes_admission.fiche_demande', ['demande' => $cle]) : null,
            ];
        })->all();
    }

    /** Volet d'une demande sans résultat publié : celui de la campagne, sinon réadmission après un séjour antérieur à la demande. */
    private function volet(DemandeEtudiant $demande, Collection $sejours): string
    {
        $volets = $demande->campagne ? array_keys(array_filter(app(CriteresCampagne::class)->volets($demande->campagne))) : [];
        if (count($volets) === 1) {
            return $volets[0];
        }

        return $sejours->contains(fn ($sejour) => (string) $sejour->campagne_id !== (string) $demande->campagne_id && $sejour->created_at < $demande->created_at)
            ? 'readmission' : 'admission';
    }

    private function documents(string $id): array
    {
        $documents = DocumentEtudiant::where('etudiant_id', $id)->orderByDesc('created_at')->get();
        $demandes = DemandeEtudiant::where('etudiant_id', $id)->pluck('numero_demande', 'id_demande');

        return $documents->map(fn (DocumentEtudiant $document) => [
            'id' => (string) $document->getKey(),
            'type' => $document->type_document,
            'demande' => $demandes->get($document->demande_id),
            'date' => $document->created_at?->toDateString(),
            'statut' => self::badge(self::STATUTS_DOCUMENT[$document->statut] ?? ['En vérification', 'warning']),
            'motif' => $document->motif_rejet,
            'url' => $document->chemin_fichier,
        ])->all();
    }

    private function reclamations(string $id): array
    {
        $tons = [Reclamation::ACCEPTEE => 'success', Reclamation::REJETEE => 'danger'];

        return Reclamation::with('campagne')->where('etudiant_id', $id)->orderByDesc('created_at')->get()->map(fn (Reclamation $reclamation) => [
            'id' => (string) $reclamation->getKey(),
            'numero' => $reclamation->numero,
            'campagne' => $reclamation->campagne?->annee_campagne,
            'date' => $reclamation->created_at?->toDateString(),
            'motif' => $reclamation->motif,
            'statut' => self::badge([Reclamation::STATUTS[$reclamation->statut] ?? (string) $reclamation->statut, $tons[$reclamation->statut] ?? 'warning']),
            'reponse' => $reclamation->reponse,
            'traitee_le' => $reclamation->traite_at?->toDateString(),
        ])->all();
    }

    /** Lignes des procès-verbaux de délibération importés, retrouvées par le matricule. */
    private function deliberations(Etudiant $etudiant): array
    {
        $matricule = mb_strtoupper(trim((string) $etudiant->matricule));
        if ($matricule === '') {
            return [];
        }

        return ProcesVerbal::whereRaw('UPPER(TRIM(matricule)) = ?', [$matricule])->orderByDesc('annee')->orderByDesc('created_at')->get()
            ->map(fn (ProcesVerbal $pv) => [
                'id' => (string) $pv->getKey(),
                'annee' => $pv->annee,
                'filiere' => $pv->filiere,
                'niveau' => $pv->niveau,
                'rang' => $pv->rang,
                'moyenne' => $pv->moyenne,
                'credits' => $pv->credits_valides,
            ])->all();
    }

    private function sejours(string $id, Closure $url): array
    {
        $sejours = AssignationChambre::with(['campagne', 'chambre.batiment', 'chambre.cite', 'chambre.typeChambre', 'lit'])
            ->where('etudiant_id', $id)->orderByDesc('date_assignation')->orderByDesc('created_at')->get();
        $ids = $sejours->modelKeys();
        $contrats = StudentContractApproval::whereIn('assignment_id', $ids)->get()->keyBy('assignment_id');
        $rendezVous = HousingEntryAppointment::whereIn('assignment_id', $ids)->where('status', '!=', 'cancelled')->get()->keyBy('assignment_id');
        // Une sortie clôturée passe l'attribution à « annulée » : elle distingue un séjour terminé d'une attribution jamais occupée.
        $clotures = DepartureRequest::whereIn('assignation_id', $ids)->where('statut', 'cloturee')->pluck('assignation_id')->all();
        // Le contrat imprimable est celui du séjour en cours (`StudentContractService`).
        $actuel = $sejours->first(fn (AssignationChambre $sejour) => self::enCours($sejour))?->getKey();
        $chambres = $this->chambresSuccessives($ids);

        return $sejours->map(function (AssignationChambre $sejour) use ($id, $contrats, $rendezVous, $clotures, $actuel, $chambres, $url) {
            $cle = $sejour->getKey();
            $lit = $sejour->lit && (string) $sejour->lit->chambre_id === (string) $sejour->chambre_id ? (int) $sejour->lit->numero : null;
            $entree = $rendezVous->get($cle);

            return [
                'id' => (string) $cle,
                'campagne' => $sejour->campagne?->annee_campagne,
                'logement' => $this->logement($sejour->chambre, $lit),
                'type_chambre' => $sejour->chambre?->typeChambre?->name,
                'chambres' => $chambres[$cle] ?? [],
                'attribution' => $sejour->type_assignation ? $sejour->getLabelType() : null,
                'debut' => $sejour->date_assignation?->toDateString(),
                'fin' => $sejour->date_fin?->toDateString(),
                'statut' => self::badge(match (true) {
                    $sejour->statut === 'expulsion' => ['Expulsion', 'danger'],
                    $sejour->statut === 'en_attente' => ['Proposition en attente', 'warning'],
                    self::enCours($sejour) => ['En cours', 'success'],
                    $sejour->statut === 'confirmee' || in_array($cle, $clotures, true) => ['Terminé', 'info'],
                    default => ['Annulé', 'neutral'],
                }),
                'contrat_approuve_le' => $contrats->get($cle)?->approved_at?->toDateString(),
                'rendez_vous' => $entree ? collect([$entree->starts_at?->format('d/m/Y à H:i'), $entree->location])->filter()->implode(' · ') : null,
                'contrat' => $cle === $actuel ? $url('admin.etudiant.contrat', ['etudiant' => $id]) : null,
            ];
        })->all();
    }

    /**
     * Chambres successives des séjours ayant connu une réaffectation ou une permutation exécutée : la première, puis celle
     * obtenue à chaque changement. Le changement conserve l'attribution, qui ne garde donc que la dernière chambre.
     *
     * @param  list<string>  $assignations
     * @return array<string, list<array{logement: array, type_chambre: ?string, changement: ?string, date: ?string}>> par attribution
     */
    private function chambresSuccessives(array $assignations): array
    {
        $changements = Reaffectation::with(['chambreOrigine.batiment', 'chambreOrigine.cite', 'chambreOrigine.typeChambre', 'chambreTiers.batiment', 'chambreTiers.cite',
            'chambreTiers.typeChambre', 'chambreDestination.batiment', 'chambreDestination.cite', 'chambreDestination.typeChambre'])
            ->where('statut', Reaffectation::VALIDEE)->whereNotNull('execute_at')
            ->where(fn ($q) => $q->whereIn('assignation_id', $assignations)->orWhereIn('assignation_tiers_id', $assignations))
            ->orderBy('execute_at')->get();
        $lits = $changements->flatMap(fn (Reaffectation $r) => [$r->lit_origine_id, $r->lit_tiers_id, $r->lit_destination_id])->filter()->unique()->values();
        $numeros = $lits->isEmpty() ? collect() : Lit::whereKey($lits)->pluck('numero', 'id');
        $presenter = fn (?Chambre $chambre, $lit, ?Reaffectation $changement) => [
            'logement' => $this->logement($chambre, ($numero = $numeros->get($lit)) !== null ? (int) $numero : null),
            'type_chambre' => $chambre?->typeChambre?->name,
            'changement' => $changement ? (Reaffectation::TYPES[$changement->type] ?? $changement->type) : null,
            'date' => $changement?->execute_at->toDateString(),
        ];

        $chambres = [];
        foreach ($changements as $changement) {
            // Second étudiant d'une permutation : il part de sa chambre et reçoit celle du demandeur.
            foreach ([
                [$changement->assignation_id, [$changement->chambreOrigine, $changement->lit_origine_id], [$changement->chambreDestination, $changement->lit_destination_id]],
                [$changement->assignation_tiers_id, [$changement->chambreTiers, $changement->lit_tiers_id], [$changement->chambreOrigine, $changement->lit_origine_id]],
            ] as [$assignation, $depart, $arrivee]) {
                if ($assignation === null || ! in_array($assignation, $assignations, true)) {
                    continue;
                }
                $chambres[$assignation] ??= [$presenter($depart[0], $depart[1], null)];
                $chambres[$assignation][] = $presenter($arrivee[0], $arrivee[1], $changement);
            }
        }

        return $chambres;
    }

    /**
     * Loyers et paiements en une seule liste : les mois de loyer impayés, puis les paiements encaissés de tous types.
     * Tous les paiements de l'étudiant, y compris ceux d'avant l'attribution (sans cité), quelle que soit la cité affichée.
     * Une tentative non aboutie (en attente, échouée, annulée) n'est pas listée : le mois concerné reste impayé.
     */
    private function loyers(string $id, Closure $url): array
    {
        $service = app(EtudiantPaiements::class);
        $mois = collect($service->loyersDuDossier($id));
        $paiements = Paiement::deLEtudiant($id)->whereIn('statut_paiement', ['valide', 'rembourse'])
            ->orderByRaw('COALESCE(date_paiement, created_at) DESC')->get();
        $cautions = $paiements->where('type_paiement', CautionResident::TYPE)->where('statut_paiement', 'valide')
            ->map(fn (Paiement $paiement) => (string) $paiement->getKey())->all();
        $regles = $paiements->pluck('loyer_id')->merge($paiements->flatMap(fn (Paiement $paiement) => $service->clesMois($paiement->mois)))->filter();
        $presenter = fn (array $m) => [
            'id' => 'mois-'.$m['id'],
            'numero' => null,
            'date' => $m['paye'] ? $m['paye_le'] : $m['echeance'],
            'type' => ['code' => 'loyer', 'libelle' => (string) TypePaiement::libelle('loyer')],
            'mois' => $m['periode'],
            'methode' => null,
            // Mois réglé en partie : seul le reste est impayé, la part versée figure parmi les paiements.
            'montant' => $m['paye'] ? $m['montant'] : ($m['reste'] > 0 ? $m['reste'] : $m['montant']),
            'paye' => $m['paye'],
            'recu' => null,
        ];
        [$payes, $impayes] = $mois->partition('paye');
        // Loyer soldé sans paiement enregistré (reprise de données) : gardé, sinon ce mois disparaîtrait du dossier.
        $sansPaiement = $payes->reject(fn (array $m) => $regles->contains($m['id']) || $regles->contains($m['cle']));

        return [
            'reste' => (float) $mois->sum('reste'),
            'en_retard' => $mois->where('en_retard', true)->count(),
            // Encaissements validés de tous types (loyers, avances, caution…).
            'encaisse' => (float) $paiements->where('statut_paiement', 'valide')->sum('montant'),
            'lignes' => $impayes->map($presenter)->concat($paiements->toBase()->map(fn (Paiement $paiement) => [
                'id' => (string) $paiement->getKey(),
                'numero' => $paiement->numero_paiement,
                'date' => ($paiement->date_paiement ?? $paiement->created_at)?->toDateString(),
                'type' => ['code' => (string) $paiement->type_paiement, 'libelle' => $paiement->type_label],
                'mois' => $paiement->mois ? formatPaiementMois($paiement->mois, 0, true) : null,
                'methode' => collect([$paiement->methode_paiement ? $paiement->methode_label : null, $paiement->statut_paiement === 'rembourse' ? 'Remboursé' : null])
                    ->filter()->implode(' · ') ?: null,
                'montant' => (float) $paiement->montant,
                'paye' => true,
                'recu' => $url('admin.hebergement.paiements.recu', ['id' => $paiement->getKey()]),
            ])->concat($sansPaiement->map($presenter))
                // Du plus récent au plus ancien ; le même jour, la caution est le premier paiement, donc la dernière ligne.
                ->sortBy([['date', 'desc'], fn (array $a, array $b) => in_array($a['id'], $cautions, true) <=> in_array($b['id'], $cautions, true)]))
                ->values()->all(),
        ];
    }

    private function caution(string $id, User $admin, Closure $url): array
    {
        $paiements = Paiement::deLEtudiant($id)->where('type_paiement', CautionResident::TYPE)
            ->whereIn('statut_paiement', ['valide', 'rembourse'])->get();
        $total = fn (string $statut) => (float) $paiements->where('statut_paiement', $statut)->sum('montant');

        return [
            'versee' => $total('valide'),
            'remboursee' => $total('rembourse'),
            'detenue' => app(CautionResident::class)->conservee($id),
            // Dossiers de remboursement : droit propre (Paiements › Remboursement de caution).
            'remboursements' => $admin->hasPermission('hebergement.paiements.remboursements.view')
                ? RemboursementCaution::toutesCitesAutorisees()->with(['decompte' => fn ($q) => $q->toutesCitesAutorisees()])->where('etudiant_id', $id)->orderByDesc('created_at')->get()->map(function (RemboursementCaution $dossier) use ($url) {
                    $verse = $dossier->statut === RemboursementCaution::VERSE;

                    return [
                        'id' => (string) $dossier->getKey(),
                        'reference' => $dossier->reference,
                        'date' => ($dossier->date_demande ?? $dossier->created_at)?->toDateString(),
                        'statut' => self::badge([$dossier->statut_label, match ($dossier->statut) {
                            RemboursementCaution::VERSE => 'success',
                            RemboursementCaution::REJETE => 'danger',
                            RemboursementCaution::SANS_OBJET, RemboursementCaution::REPORTE => 'neutral',
                            default => 'warning',
                        }]),
                        'du' => $dossier->montantDu(),
                        'verse' => $verse ? (float) $dossier->montant_verse : null,
                        'verse_le' => $dossier->date_versement?->toDateString(),
                        'motif_rejet' => $dossier->motif_rejet,
                        'recu' => $verse ? $url('admin.hebergement.paiements.remboursements.recu', ['id' => $dossier->getKey()]) : null,
                    ];
                })->all()
                : null,
        ];
    }

    /** Note de conduite, sanctions individuelles, sanctions collectives subies pendant ses séjours et incidents. */
    private function discipline(string $id): array
    {
        $catalogue = app(CatalogueSanctions::class);
        $bilan = app(NoteConduite::class)->bilan($id);
        $presenter = fn (Sanction $sanction, ?float $points, ?string $portee = null) => [
            'id' => (string) $sanction->getKey(),
            'numero' => $sanction->numero_sanction,
            'type' => $catalogue->libelle($sanction->type),
            'portee' => $portee,
            'date' => $sanction->date_decision?->toDateString(),
            'debut' => $sanction->date_debut?->toDateString(),
            'fin' => $sanction->date_fin?->toDateString(),
            'motif' => $sanction->motif,
            'faits' => $sanction->faits_reproches,
            'points' => $points,
            'statut' => self::badge(self::STATUTS_SANCTION[$sanction->statut] ?? [ucfirst((string) $sanction->statut), 'neutral']),
        ];
        // Points réellement retirés : une sanction annulée les restitue, une sanction collective n'en retire pas.
        $individuelles = $bilan['sanctions']->toBase()->map(fn (array $ligne) => $presenter($ligne['sanction'], $ligne['compte'] ? $ligne['points'] : 0.0));
        $collectives = $this->sanctionsCollectives($id)->toBase()->map(fn (Sanction $sanction) => $presenter($sanction, null, match ($sanction->scope_type) {
            'cite' => 'Toute la cité',
            'batiment' => 'Tout le bâtiment',
            default => 'Toute la chambre',
        }));

        return [
            'note' => $bilan['note'],
            'initiale' => $bilan['initiale'],
            'sanctions' => $individuelles->concat($collectives)->sortByDesc('date')->values()->all(),
            'incidents' => DisciplinaryReport::query()->where(fn ($q) => $q->where('etudiant_id', $id)->orWhere('declarant_id', $id))
                ->orderByDesc('date_incident')->get()->map(fn (DisciplinaryReport $rapport) => [
                    'id' => (string) $rapport->getKey(),
                    'numero' => $rapport->numero_rapport,
                    'date' => $rapport->date_incident?->toDateString(),
                    // Un signalement déposé par l'étudiant porte aussi son identifiant comme étudiant : il n'est pas mis en cause.
                    'declarant' => (string) $rapport->declarant_id === $id,
                    'nature' => $rapport->nature,
                    'description' => $rapport->description,
                    'lieu' => $rapport->lieu,
                    'confidentiel' => (bool) $rapport->confidentiel,
                    'gravite' => self::badge(self::GRAVITES[$rapport->gravite] ?? [(string) $rapport->gravite, 'neutral']),
                    'statut' => self::badge(self::STATUTS_RAPPORT[$rapport->statut] ?? [(string) $rapport->statut, 'neutral']),
                    'decision' => $rapport->decision,
                ])->all(),
        ];
    }

    /** Sanctions de chambre, de bâtiment ou de cité décidées pendant un séjour de l'étudiant dans ce logement. */
    private function sanctionsCollectives(string $id): Collection
    {
        $sejours = AssignationChambre::with('chambre')->where('etudiant_id', $id)->whereIn('statut', ['confirmee', 'annulee', 'expulsion'])
            ->whereNotNull('date_assignation')->get()->filter(fn (AssignationChambre $sejour) => $sejour->chambre !== null);
        if ($sejours->isEmpty()) {
            return collect();
        }

        return Sanction::whereIn('scope_type', ['chambre', 'batiment', 'cite'])->whereNotNull('date_decision')
            ->whereIn('cite_id', $sejours->pluck('chambre.cite_id')->filter()->unique()->values())->get()
            ->filter(fn (Sanction $sanction) => $sejours->contains(function (AssignationChambre $sejour) use ($sanction) {
                $vise = match ($sanction->scope_type) {
                    'chambre' => (string) $sanction->chambre_id === (string) $sejour->chambre_id,
                    'batiment' => (string) $sanction->batiment_id === (string) $sejour->chambre->batiment_id,
                    default => (string) $sanction->cite_id === (string) $sejour->chambre->cite_id,
                };

                return $vise && $sanction->date_decision->gte($sejour->date_assignation->copy()->startOfDay())
                    && (! $sejour->date_fin || $sanction->date_decision->lte($sejour->date_fin));
            }));
    }

    /** Demandes d'absence, y compris celles supprimées par l'administration. */
    private function absences(string $id, Closure $url): array
    {
        return AbsenceEtudiant::withTrashed()->where('etudiant_id', $id)->orderByDesc('date_depart')->get()->map(function (AbsenceEtudiant $absence) use ($url) {
            $statut = AbsenceService::statut($absence->statut);

            return [
                'id' => (string) $absence->getKey(),
                'numero' => $absence->numero,
                'depart' => $absence->date_depart->format('d/m/Y à H:i'),
                'retour' => $absence->date_retour->format('d/m/Y à H:i'),
                'duree' => $absence->duree(),
                'motif' => $absence->motif,
                'statut' => self::badge($absence->trashed() ? ['Supprimée', 'neutral'] : [$statut['libelle'], $statut['ton']]),
                'commentaire' => $absence->trashed() ? $absence->motif_suppression : $absence->commentaire_decision,
                'fiche' => $absence->trashed() ? null : $url('admin.hebergement.absences.fiche', $absence->getKey()),
            ];
        })->all();
    }

    /** Réaffectations et permutations, comme demandeur ou comme second étudiant. */
    private function reaffectations(string $id): array
    {
        $service = app(ReaffectationService::class);

        return Reaffectation::with(['etudiant', 'tiers', 'chambreOrigine.batiment', 'chambreOrigine.cite', 'chambreTiers.batiment', 'chambreTiers.cite',
            'chambreDestination.batiment', 'chambreDestination.cite'])
            ->where(fn ($q) => $q->where('etudiant_id', $id)->orWhere('etudiant_tiers_id', $id))->orderByDesc('created_at')->get()
            ->map(function (Reaffectation $reaffectation) use ($id, $service) {
                $demandeur = (string) $reaffectation->etudiant_id === $id;
                $permutation = $reaffectation->type === Reaffectation::PERMUTATION;
                $statut = ReaffectationService::statut($reaffectation->statut);

                return [
                    'id' => (string) $reaffectation->getKey(),
                    'numero' => $reaffectation->numero,
                    'date' => $reaffectation->created_at?->toDateString(),
                    'type' => Reaffectation::TYPES[$reaffectation->type] ?? $reaffectation->type,
                    'motif' => ReaffectationService::libelleMotif($reaffectation),
                    'depart' => $service->libelleChambre($demandeur ? $reaffectation->chambreOrigine : $reaffectation->chambreTiers),
                    // Chambre obtenue, ou chambre demandée tant que la permutation n'est pas décidée.
                    'arrivee' => $service->libelleChambre(match (true) {
                        ! $demandeur => $reaffectation->chambreOrigine,
                        $reaffectation->statut === Reaffectation::VALIDEE => $reaffectation->chambreDestination,
                        default => $permutation ? $reaffectation->chambreTiers : null,
                    }),
                    'avec' => $permutation ? ($demandeur ? $reaffectation->tiers : $reaffectation->etudiant)?->name : null,
                    'statut' => self::badge([$statut['libelle'], $statut['ton']]),
                    'commentaire' => $reaffectation->commentaire_decision,
                ];
            })->all();
    }

    private function maintenance(string $id, Closure $url): array
    {
        return OrdreTravail::where('etudiant_id', $id)->orderByDesc('created_at')->get()->map(fn (OrdreTravail $ordre) => [
            'id' => (string) $ordre->getKey(),
            'numero' => $ordre->numero_ot,
            'date' => $ordre->created_at?->toDateString(),
            'titre' => $ordre->titre ?: EtudiantChambre::libelleCategorie((string) $ordre->categorie),
            'categorie' => EtudiantChambre::libelleCategorie((string) $ordre->categorie),
            'priorite' => self::badge(self::PRIORITES[$ordre->priorite] ?? [(string) $ordre->priorite, 'neutral']),
            'statut' => self::badge(EtudiantChambre::STATUTS_SIGNALEMENT[$ordre->statut] ?? [(string) $ordre->statut, 'neutral']),
            'resolu_le' => $ordre->date_resolution?->toDateString(),
            'url' => $url('admin.hebergement.maintenance.show', $ordre->getKey()),
        ])->all();
    }

    /** États des lieux (entrée, sortie) et demandes de sortie avec leur décompte. */
    private function sorties(string $id, Closure $url): array
    {
        return [
            'etats' => EtatDesLieux::with(['chambre', 'batiment', 'cite'])->where('id_etudiant', $id)
                ->orderByDesc('date_etat')->orderByDesc('created_at')->get()->map(fn (EtatDesLieux $etat) => [
                    'id' => (string) $etat->getKey(),
                    'type' => $etat->type_etat === 'entree' ? 'Entrée' : 'Sortie',
                    'date' => $etat->date_etat?->toDateString(),
                    'logement' => ['residence' => $etat->cite?->name, 'batiment' => $etat->batiment?->name, 'chambre' => $etat->chambre?->numero_chambre, 'lit' => null],
                    'observation' => $etat->observation_generale,
                    'pdf' => $url('admin.hebergement.depart_etat_des_lieux.edl.pdf', $etat->getKey()),
                ])->all(),
            'demandes' => DepartureRequest::with(['chambre.batiment', 'chambre.cite', 'settlement'])->where('etudiant_id', $id)
                ->orderByDesc('date_demande')->orderByDesc('created_at')->get()->map(fn (DepartureRequest $depart) => [
                    'id' => (string) $depart->getKey(),
                    'date' => $depart->date_demande?->toDateString(),
                    'sortie' => $depart->date_sortie_prevue?->toDateString(),
                    'logement' => $this->logement($depart->chambre),
                    'motif' => EtudiantDemandes::MOTIFS_SORTIE[$depart->motif] ?? ($depart->motif ? ucfirst(str_replace('_', ' ', $depart->motif)) : null),
                    'statut' => self::badge(match (true) {
                        $depart->statut === 'cloturee' => ['Sortie effectuée', 'info'],
                        $depart->statut === 'annulee' => [$depart->decision === 'refusee' ? 'Refusée' : 'Annulée', 'danger'],
                        $depart->decision === 'approuvee' => ['Approuvée', 'success'],
                        default => ['En attente', 'warning'],
                    }),
                    'motif_decision' => $depart->motif_decision,
                    'decompte' => $depart->settlement ? [
                        'retenues' => (float) $depart->settlement->total_retenues,
                        'a_restituer' => (float) $depart->settlement->caution_a_restituer,
                        'solde_debiteur' => (float) $depart->settlement->solde_debiteur,
                        'pdf' => $url('admin.hebergement.depart_etat_des_lieux.settlement.pdf', $depart->getKey()),
                    ] : null,
                ])->all(),
        ];
    }

    private function logement(?Chambre $chambre, ?int $lit = null): array
    {
        return ['residence' => $chambre?->cite?->name, 'batiment' => $chambre?->batiment?->name, 'chambre' => $chambre?->numero_chambre, 'lit' => $lit];
    }

    /** @param  array{0: string, 1: string}|null  $badge  libellé et variante du badge */
    private static function badge(?array $badge): ?array
    {
        return $badge ? ['libelle' => $badge[0], 'ton' => $badge[1]] : null;
    }
}
