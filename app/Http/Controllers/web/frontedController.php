<?php



namespace App\Http\Controllers\web;


use App\Http\Controllers\Controller;
use App\Http\Requests\EtudiantRequest;
use App\Http\Services\EtudiantService;
use Illuminate\Http\Request;
use App\Models\Campagne;
use App\Models\Document;
use App\Models\Region;
use App\Models\Ville;
use App\Models\TypeChambre;
use App\Models\NiveauEtude;
use App\Models\Filiere;
use App\Models\Genre;
use App\Models\groupeSanguin;
use App\Repositories\Interfaces\EtudiantRepositoryInterface;
use App\Repositories\Interfaces\DemandeRepositoryInterface;
use App\Repositories\Interfaces\DocumentEtudiantRepositoryInterface;
use App\Http\Services\DemandeService;
use App\Http\Services\CampagneValidationService;
use App\Http\Services\DocumentEtudiantService;
use App\Http\Requests\DemandeRequest;
use App\Http\Requests\DocumentEtudiantRequest;
use App\Http\Services\CampagneService;

use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use App\Repositories\DocumentEtudiantRepository;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;
use Illuminate\Support\Facades\Auth;
use App\Support\SystemSecurity;

class  frontedController extends Controller
{
    // Déclarez la propriété
    protected $etudiantService;
    protected $campagneService;
    protected  $etat='active';

    // Injectez le service dans le constructeur
    public function __construct(EtudiantService $etudiantService,CampagneService $campagneService)
    {
        $this->etudiantService = $etudiantService;
        $this->campagneService = $campagneService;
    }
    // Page d'accueil « / » : espace étudiant uniquement (connexion, demande, résultats, réclamation).
    // L'administration a son propre point d'entrée (/admin → /admin/connexion), sans lien depuis cette page.
    public function index(): InertiaResponse
    {
        return Inertia::render('Etudiant/Auth/Accueil', [
            'etudiantLoginUrl' => route('etudiant.login'),
            // Accès directs de l'espace étudiant (null hors période : l'accès n'est alors pas affiché).
            ...$this->liensPublicsEtudiant(),
            'logoUrl' => systemLogo('admin/assets/images/logos/crou_bdk.jpeg'),
            'backgroundUrl' => asset('files/assets/images/auth/crou_bondoukou.jpg'),
            'year' => now()->year,
        ]);
    }

    /**
     * Liens publics de l'espace étudiant, proposés uniquement quand l'action est possible :
     * - demande : période d'admission ouverte, sauf si l'administration a masqué le lien depuis le détail de la campagne ;
     * - réclamation : période de réclamation ouverte ;
     * - résultats : au moins une campagne publiée consultable.
     *
     * @return array{registerUrl: ?string, reclamationUrl: ?string, resultatsUrl: ?string}
     */
    private function liensPublicsEtudiant(): array
    {
        return [
            'registerUrl' => Campagne::lienDemandeVisible()->exists() ? route('etudiant.register') : null,
            'reclamationUrl' => app(\App\Http\Services\ReclamationService::class)->periodeOuverte() ? route('etudiant.reclamation') : null,
            'resultatsUrl' => app(\App\Http\Services\Eligibilite\ResultatsAdmission::class)->campagnesConsultables()->isNotEmpty() ? route('etudiant.resultats') : null,
        ];
    }

    public function about(){
        $result = $this->campagneService->getListeCampagnesWithStats($this->etat );
        return view('web.a-propos.index',compact('result'));
    }

    public function contact(){
        $result = $this->campagneService->getListeCampagnesWithStats($this->etat );
        return view('web.contact.index',compact('result'));
    }
    public function contact_send(){
        $result = $this->campagneService->getListeCampagnesWithStats($this->etat );
        return view('web.contact.index',compact('result'));
    }

    public function login(): InertiaResponse
    {
        return Inertia::render('Etudiant/Auth/Login', [
            'loginUrl' => route('login.etudiant'),
            'forgotUrl' => route('etudiant.password.request'),
            ...$this->liensPublicsEtudiant(),
            'csrfToken' => csrf_token(),
            'oldEmail' => old('email'),
            'logoUrl' => systemLogo('admin/assets/images/logos/crou_bdk.jpeg'),
            'backgroundUrl' => asset('files/assets/images/auth/crou_bondoukou.jpg'),
            'year' => now()->year,
        ]);
    }

