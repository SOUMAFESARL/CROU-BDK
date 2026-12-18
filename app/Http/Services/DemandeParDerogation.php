<?php

namespace App\Http\Services;

use App\Http\Requests\DemandeDerogationAdmissionRequest;
use App\Http\Requests\DemandeDerogationReadmissionRequest;
use App\Http\Services\Eligibilite\ConformiteDemande;
use App\Http\Services\Eligibilite\CriteresCampagne;
use App\Http\Services\Eligibilite\RecevabiliteDemandes;
use App\Http\Services\Eligibilite\ResultatsAdmission;
use App\Http\Services\Eligibilite\VerrouListeProvisoire;
use App\Models\AdmissionDerogation;
use App\Models\AssignationChambre;
use App\Models\BeneficiaireLienDerogation;
use App\Models\Campagne;
use App\Models\DemandeEtudiant;
use App\Models\DepartureRequest;
use App\Models\Etudiant;
use App\Models\LienDemandeDerogation;
use App\Models\User;
use App\Repositories\DemandeRepository;
use App\Repositories\DocumentEtudiantRepository;
use App\Repositories\Interfaces\DocumentEtudiantRepositoryInterface;
use App\Services\AdminAccess;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Demande par dérogation (docs/notes/demande-par-derogation.md) : un étudiant qui n'a déposé aucune demande est intégré
 * à une campagne après la clôture des dépôts. La demande est saisie par un agent (même formulaire que l'admission ou la
 * réadmission) ou par l'étudiant depuis un lien temporaire (un ou plusieurs étudiants, désignés par matricule ou numéro
 * de table) ; le motif de la dérogation est toujours celui de l'agent.
 *
 * Sa destination dépend du niveau atteint par son volet (`etape`) au moment où elle est enregistrée :
 * - `provisoire` (dépôts clos, liste provisoire pas encore approuvée) : en tête de la liste provisoire, badge « Par
 *   dérogation » ; la commission la valide ou la rejette ;
 * - `commission` (liste approuvée en commission, pas encore publiée) : liste définitive, « Demandes validées », hors
 *   classement ; la publication l'admet à loger ;
 * - `publiee` (liste définitive publiée) : « Admis à loger » sur-le-champ et résultat « admis ».
 *
 * Tant que les dépôts sont ouverts (`ouverte`), l'étudiant dépose lui-même : aucune demande par dérogation.
 * Aucune chambre n'est réservée : les règles d'attribution et de capacité restent applicables.
 */
class DemandeParDerogation
{
    public const OUVERTE = 'ouverte';

    public const PROVISOIRE = 'provisoire';

    public const COMMISSION = 'commission';

    public const PUBLIEE = 'publiee';

    public const INDISPONIBLE = 'indisponible';

    /** Niveaux auxquels une demande par dérogation (ou une dérogation tardive) est possible. */
    public const ETAPES_POSSIBLES = [self::PROVISOIRE, self::COMMISSION, self::PUBLIEE];

    /** Type de la dérogation enregistrée (`admission_derogations.type`) ; le bouton « Déroger » : `recevabilite`. */
    public const TYPE = 'integration';

    /** Préfixe des routes de la demande par dérogation (routes/admin.php). */
    public const ROUTES = 'admin.hebergement.campagnes_admission.demandes_derogation.';

    /** Durée de validité d'un lien, en heures : par défaut, puis bornes. */
    public const DUREE_DEFAUT = 72;

    public const DUREE_MIN = 1;

    public const DUREE_MAX = 720;

    /** Nombre maximal d'étudiants (matricules ou numéros de table) pour un même lien. */
    public const MAX_BENEFICIAIRES = 200;

    /** Matricule ou numéro de table, une fois normalisé (`normaliser`) : lettres, chiffres, « - », « / », « . ». */
    public const FORMAT_IDENTIFIANT = '/^[A-Z0-9][A-Z0-9\-\/.]{1,49}$/';

    /** Clé de session des étudiants identifiés sur un lien (id du lien → id du bénéficiaire). */
    private const SESSION_LIENS = 'demandes_derogation_identifiees';

    /** Clé de session des saisies préparées par un agent (fenêtre « Demande par dérogation » → formulaire). */
    private const SESSION = 'demandes_derogation';

    /** Validité d'une saisie préparée, en heures. */
    private const DUREE_SAISIE = 8;

    public const DESTINATIONS = [
        self::PROVISOIRE => 'La demande ira en tête de la liste provisoire, avec le badge « Par dérogation » : la commission la validera ou la rejettera comme les autres.',
        self::COMMISSION => 'La liste provisoire est approuvée en commission : la demande ira directement dans la liste définitive (Demandes validées), hors classement. Elle sera admise à loger à la publication.',
        self::PUBLIEE => 'La liste définitive est publiée : la demande sera admise à loger sur-le-champ (paiement, puis attribution d’une chambre) et ajoutée aux résultats publiés.',
    ];

    public const OBSTACLES = [
        self::OUVERTE => 'Les dépôts sont encore ouverts : l’étudiant dépose lui-même sa demande.',
        self::INDISPONIBLE => 'Cette campagne n’accepte pas de demande par dérogation (campagne planifiée, annulée ou pas encore ouverte).',
    ];

    public const LIBELLES_VOLETS = ['admission' => 'Admission', 'readmission' => 'Réadmission'];

    public function __construct(private CriteresCampagne $criteres) {}

    // ---------------------------------------------------------------------------------------------------------------
    // Niveau du volet
    // ---------------------------------------------------------------------------------------------------------------

