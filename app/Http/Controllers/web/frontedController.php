<?php



namespace App\Http\Controllers\web;


use App\Http\Controllers\Controller;
use App\Http\Services\EtudiantService;
use Illuminate\Http\Request;
use App\Models\Campagne;
use App\Http\Services\CampagneService;

use Illuminate\Http\RedirectResponse;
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
    public function register(\App\Http\Services\AdmissionFormulaire $formulaire): InertiaResponse
    {
        return Inertia::render('Etudiant/Auth/Demande', [
            ...$formulaire->donnees(),
            'ficheUrl' => session('ficheUrl'),
            'liens' => [
                'envoyer' => route('register.post'),
                'connexion' => route('etudiant.login'),
            ],
            'logoUrl' => systemLogo('admin/assets/images/logos/crou_bdk.jpeg'),
            'year' => now()->year,
        ]);
    }

    public function postRegister(
        \App\Http\Requests\DemandeHebergementRequest $request,
        \App\Http\Services\DepotAdmission $depot,
    ): RedirectResponse {
        try {
            $resultat = $depot->enregistrer($request);
        } catch (\Illuminate\Validation\ValidationException $e) {
            throw $e;
        } catch (\Throwable $e) {
            report($e);

            return back()->withInput()->with('error', 'Une erreur inattendue est survenue.');
        }

        return back()
            ->with('success', $resultat['message'])
            ->with('ficheUrl', $resultat['fiche_url']);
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