    /**
     * Formulaire public de demande d'hébergement (nouvel étudiant), proposé pendant une période d'admission ouverte.
     * L'envoi reste traité par postRegister() : les règles serveur ne changent pas.
     */
    public function register(): InertiaResponse
    {
        $campagne = Campagne::admissionsOuvertes()
            ->with('documentCampagnes.documents')
            ->orderByDesc('created_at')
            ->first();

        $options = fn ($items, string $cle = 'id') => $items
            ->map(fn ($item) => ['id' => (string) $item->{$cle}, 'libelle' => (string) $item->name])
            ->values();

        $piece = fn (Document $document, bool $requis, bool $bachelier = false) => [
            'slug' => $document->slug,
            'nom' => $document->name,
            'requis' => $requis,
            // Pièce demandée aux seuls nouveaux bacheliers (niveau précédent : Terminale).
            'bachelier' => $bachelier,
            'formats' => collect(preg_split('/[\s,;|]+/', (string) $document->format_accepte))
                ->map(fn ($format) => strtolower(ltrim($format, '.')))
                ->filter()
                ->values(),
        ];
        $releve = \App\Support\ReleveNotesBac::document();
        $documents = $campagne
            ? $campagne->documentCampagnes
                ->flatMap(fn ($lien) => $lien->documents)
                ->unique('id_document')
                ->reject(fn (Document $document) => $document->slug === \App\Support\ReleveNotesBac::SLUG)
                ->sortBy('ordre_affiche')
                ->map(fn (Document $document) => $piece($document, (bool) $document->champs_requis))
                // Relevé de notes du bac : exigé des nouveaux bacheliers, quels que soient les documents de la campagne.
                ->when($releve, fn ($liste) => $liste->push($piece($releve, true, true)))
                ->values()
            : [];

        return Inertia::render('Etudiant/Auth/Demande', [
            'campagne' => $campagne ? [
                'id' => $campagne->id_campagne,
                'annee' => $campagne->annee_campagne,
                'dateLimite' => $campagne->periode_fin ? \Illuminate\Support\Carbon::parse($campagne->periode_fin)->format('d/m/Y') : null,
            ] : null,
            'documents' => $documents,
            'genres' => $options(Genre::all()),
            // Documents obligatoires de la campagne (à défaut, les types de pièce d'identité du référentiel).
            'typesPiece' => app(\App\Http\Services\PiecesIdentiteDemande::class)->options($campagne),
            'groupesSanguins' => $options(groupeSanguin::all()),
            // `terminale` : retirée de la liste « niveau actuel » ; en niveau précédent, la moyenne devient la note au bac.
            'niveaux' => NiveauEtude::ordonnes()->get()
                ->map(fn ($niveau) => [
                    'id' => (string) $niveau->id_niveau_etude,
                    'libelle' => (string) $niveau->name,
                    'terminale' => \App\Http\Services\Eligibilite\CriteresCampagne::niveauSansAgeMax($niveau->name, $niveau->abreviation ?? null),
                ])
                ->values(),
            'filieres' => $options(Filiere::orderBy('name')->get(), 'id_filiere'),
            'regions' => $options(Region::orderBy('name')->get()),
            // Toutes les villes d'un coup : la liste admin/list/city est réservée aux administrateurs.
            'villes' => Ville::orderBy('name')->get(['id', 'name', 'region_id'])
                ->map(fn ($ville) => ['id' => (string) $ville->id, 'libelle' => (string) $ville->name, 'region' => (string) $ville->region_id])
                ->values(),
            // Demande qui vient d'être enregistrée : lien signé vers sa fiche PDF (écran de confirmation).
            'ficheUrl' => session('ficheUrl'),
            'liens' => [
                'envoyer' => route('register.post'),
                'connexion' => route('etudiant.login'),
            ],
            'logoUrl' => systemLogo('admin/assets/images/logos/crou_bdk.jpeg'),
            'year' => now()->year,
        ]);
    }



    // public function postRegister(EtudiantRequest $request)
    // {
    //     try {


    //         $etudiantService = new EtudiantService(
    //             app()->make(EtudiantRepositoryInterface::class),
    //             app()->make(CampagneValidationService::class)
    //         );
    //         // Le service va traiter la création du dossier
    //         $result = $etudiantService->creerDossier($request);