    /** Niveau atteint par le volet de la campagne : `ouverte`, `provisoire`, `commission`, `publiee` ou `indisponible`. */
    public function etape(Campagne $campagne, string $volet): string
    {
        if ($campagne->trashed() || in_array($campagne->statut, ['planifiee', 'annulee'], true)) {
            return self::INDISPONIBLE;
        }
        // Liste définitive publiée : possible même si la campagne est terminée.
        if ($this->publiee($campagne, $volet)) {
            return self::PUBLIEE;
        }
        if ($campagne->statut !== 'active') {
            return self::INDISPONIBLE;
        }
        // Verrou relu à chaque appel : il garde en cache les volets clôturés.
        if (in_array($volet, app(VerrouListeProvisoire::class)->voletsClotures((string) $campagne->getKey()), true)) {
            return self::COMMISSION;
        }
        if (Campagne::depotsAdmissionOuverts()->whereKey($campagne->getKey())->exists()) {
            return self::OUVERTE;
        }
        if ($campagne->periode_debut && today()->lt($campagne->periode_debut)) {
            return self::INDISPONIBLE;
        }

        return self::PROVISOIRE;
    }

    /** La liste définitive (« Demandes validées ») du volet est publiée pour la campagne. */
    public function publiee(Campagne $campagne, string $volet): bool
    {
        return Schema::hasTable('publication_liste_definitive') && DB::table('publication_liste_definitive')
            ->where('campagne_id', (string) $campagne->getKey())->where('volet', $volet)->where('liste', 'validees')->exists();
    }

    /** @return array<string, string> niveau par volet ouvert par la campagne */
    public function volets(Campagne $campagne): array
    {
        return collect(array_keys(array_filter($this->criteres->volets($campagne))))
            ->mapWithKeys(fn (string $volet) => [$volet => $this->etape($campagne, $volet)])->all();
    }

    /** Au moins un volet de la campagne accepte une demande par dérogation. */
    public function disponible(Campagne $campagne): bool
    {
        return array_intersect($this->volets($campagne), self::ETAPES_POSSIBLES) !== [];
    }

    /** Volet de la demande (admission ou réadmission), calculé comme pour les listes. */
    public function voletDemande(DemandeEtudiant $demande): string
    {
        return $this->criteres->voletsDemandes([$demande])[(string) $demande->etudiant_id] ?? 'admission';
    }

    /**
     * Fenêtre « Demande par dérogation » de la liste des demandes : volets et destination, liens envoyés, actions
     * permises. Chaque bouton suit l'accès à sa route (`AdminAccess`, config/admin_permissions.php : droit du rôle et
     * module actif) : « Je saisis la demande » (`preparer`), « Générer un lien » (`liens.store`), « Liens envoyés »
     * (`liens.store`), « Annuler » un lien (`liens.destroy`). Null si aucune des deux actions n'est permise, ou tant
     * qu'aucun volet ne l'accepte (dépôts ouverts).
     */
    public function contexte(Campagne $campagne, ?User $admin): ?array
    {
        $acces = app(AdminAccess::class);
        $route = fn (string $nom) => $acces->allows($admin, self::ROUTES.$nom);
        $saisir = $route('preparer') && $route('create') && $route('store');
        $lien = $route('liens.store');
        if ((! $saisir && ! $lien) || ! $this->disponible($campagne)) {
            return null;
        }
        $recevabilite = app(RecevabiliteDemandes::class);

        return [
            'campagne' => ['id' => (string) $campagne->getKey(), 'libelle' => collect([$campagne->libelle ?: 'Campagne', $campagne->annee_campagne])->filter()->implode(' · ')],
            'volets' => collect($this->volets($campagne))->map(function (string $etape, string $volet) use ($campagne, $recevabilite) {
                $possible = in_array($etape, self::ETAPES_POSSIBLES, true);
                // Après l'approbation : avertissement (sans blocage) quand les places du volet sont toutes prises.
                $places = $possible && $etape !== self::PROVISOIRE ? $recevabilite->placesLibres($campagne, $volet) : null;

                return [
                    'value' => $volet,
                    'label' => self::LIBELLES_VOLETS[$volet] ?? $volet,
                    'etape' => $etape,
                    'destination' => $possible ? self::DESTINATIONS[$etape] : null,
                    'obstacle' => $possible ? null : (self::OBSTACLES[$etape] ?? self::OBSTACLES[self::INDISPONIBLE]),
                    'avertissement' => $places === 0 ? 'Les places de ce volet sont toutes attribuées : la demande s’ajoutera au-delà des places prévues.' : null,
                ];
            })->values()->all(),
            'liens' => $lien ? $this->liens($campagne, $route('liens.destroy')) : [],
            'urls' => [
                'preparer' => $saisir ? route(self::ROUTES.'preparer') : null,
                'lien' => $lien ? route(self::ROUTES.'liens.store') : null,
                // Recherche des anciens résidents (réadmission) ; sans elle, le type « Réadmission » n'est pas proposé.
                'etudiants' => $route('etudiants') ? route(self::ROUTES.'etudiants', ['campagne' => (string) $campagne->getKey()]) : null,
            ],
            'duree' => ['defaut' => self::DUREE_DEFAUT, 'min' => self::DUREE_MIN, 'max' => self::DUREE_MAX],
            'etudiantsMax' => self::MAX_BENEFICIAIRES,
        ];
    }

    // ---------------------------------------------------------------------------------------------------------------
    // Étudiants
    // ---------------------------------------------------------------------------------------------------------------

