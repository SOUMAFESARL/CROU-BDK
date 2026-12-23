<?php
namespace App\Http\Controllers\api\etudiant\auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\DemandeHebergementRequest;
use App\Http\Services\AdmissionFormulaire;
use App\Http\Services\DepotAdmission;
use App\Http\Services\EtudiantService;
use App\Http\Services\CampagneService;
use App\Http\Services\CampagneValidationService;
use App\Repositories\CampagneRepository;
use App\Repositories\Interfaces\EtudiantRepositoryInterface;
use App\Support\TypeBac;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use App\Models\Etudiant;
use App\Models\StudentApiToken;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
class authController extends Controller
{

    public function admission(AdmissionFormulaire $formulaire)
    {
        $donnees = $formulaire->donnees();
        return response()->json(['data' => [
            ...$donnees,
            'depot_ouvert' => $donnees['campagne'] !== null,
            'depot_url' => route('api.student.admission.store'),
            'typesBac' => collect(TypeBac::valeurs())->map(fn ($type) => [
                'id' => $type,
                'libelle' => TypeBac::libelle($type),
                'bareme' => TypeBac::bareme($type),
            ]),
            'tailleMaxDocumentOctets' => 2 * 1024 * 1024,
        ]]);
    }

    public function postRegister(DemandeHebergementRequest $request, DepotAdmission $depot)
    {
        return response()->json($depot->enregistrer($request));
    }


    public function authenticate(Request $request)
    {

        $credentials = $request->validate([
            'email' => ['required', 'email'], // Added email validation
            'password' => ['required'],
        ]);

        $user = Etudiant::where('email1', $request->email)->first();

        if ($user && Hash::check($request->password, $user->password)) {
            if ((int) $user->statut === 1) {

                $etudiantService = new EtudiantService(
                    app()->make(EtudiantRepositoryInterface::class),
                    app()->make(CampagneValidationService::class)
                );

                $campgneService = new CampagneService(
                    app()->make(CampagneRepository::class)

                );

                // Le service va traiter la création du dossier
                $result = $etudiantService->getEtudiantDetails($user->id_etudiant);
                $result['derniere_campagne'] = $campgneService->getListeCampagne('active');

                $plainToken = Str::random(80);
                StudentApiToken::create([
                    'etudiant_id' => $user->id_etudiant,
                    'name' => trim((string) $request->input('device_name', 'mobile')) ?: 'mobile',
                    'token_hash' => hash('sha256', $plainToken),
                    'expires_at' => now()->addDays(90),
                ]);

                $result['auth'] = [
                    'token' => $plainToken,
                    'token_type' => 'Bearer',
                    'expires_at' => now()->addDays(90)->toIso8601String(),
                ];

                return response()->json( $result , 200);


            } else {
                return response()->json(['message' => "Votre compte a été désactivé. Veuillez contacter votre administrateur."], 400);


            }
        }

        return response()->json(['message' => "Veuillez vérifier votre email ou votre mot de passe."], 400);

    }

    public function logout(Request $request)
    {
        $token = $request->bearerToken();
        StudentApiToken::where('token_hash', hash('sha256', (string) $token))->delete();

        return response()->json(['success' => true, 'message' => 'Déconnexion réussie.']);
    }


}