    //         $demandeService = new DemandeService(
    //             app()->make(DemandeRepositoryInterface::class)
    //         );

    //         $documentService = new DocumentEtudiantService(
    //             app()->make(DocumentEtudiantRepositoryInterface::class)
    //         );

    //         $requestData = $request->all();
    //         $requestData['id_etudiant'] = $result['data']['id_etudiant'];

    //         $demandeRequest = new DemandeRequest();
    //         $documentRequest = new DocumentEtudiantRequest();
    //         $demandeRequest->merge($requestData);
    //         $documentRequest->merge($requestData);

    //         $demande = $demandeService->creerDemande($demandeRequest);


    //         // dd($demandeRequest);
    //         $document = $documentService->uploadDocument($documentRequest);



    //         if ($result['success']) {
    //             //dd($result['success']);
    //             return back()->with('success', $result['message']);
    //         } else {
    //             return back()
    //                 ->withInput()
    //                 ->with('error', $result['message']);
    //         }
    //     } catch (\Exception $e) {
    //         return back()
    //             ->withInput()
    //             ->with('error', 'Une erreur inattendue est survenue : ' . $e->getMessage());
    //     }
    // }


  public function postRegister(\App\Http\Requests\DemandeHebergementRequest $request)
{
    $documents = app()->make(DocumentEtudiantRepositoryInterface::class);

    // Les pièces sont copiées sur disque avant toute écriture en base : si l'une d'elles n'est pas reçue,
    // aucun compte n'est créé et l'erreur s'affiche sous le document concerné.
    $pieces = $documents->stockerPieces($request->allFiles());

    try {
        $etudiantService = new EtudiantService(
            app()->make(EtudiantRepositoryInterface::class),
            app()->make(CampagneValidationService::class)
        );

        DB::beginTransaction();

        // Compte existant reconnu par ses quatre identifiants : nouvelle demande sur ce compte, sans modifier la fiche
        // (un étudiant déjà résident est renvoyé vers la réadmission). Sinon, création du compte.
        $existant = $request->compteExistant();
        if ($existant) {
            $existant = \App\Models\Etudiant::whereKey($existant->getKey())->lockForUpdate()->firstOrFail();
            try {
                app(\App\Http\Services\NouvelleDemandeService::class)
                    ->ensureCanApply($existant, Campagne::whereKey($request->id_campagne)->lockForUpdate()->firstOrFail());
            } catch (\Illuminate\Validation\ValidationException $e) {
                throw new \DomainException(collect($e->errors())->flatten()->first());
            }
            $result = ['success' => true, 'data' => $existant];
        } else {
            $result = $etudiantService->creerDossier($request);
        }

        if (!$result['success']) {
            throw new \DomainException($result['message']);
        }
        if (! $existant) {
            // Nom et prénoms saisis séparément (EtudiantService, partagé avec l'API mobile, n'enregistre que `name`).
            \App\Models\Etudiant::whereKey($result['data']['id_etudiant'])->first()
                ?->update(['nom' => $request->input('nom'), 'prenoms' => $request->input('prenoms')]);
        }

        $demandeService = new DemandeService(
            app()->make(DemandeRepositoryInterface::class)
        );

        $requestData = $request->all();
        $requestData['id_etudiant'] = $result['data']['id_etudiant'];

        $demandeRequest = new DemandeRequest();
        $demandeRequest->merge($requestData);

        $demande = $demandeService->creerDemande($demandeRequest);
        if (! ($demande['success'] ?? false)) {
            throw new \DomainException($demande['message'] ?? 'La demande n’a pas pu être enregistrée.');
        }

        $documents->enregistrerPieces($pieces, $result['data']['id_etudiant'], $request->id_campagne);
        if ($existant) {
            // Fiche créée sans e-mail par l'administration : l'e-mail saisi devient l'identifiant de connexion.
            $existant->update(['statut_inscription' => 'demande'] + (blank($existant->email1) ? ['email1' => trim((string) $request->email)] : []));
        }

        // --- Vérification automatique de l'éligibilité (documents non bloquants) ---
        $finalisation = $etudiantService->finaliserInscriptionAutomatique(
            $result['data']['id_etudiant'],
            $demande['data']['id_demande'] ?? null
        );

        if (! ($finalisation['success'] ?? false)) {
            throw new \DomainException($finalisation['message']);
        }

        DB::commit();

        $suite = $existant && filled($existant->getRawOriginal('password'))
            ? 'Connectez-vous à votre espace étudiant avec vos identifiants habituels pour suivre votre demande.'
            : $this->envoyerIdentifiants($result['data'], $finalisation['data']['etat_dossier'] ?? null);

        $fiche = app(\App\Http\Services\FicheDemandeService::class);
        $dossier = \App\Models\DemandeEtudiant::find($demande['data']['id_demande'] ?? null);

        return back()
            ->with('success', $finalisation['message'].' '.$suite)
            // Compte existant reconnu sans mot de passe : fiche sans les données personnelles déjà enregistrées.
            ->with('ficheUrl', $dossier && $fiche->disponible($dossier) ? $fiche->lienPublic($dossier, $existant !== null) : null);

    } catch (\Exception $e) {
        DB::rollBack();
        DocumentEtudiantRepository::supprimerFichiers($pieces);
        if ($e instanceof \Illuminate\Validation\ValidationException) {
            throw $e;
        }
        if ($e instanceof \DomainException) {
            return back()->withInput()->with('error', $e->getMessage());
        }
        return back()
            ->withInput()
            ->with('error', 'Une erreur inattendue est survenue : ' . \App\Support\UserFacingErrors::caught($e));
    }
}