    /**
     * Anciens résidents proposés pour une réadmission par dérogation : séjour précédent clôturé, aucune demande pour la
     * campagne, aucune chambre proposée, réservée ou occupée. Recherche par nom, matricule ou téléphone.
     *
     * @return list<array{id: string, nom: string, matricule: ?string}>
     */
    public function anciensResidents(Campagne $campagne, string $recherche): array
    {
        $terme = '%'.addcslashes(trim($recherche), '%_\\').'%';

        return $this->requeteAnciensResidents($campagne)
            ->when(trim($recherche) !== '', fn ($q) => $q->where(fn ($q) => $q->where('name', 'like', $terme)
                ->orWhere('matricule', 'like', $terme)->orWhere('telephone1', 'like', $terme)))
            ->orderBy('name')->limit(20)->get(['id_etudiant', 'name', 'matricule'])
            ->map(fn (Etudiant $etudiant) => [
                'id' => (string) $etudiant->getKey(),
                'nom' => (string) $etudiant->name,
                'matricule' => filled($etudiant->matricule) ? (string) $etudiant->matricule : null,
            ])->values()->all();
    }

    /**
     * Ancien résident à réadmettre désigné par son matricule ou par le numéro de table d'une de ses demandes ; null si
     * aucun ne correspond, ValidationException (clé `identifiants`) si le numéro désigne plusieurs comptes.
     */
    public function ancienResidentPar(Campagne $campagne, string $identifiant): ?Etudiant
    {
        $trouves = $this->requeteAnciensResidents($campagne)->where(fn ($q) => $this->filtrerParNumero($q, self::normaliser($identifiant)))
            ->limit(2)->get();
        if ($trouves->count() > 1) {
            $this->invalide('identifiants', $identifiant.' : ce numéro correspond à plusieurs comptes. Utilisez « Je saisis la demande ».');
        }

        return $trouves->first();
    }

    /** Anciens résidents : séjour clôturé, aucune demande pour la campagne, aucune chambre mobilisée. */
    private function requeteAnciensResidents(Campagne $campagne)
    {
        $avecDepart = Schema::hasTable('departure_requests')
            ? DepartureRequest::query()->select('etudiant_id')->where('statut', 'cloturee') : null;

        return Etudiant::query()
            ->where(fn ($q) => $q->whereRaw('LOWER(statut_inscription) = ?', ['archivee'])
                ->when($avecDepart, fn ($q) => $q->orWhereIn('id_etudiant', $avecDepart)))
            ->whereNotIn('id_etudiant', DemandeEtudiant::query()->select('etudiant_id')->where('campagne_id', (string) $campagne->getKey()))
            ->whereNotIn('id_etudiant', AssignationChambre::query()->select('etudiant_id')->mobilisantPlace());
    }

    /** Étudiants (requête sur `etudiants`) dont le matricule, ou le numéro de table d'une demande, est ce numéro normalisé. */
    private function filtrerParNumero($requete, string $numero)
    {
        $parTable = Schema::hasColumn('demande', 'num_table_bac')
            ? DemandeEtudiant::query()->select('etudiant_id')->whereRaw("UPPER(REPLACE(num_table_bac, ' ', '')) = ?", [$numero]) : null;

        return $requete->whereRaw("UPPER(REPLACE(matricule, ' ', '')) = ?", [$numero])
            ->when($parTable, fn ($q) => $q->orWhereIn('id_etudiant', $parTable));
    }

    /** Contrôles communs sur l'étudiant intégré ; ValidationException (clé `etudiant`) si l'intégration est impossible. */
    public function verifierEtudiant(Etudiant $etudiant, Campagne $campagne, string $volet): void
    {
        $id = (string) $etudiant->getKey();
        if (DemandeEtudiant::where('etudiant_id', $id)->where('campagne_id', (string) $campagne->getKey())->exists()) {
            $this->invalide('etudiant', 'L’étudiant a déjà une demande pour cette campagne : ouvrez sa fiche et utilisez « Déroger ».');
        }
        if (AssignationChambre::where('etudiant_id', $id)->mobilisantPlace()->exists()) {
            $this->invalide('etudiant', 'L’étudiant a déjà une chambre proposée, réservée ou occupée.');
        }
        if ($volet === 'readmission' && strtolower((string) $etudiant->statut_inscription) !== 'archivee'
            && ! (Schema::hasTable('departure_requests') && DepartureRequest::where('etudiant_id', $id)->where('statut', 'cloturee')->exists())) {
            $this->invalide('etudiant', 'La réadmission concerne les étudiants dont le séjour précédent est clôturé.');
        }
        if ($volet === 'admission' && app(NouvelleDemandeService::class)->estDejaResident($etudiant)) {
            $this->invalide('etudiant', 'Cet étudiant a déjà été logé par le CROU : choisissez une demande de réadmission.');
        }
        app(DisciplinaryImpactService::class)->verifier($etudiant);
    }

    // ---------------------------------------------------------------------------------------------------------------
    // Saisie par un agent
    // ---------------------------------------------------------------------------------------------------------------

    /**
     * Prépare la saisie d'une demande par un agent (fenêtre « Demande par dérogation ») : campagne, volet, ancien résident
     * (réadmission) et motif sont gardés en session le temps de remplir le formulaire.
     *
     * @return string clé de la saisie
     */
    public function preparerSaisie(User $agent, Campagne $campagne, string $volet, ?Etudiant $etudiant, string $motif): string
    {
        $this->verifierDemande($campagne, $volet, $etudiant);
        $cle = (string) Str::uuid();
        $saisies = collect(session(self::SESSION, []))
            ->filter(fn (array $saisie) => ($saisie['expire'] ?? 0) > now()->timestamp)->all();
        $saisies[$cle] = [
            'campagne' => (string) $campagne->getKey(), 'volet' => $volet, 'etudiant' => $etudiant ? (string) $etudiant->getKey() : null,
            'motif' => $this->motif($motif), 'agent' => (string) $agent->getKey(), 'expire' => now()->addHours(self::DUREE_SAISIE)->timestamp,
        ];
        session([self::SESSION => $saisies]);

        return $cle;
    }

    /** Saisie préparée par l'agent connecté ; null si elle n'existe plus (expirée, déjà enregistrée, autre agent). */
    public function saisie(string $cle, User $agent): ?array
    {
        $saisie = session(self::SESSION.'.'.$cle);

        return is_array($saisie) && ($saisie['expire'] ?? 0) > now()->timestamp && $saisie['agent'] === (string) $agent->getKey()
            ? $saisie : null;
    }

    public function oublierSaisie(string $cle): void
    {
        session()->forget(self::SESSION.'.'.$cle);
    }

    // ---------------------------------------------------------------------------------------------------------------
    // Liens envoyés aux étudiants
    // ---------------------------------------------------------------------------------------------------------------

    /** Matricule ou numéro de table comparable : majuscules, sans espace. */
    public static function normaliser(string $identifiant): string
    {
        return mb_strtoupper((string) preg_replace('/\s+/u', '', $identifiant));
    }

    /**
     * Crée un lien temporaire pour un ou plusieurs étudiants, désignés par leur matricule ou leur numéro de table : chacun
     * le donne avant d'ouvrir le formulaire et dépose une demande. Réadmission : chaque numéro doit désigner un ancien
     * résident à réadmettre. Le jeton n'est rendu qu'ici : seule son empreinte est enregistrée.
     *
     * @param  list<string>  $identifiants
     * @return array{lien: LienDemandeDerogation, url: string, identifiants: list<string>}
     */
    public function creerLien(User $agent, Campagne $campagne, string $volet, array $identifiants, string $motif, int $heures): array
    {
        $this->verifierVolet($campagne, $volet);
        $numeros = collect($identifiants)->map(fn ($numero) => self::normaliser((string) $numero))->filter()->unique()->values();
        if ($numeros->isEmpty()) {
            $this->invalide('identifiants', 'Saisissez le matricule ou le numéro de table de l’étudiant.');
        }
        if ($numeros->count() > self::MAX_BENEFICIAIRES) {
            $this->invalide('identifiants', 'Un lien ne peut pas concerner plus de '.self::MAX_BENEFICIAIRES.' étudiants.');
        }
        $invalides = $numeros->reject(fn (string $numero) => preg_match(self::FORMAT_IDENTIFIANT, $numero));
        if ($invalides->isNotEmpty()) {
            $this->invalide('identifiants', 'Numéro non valide : '.$invalides->implode(', ').' (lettres, chiffres, « - », « / » ou « . »).');
        }
        $etudiants = $volet === 'readmission' ? $this->anciensResidentsDesNumeros($campagne, $numeros->all()) : [];
        if ($volet === 'admission') {
            $this->verifierNumerosAdmission($campagne, $numeros->all());
        }
        $motif = $this->motif($motif);
        $heures = max(self::DUREE_MIN, min(self::DUREE_MAX, $heures));
        $jeton = Str::random(48);

        $lien = DB::transaction(function () use ($agent, $campagne, $volet, $numeros, $etudiants, $motif, $heures, $jeton) {
            $lien = LienDemandeDerogation::create([
                'campagne_id' => (string) $campagne->getKey(), 'volet' => $volet,
                'plusieurs' => $numeros->count() > 1,
                'motif' => $motif, 'jeton' => LienDemandeDerogation::empreinte($jeton),
                'expire_at' => now()->addHours($heures),
                'cree_par' => (string) $agent->getKey(), 'cree_par_nom' => $agent->name ?? (string) $agent->getKey(),
            ]);
            foreach ($numeros as $numero) {
                $lien->beneficiaires()->create(['identifiant' => $numero, 'etudiant_id' => $etudiants[$numero] ?? null]);
            }

            return $lien;
        });

        return ['lien' => $lien, 'url' => route('etudiant.demande_derogation', ['jeton' => $jeton]), 'identifiants' => $numeros->all()];
    }

    /**
     * Réadmission : ancien résident de chaque numéro (id par numéro), contrôlé comme pour une saisie ; ValidationException
     * (clé `identifiants`) qui cite les numéros refusés.
     *
     * @param  list<string>  $numeros
     * @return array<string, string>
     */
    private function anciensResidentsDesNumeros(Campagne $campagne, array $numeros): array
    {
        $trouves = [];
        $erreurs = [];
        foreach ($numeros as $numero) {
            $etudiant = $this->ancienResidentPar($campagne, $numero);
            if (! $etudiant) {
                $erreurs[] = $numero.' : aucun ancien résident à réadmettre (séjour clôturé, sans demande ni chambre pour cette campagne).';

                continue;
            }
            try {
                $this->verifierEtudiant($etudiant, $campagne, 'readmission');
                $trouves[$numero] = (string) $etudiant->getKey();
            } catch (ValidationException $e) {
                $erreurs[] = $numero.' : '.collect($e->errors())->flatten()->first();
            }
        }
        if ($erreurs !== []) {
            $this->invalide('identifiants', implode(' ', $erreurs));
        }

        return $trouves;
    }