    /**
     * Aucun mot de passe n'est envoyé pour une demande soumise : l'étudiant consulte son résultat sur `/resultats`.
     * Seul un brouillon le reçoit dès l'inscription, l'étudiant devant se connecter pour le soumettre.
     * Retourne la phrase ajoutée au message de confirmation.
     */
    private function envoyerIdentifiants(\App\Models\Etudiant $etudiant, ?string $etatDossier): string
    {
        if ($etatDossier !== 'brouillon') {
            return 'Après la publication de la liste définitive, vous pourrez consulter votre résultat sur la plateforme avec votre numéro de table au bac ou votre matricule.';
        }

        $envoye = app(\App\Http\Services\IdentifiantsEtudiant::class)->envoyer(
            $etudiant->refresh(),
            'Votre brouillon de demande d’hébergement a bien été enregistré. Voici vos identifiants pour le compléter et le soumettre depuis l’espace étudiant :',
        );

        return $envoye
            ? "Votre mot de passe a été envoyé à {$etudiant->email1}. Pensez à vérifier vos courriers indésirables."
            : "Vos identifiants n’ont pas pu être envoyés à {$etudiant->email1} pour le moment : contactez le service Logement du CROU.";
    }

    public function authenticateEtudiant(Request $request): RedirectResponse
    {

        $credentials = $request->validate([
            'email' => ['required', 'email'], // Added email validation
            'password' => ['required'],
        ]);

        // Rename email1 to email for Auth::attempt()
        $authCredentials = [
            'email1' => $request->email,  // Map email1 to email
            'password' => $request->password,
        ];

        $loginKey = SystemSecurity::loginKey($request, 'etudiant');
        if (SystemSecurity::tooManyAttempts($loginKey)) {
            return back()->withErrors(['email' => 'Compte temporairement bloqué. Réessayez dans '.SystemSecurity::remainingSeconds($loginKey).' secondes.'])->onlyInput('email');
        }
        if (Auth::guard('etudiant')->attempt($authCredentials, $request->remember)) {
            SystemSecurity::clear($loginKey);
            $request->session()->regenerate();
            SystemSecurity::invalidateOtherSessions($request, (string) Auth::guard('etudiant')->id());

            $user = Auth::guard('etudiant')->user();

            if ($user->statut == 1) {
               // dd($user);
                return redirect()->intended(route('etudiants.dashboard'));
            } else {
                Auth::guard('etudiant')->logout(); // Log out the disabled user
                return back()->withErrors([
                    'email' => "Votre compte a été désactivé. Veuillez contacter votre administrateur."
                ])->onlyInput('email');
            }
        }

        SystemSecurity::hit($loginKey);
        return back()->withErrors([
            'error' => 'Veuillez vérifier votre email ou votre mot de passe.',
        ])->onlyInput('email');
    }

    /**
     * Déconnexion de l'espace étudiant : ferme la session (et le cookie « se souvenir de moi »)
     * puis renvoie vers la page de connexion.
     */
    public function logoutEtudiant(Request $request): RedirectResponse
    {
        Auth::guard('etudiant')->logout();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('etudiant.login');
    }




}