    /**
     * Admission : aucun numéro ne doit désigner un étudiant qui a déjà une demande pour la campagne (« Déroger » sur sa
     * fiche) ; ValidationException (clé `identifiants`) sinon.
     *
     * @param  list<string>  $numeros
     */
    private function verifierNumerosAdmission(Campagne $campagne, array $numeros): void
    {
        $deja = collect($numeros)->filter(fn (string $numero) => DemandeEtudiant::where('campagne_id', (string) $campagne->getKey())
            ->whereIn('etudiant_id', $this->filtrerParNumero(Etudiant::query()->select('id_etudiant'), $numero))->exists());
        if ($deja->isNotEmpty()) {
            $this->invalide('identifiants', 'Déjà une demande pour cette campagne : '.$deja->implode(', ').'. Ouvrez la fiche de l’étudiant et utilisez « Déroger ».');
        }
    }

    /**
     * L'étudiant donne son matricule ou son numéro de table sur la page du lien : il doit figurer parmi ceux du lien et
     * n'avoir pas encore servi. Le bénéficiaire est gardé en session le temps de remplir le formulaire.
     */
    public function identifier(LienDemandeDerogation $lien, string $saisie): BeneficiaireLienDerogation
    {
        $numero = self::normaliser($saisie);
        $beneficiaire = $numero === '' ? null : $lien->beneficiaires()->where('identifiant', $numero)->first();
        if (! $beneficiaire) {
            $this->invalide('identifiant', 'Ce numéro ne figure pas parmi ceux autorisés pour ce lien. Vérifiez votre matricule ou votre numéro de table.');
        }
        if ($beneficiaire->utilise_at) {
            $this->invalide('identifiant', 'Une demande a déjà été déposée avec ce numéro. Contactez le service Logement du CROU pour toute question.');
        }
        session([self::SESSION_LIENS.'.'.$lien->getKey() => (string) $beneficiaire->getKey()]);

        return $beneficiaire;
    }

    /** Bénéficiaire identifié sur ce lien dans la session (et pas encore utilisé), sinon null. */
    public function beneficiaireIdentifie(LienDemandeDerogation $lien): ?BeneficiaireLienDerogation
    {
        $id = session(self::SESSION_LIENS.'.'.$lien->getKey());

        return is_string($id) ? $lien->beneficiaires()->whereKey($id)->whereNull('utilise_at')->first() : null;
    }

    public function oublierIdentification(LienDemandeDerogation $lien): void
    {
        session()->forget(self::SESSION_LIENS.'.'.$lien->getKey());
    }

    /**
     * Lien d'un jeton, s'il est encore utilisable ; sinon ValidationException (clé `lien`) avec la raison.
     */
    public function lienUtilisable(string $jeton, bool $verrouiller = false): LienDemandeDerogation
    {
        $lien = Schema::hasTable('liens_demande_derogation')
            ? LienDemandeDerogation::where('jeton', LienDemandeDerogation::empreinte($jeton))->when($verrouiller, fn ($q) => $q->lockForUpdate())->first()
            : null;
        $message = match ($lien?->statut()) {
            null => 'Ce lien n’est pas valide. Vérifiez qu’il a été copié en entier, ou contactez le service Logement du CROU.',
            'utilise' => 'Ce lien a déjà servi : votre demande a été enregistrée. Contactez le service Logement du CROU pour toute question.',
            'revoque' => 'Ce lien a été annulé par le service Logement du CROU.',
            'expire' => 'Ce lien a expiré. Demandez un nouveau lien au service Logement du CROU.',
            default => null,
        };
        if ($message === null && (! $lien->campagne || ! in_array($this->etape($lien->campagne, $lien->volet), self::ETAPES_POSSIBLES, true))) {
            $message = 'Cette campagne n’accepte plus de demande par dérogation. Contactez le service Logement du CROU.';
        }
        if ($message !== null) {
            $this->invalide('lien', $message);
        }

        return $lien;
    }

    public function revoquer(User $agent, string $id): LienDemandeDerogation
    {
        $lien = LienDemandeDerogation::findOrFail($id);
        if ($lien->statut() !== 'en_attente') {
            $this->invalide('lien', 'Ce lien n’est plus en attente : il ne peut pas être annulé.');
        }
        $lien->update(['revoque_at' => now(), 'revoque_par' => (string) $agent->getKey()]);

        return $lien;
    }

    /**
     * Liens de la campagne, le plus récent d'abord (30 au plus).
     *
     * @return list<array<string, mixed>>
     */
    public function liens(Campagne $campagne, bool $annulation = true): array
    {
        if (! Schema::hasTable('liens_demande_derogation')) {
            return [];
        }

        $avecBeneficiaires = Schema::hasTable('liens_demande_derogation_beneficiaires');

        return LienDemandeDerogation::where('campagne_id', (string) $campagne->getKey())
            ->when($avecBeneficiaires, fn ($q) => $q->with('beneficiaires'))->latest()->limit(30)->get()
            ->map(fn (LienDemandeDerogation $lien) => [
                'id' => (string) $lien->getKey(),
                // Matricules ou numéros de table autorisés, et nombre de demandes déjà déposées.
                'identifiants' => $avecBeneficiaires && $lien->beneficiaires->isNotEmpty()
                    ? $lien->beneficiaires->pluck('identifiant')->values()->all() : array_values(array_filter([$lien->destinataire_nom])),
                'deposees' => $avecBeneficiaires && $lien->beneficiaires->isNotEmpty()
                    ? $lien->beneficiaires->whereNotNull('utilise_at')->count() : ($lien->utilise_at ? 1 : 0),
                'volet' => self::LIBELLES_VOLETS[$lien->volet] ?? $lien->volet,
                'statut' => $lien->statut(),
                'expire_at' => $lien->expire_at->format('Y-m-d H:i'),
                'cree_par' => $lien->cree_par_nom,
                'created_at' => $lien->created_at?->format('Y-m-d H:i'),
                // Bouton « Annuler » : lien encore en attente et accès à la route d'annulation.
                'url_revoquer' => $annulation && $lien->statut() === 'en_attente'
                    ? route(self::ROUTES.'liens.destroy', $lien->getKey()) : null,
            ])->values()->all();
    }

    // ---------------------------------------------------------------------------------------------------------------
    // Dépôt
    // ---------------------------------------------------------------------------------------------------------------

    /**
     * Dépôt d'une demande d'admission par dérogation (formulaire de la demande d'admission) : compte existant reconnu
     * (e-mail et matricule) ou nouvelle fiche, demande, pièces, puis dérogation et placement selon le niveau du volet.
     *
     * @param  array{campagne: Campagne, motif: string, auteur_id: ?string, auteur_nom: string, lien: ?LienDemandeDerogation, beneficiaire?: ?BeneficiaireLienDerogation}  $origine
     * @return array{demande: DemandeEtudiant, etudiant: Etudiant, etape: string}
     */
    public function deposerAdmission(DemandeDerogationAdmissionRequest $request, array $origine): array
    {
        $this->verifierNumeroFormulaire($request, $origine['beneficiaire'] ?? null);
        $documents = app(DocumentEtudiantRepositoryInterface::class);
        $pieces = $documents->stockerPieces(array_intersect_key($request->allFiles(), $request->validated()));

        try {
            return DB::transaction(function () use ($request, $origine, $documents, $pieces) {
                $campagne = $this->campagneVerrouillee($origine);
                $existant = $request->compteExistant();
                if ($existant) {
                    $etudiant = Etudiant::whereKey($existant->getKey())->lockForUpdate()->firstOrFail();
                    $this->verifierEtudiant($etudiant, $campagne, 'admission');
                } else {
                    $creation = app(EtudiantService::class)->creerDossier($request);
                    if (! $creation['success']) {
                        $this->invalide('dossier', $creation['message']);
                    }
                    $etudiant = $creation['data'];
                    $etudiant->update($request->only(['nom', 'prenoms']));
                }

                $demande = app(DemandeRepository::class)->create([
                    ...$request->only(['niveau_precedent', 'niveau', 'filiere', 'cas_social', 'boursier', 'ville_bac', 'num_table_bac', 'type_bac']),
                    'save_as_draft' => false,
                    'id_etudiant' => $etudiant->getKey(),
                    'id_campagne' => $campagne->getKey(),
                    'annee_academique_actuel' => $campagne->annee_campagne,
                    'annee_academique_precedent' => $request->input('annee_academique_precedent'),
                    'moyenne' => $request->input('moyenne'),
                    'credit_valider' => $request->input('credit_valider'),
                ]);
                $documents->enregistrerPieces($pieces, $etudiant->getKey(), $campagne->getKey());
                $etudiant->update(['statut_inscription' => 'demande'] + ($existant && blank($etudiant->email1) ? ['email1' => trim((string) $request->email)] : []));

                return ['demande' => $demande, 'etudiant' => $etudiant, 'etape' => $this->integrer($demande, $campagne, $origine)];
            }, 3);
        } catch (\Throwable $e) {
            DocumentEtudiantRepository::supprimerFichiers($pieces);
            throw $e;
        }
    }

    /**
     * Dépôt d'une demande de réadmission par dérogation (formulaire de réadmission) pour l'ancien résident désigné.
     *
     * @param  array{campagne: Campagne, motif: string, auteur_id: ?string, auteur_nom: string, lien: ?LienDemandeDerogation, beneficiaire?: ?BeneficiaireLienDerogation}  $origine
     * @return array{demande: DemandeEtudiant, etudiant: Etudiant, etape: string}
     */
    public function deposerReadmission(DemandeDerogationReadmissionRequest $request, Etudiant $etudiant, array $origine): array
    {
        $documents = app(DocumentEtudiantRepositoryInterface::class);
        $pieces = $documents->stockerPieces($request->pieces());

        try {
            return DB::transaction(function () use ($request, $etudiant, $origine, $documents, $pieces) {
                $campagne = $this->campagneVerrouillee($origine);
                $etudiant = Etudiant::whereKey($etudiant->getKey())->lockForUpdate()->firstOrFail();
                $this->verifierEtudiant($etudiant, $campagne, 'readmission');
                $donnees = $request->donnees();
                $demande = app(DemandeRepository::class)->create(array_merge($donnees, [
                    'id_etudiant' => $etudiant->getKey(), 'id_campagne' => $campagne->getKey(),
                    'annee_academique_actuel' => $campagne->annee_campagne,
                    'moyenne' => $donnees['moyenne'] ?? null, 'credit_valider' => $donnees['credit_valider'] ?? null,
                ]));
                $documents->enregistrerPieces($pieces, $etudiant->getKey(), $campagne->getKey());
                $etudiant->update(['statut_inscription' => 'demande']);

                return ['demande' => $demande, 'etudiant' => $etudiant, 'etape' => $this->integrer($demande, $campagne, $origine)];
            }, 3);
        } catch (\Throwable $e) {
            DocumentEtudiantRepository::supprimerFichiers($pieces);
            throw $e;
        }
    }

    /**
     * Enregistre la dérogation (`integration`, approuvée sur-le-champ, constat de recevabilité conservé) puis place la
     * demande selon le niveau de son volet ; marque le lien utilisé. À appeler dans une transaction.
     *
     * @return string niveau du volet (`provisoire`, `commission` ou `publiee`)
     */
    public function integrer(DemandeEtudiant $demande, Campagne $campagne, array $origine): string
    {
        $demande->setRelation('campagne', $campagne);
        $volet = $this->voletDemande($demande);
        $etape = $this->etape($campagne, $volet);
        if (! in_array($etape, self::ETAPES_POSSIBLES, true)) {
            $this->invalide('campagne', self::OBSTACLES[$etape] ?? self::OBSTACLES[self::INDISPONIBLE]);
        }
        $motif = $this->motif($origine['motif']);
        $this->enregistrerDerogation($demande, $campagne, self::TYPE, $etape, $motif, $origine['auteur_id'] ?? null, $origine['auteur_nom']);
        $this->placer($demande, $etape, $motif);
        // Lien : le numéro de l'étudiant a servi ; le lien l'est quand plus aucun numéro n'attend.
        if ($beneficiaire = $origine['beneficiaire'] ?? null) {
            $beneficiaire->update(['utilise_at' => now(), 'demande_id' => (string) $demande->getKey()]);
        }
        $lien = $origine['lien'] ?? null;
        if ($lien && ! (Schema::hasTable('liens_demande_derogation_beneficiaires') && $lien->beneficiaires()->whereNull('utilise_at')->exists())) {
            $lien->update(['utilise_at' => now(), 'demande_id' => (string) $demande->getKey()]);
        }

        return $etape;
    }

    /**
     * Dérogation approuvée sur-le-champ, avec le constat de recevabilité de la demande (critères non conformes compris).
     */
    public function enregistrerDerogation(DemandeEtudiant $demande, Campagne $campagne, string $type, string $etape, string $motif, ?string $auteurId, string $auteurNom): AdmissionDerogation
    {
        $colonnes = Schema::hasColumn('admission_derogations', 'type') ? ['type' => $type, 'etape' => $etape] : [];

        return AdmissionDerogation::create([
            'id' => (string) Str::uuid(), 'etudiant_id' => (string) $demande->etudiant_id, 'demande_id' => (string) $demande->getKey(),
            'campagne_id' => (string) $campagne->getKey(), 'requested_by' => $auteurId ?? 'systeme', 'requester_name' => $auteurNom,
            'reason' => $motif, 'eligibility' => $this->constat($demande, $campagne), 'status' => 'approved',
            'decided_by' => $auteurId, 'decider_name' => $auteurNom, 'decision_reason' => $motif, 'decided_at' => now(),
        ] + $colonnes);
    }

    /**
     * Destination d'une demande dérogée, selon le niveau de son volet : liste provisoire (rien à changer), liste définitive
     * hors classement (`commission` : « Recevable » approuvée), ou « Admis à loger » avec résultat « admis » (`publiee`).
     * L'approbation est datée après la validation : la demande est approuvée au sens de `RecevabiliteDemandes`.
     */
    public function placer(DemandeEtudiant $demande, string $etape, string $motif): void
    {
        if ($etape === self::PROVISOIRE) {
            return;
        }
        $id = (string) $demande->getKey();
        app(DossierWorkflow::class)->integrerParDerogation($id, $etape, $motif);
        if (Schema::hasColumn('demande', 'date_approbation_commission')) {
            DB::table('demande')->where('id_demande', $id)->update([
                'date_approbation_commission' => now(), 'approbation_commission_par' => Auth::guard('admin')->id(), 'updated_at' => now(),
            ] + (Schema::hasColumn('demande', 'liste_approbation_commission') ? ['liste_approbation_commission' => 'validees'] : []));
        }
        $resultats = app(ResultatsAdmission::class);
        if ($etape === self::PUBLIEE && $resultats->disponible()) {
            $demande->loadMissing('campagne');
            DB::table(ResultatsAdmission::TABLE)->upsert([[
                'id' => (string) Str::uuid(), 'campagne_id' => (string) $demande->campagne_id, 'demande_id' => $id,
                'etudiant_id' => (string) $demande->etudiant_id, 'volet' => $this->voletDemande($demande),
                'resultat' => ResultatsAdmission::ADMIS, 'publie_at' => now(), 'created_at' => now(), 'updated_at' => now(),
            ]], ['demande_id'], ['resultat', 'updated_at']);
        }
    }

    /**
     * Données du formulaire (le même que celui de l'étudiant) : demande d'admission, ou réadmission de l'ancien résident.
     *
     * @return array{volet: string, admission: ?array, readmission: ?array}
     */
    public function formulaire(Campagne $campagne, string $volet, ?Etudiant $etudiant): array
    {
        if ($volet !== 'readmission' || ! $etudiant) {
            return ['volet' => 'admission', 'admission' => app(AdmissionFormulaire::class)->donneesPour($campagne), 'readmission' => null];
        }
        $formulaire = app(ReadmissionFormulaire::class);
        $libelle = collect([trim((string) $campagne->libelle), trim((string) $campagne->annee_campagne)])->filter()->unique()->implode(' – ');

        return ['volet' => 'readmission', 'admission' => null, 'readmission' => [
            'campagnes' => [[
                'id' => (string) $campagne->getKey(),
                'libelle' => $libelle !== '' ? $libelle : 'Campagne',
                // Demande par dérogation : pas de date limite de dépôt.
                'dateLimite' => null,
                'documents' => $formulaire->documentsCampagne((string) $campagne->getKey())->map(fn ($document) => [
                    'slug' => (string) $document->slug,
                    'nom' => (string) $document->name,
                    'requis' => (bool) $document->champs_requis,
                    'formats' => $formulaire->formats($document),
                ])->values()->all(),
            ]],
            'niveaux' => $formulaire->niveauxProposes($etudiant)->map(fn ($niveau) => ['id' => (string) $niveau->getKey(), 'libelle' => (string) $niveau->name])->values()->all(),
            'filieres' => \App\Models\Filiere::orderBy('name')->get()->map(fn ($filiere) => ['id' => (string) $filiere->getKey(), 'libelle' => (string) $filiere->name])->values()->all(),
            'filierePrecedente' => $formulaire->filierePrecedente($etudiant),
        ]];
    }

    /** Message de réussite, selon la destination de la demande. */
    public static function messageReussite(string $etape): string
    {
        return match ($etape) {
            self::COMMISSION => 'Demande par dérogation enregistrée : elle figure dans la liste définitive (Demandes validées), hors classement. Elle sera admise à loger à la publication.',
            self::PUBLIEE => 'Demande par dérogation enregistrée : l’étudiant est admis à loger (paiement, puis attribution d’une chambre).',
            default => 'Demande par dérogation enregistrée : elle figure en tête de la liste provisoire, avec le badge « Par dérogation ».',
        };
    }

    // ---------------------------------------------------------------------------------------------------------------
    // Outils
    // ---------------------------------------------------------------------------------------------------------------

    /** Volet possible pour la campagne et ancien résident valide (réadmission) ; ValidationException sinon. */
    private function verifierDemande(Campagne $campagne, string $volet, ?Etudiant $etudiant): void
    {
        $this->verifierVolet($campagne, $volet);
        if ($volet === 'readmission') {
            if (! $etudiant) {
                $this->invalide('etudiant', 'Choisissez l’ancien résident concerné.');
            }
            $this->verifierEtudiant($etudiant, $campagne, 'readmission');
        }
    }

    /** Volet ouvert par la campagne et qui accepte une demande par dérogation ; ValidationException (clé `volet`) sinon. */
    private function verifierVolet(Campagne $campagne, string $volet): void
    {
        $etape = array_key_exists($volet, self::LIBELLES_VOLETS) ? ($this->volets($campagne)[$volet] ?? null) : null;
        if ($etape === null) {
            $this->invalide('volet', 'Ce type de demande n’est pas ouvert par la campagne.');
        }
        if (! in_array($etape, self::ETAPES_POSSIBLES, true)) {
            $this->invalide('volet', self::OBSTACLES[$etape] ?? self::OBSTACLES[self::INDISPONIBLE]);
        }
    }

    /**
     * Admission par lien : le matricule ou le numéro de table saisi dans le formulaire doit être celui que l'étudiant a
     * donné pour ouvrir le lien ; ValidationException sous le champ rempli sinon.
     */
    private function verifierNumeroFormulaire(DemandeDerogationAdmissionRequest $request, ?BeneficiaireLienDerogation $beneficiaire): void
    {
        if (! $beneficiaire) {
            return;
        }
        $saisis = [self::normaliser((string) $request->input('matricule')), self::normaliser((string) $request->input('num_table_bac'))];
        if (! in_array($beneficiaire->identifiant, $saisis, true)) {
            $champ = filled($request->input('num_table_bac')) ? 'num_table_bac' : 'matricule';
            $this->invalide($champ, 'Ce lien a été ouvert avec le numéro '.$beneficiaire->identifiant.' : saisissez ce matricule ou ce numéro de table.');
        }
    }

    /** Campagne de la demande, verrouillée ; lien verrouillé et vérifié de nouveau (usage unique). */
    private function campagneVerrouillee(array $origine): Campagne
    {
        $campagne = Campagne::whereKey($origine['campagne']->getKey())->lockForUpdate()->firstOrFail();
        if ($lien = $origine['lien'] ?? null) {
            $verrouille = LienDemandeDerogation::whereKey($lien->getKey())->lockForUpdate()->firstOrFail();
            if ($verrouille->statut() !== 'en_attente') {
                $this->invalide('lien', 'Ce lien a déjà servi, a expiré ou a été annulé.');
            }
        }
        if ($beneficiaire = $origine['beneficiaire'] ?? null) {
            if (BeneficiaireLienDerogation::whereKey($beneficiaire->getKey())->lockForUpdate()->value('utilise_at') !== null) {
                $this->invalide('lien', 'Une demande a déjà été déposée avec ce numéro.');
            }
        }

        return $campagne;
    }

    /** Constat de recevabilité de la demande ; vide si les critères ne peuvent pas être évalués. */
    private function constat(DemandeEtudiant $demande, Campagne $campagne): array
    {
        $volet = $this->voletDemande($demande);
        try {
            $etudiant = Etudiant::findOrFail($demande->etudiant_id);
            $demande->setRelation('campagne', $campagne);
            $etudiant->setRelation('derniereDemande', $demande);
            $evaluation = app(ConformiteDemande::class)->evaluer($etudiant, $demande, true);

            return ['volet' => $evaluation['volet'] ?? $volet, 'regles' => array_values($evaluation['regles'] ?? [])];
        } catch (\Throwable $e) {
            report($e);

            return ['volet' => $volet, 'regles' => []];
        }
    }

    private function motif(string $motif): string
    {
        $motif = trim($motif);
        if ($motif === '' || mb_strlen($motif) > 2000) {
            $this->invalide('motif', 'Le motif de la dérogation est obligatoire (2 000 caractères maximum).');
        }

        return $motif;
    }

    private function invalide(string $cle, string $message): never
    {
        throw ValidationException::withMessages([$cle => $message]);
    }
}
