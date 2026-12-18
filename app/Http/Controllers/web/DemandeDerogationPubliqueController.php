<?php

namespace App\Http\Controllers\web;

use App\Http\Controllers\Controller;
use App\Http\Requests\DemandeDerogationAdmissionRequest;
use App\Http\Requests\DemandeDerogationReadmissionRequest;
use App\Http\Services\DemandeParDerogation;
use App\Http\Services\FicheDemandeService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Lien temporaire de demande par dérogation (`/demande-par-derogation/{jeton}`, docs/notes/demande-par-derogation.md) :
 * l'étudiant donne son matricule ou son numéro de table (l'un de ceux du lien), puis remplit le formulaire d'admission ou
 * de réadmission sans connexion, une seule fois par numéro, avant l'expiration.
 */
class DemandeDerogationPubliqueController extends Controller
{
    public function __construct(private DemandeParDerogation $derogations) {}

    public function create(Request $request, string $jeton): Response
    {
        $base = [
            'logoUrl' => systemLogo('admin/assets/images/logos/crou_bdk.jpeg'),
            'year' => now()->year,
            'connexion' => route('etudiant.login'),
        ];
        // Demande qui vient d'être enregistrée : le numéro a servi, la confirmation s'affiche.
        if ($request->session()->has('success')) {
            return Inertia::render('Etudiant/Auth/DemandeDerogation', $base + ['etat' => 'enregistree', 'ficheUrl' => session('ficheUrl')]);
        }
        try {
            $lien = $this->derogations->lienUtilisable($jeton);
        } catch (ValidationException $e) {
            return Inertia::render('Etudiant/Auth/DemandeDerogation', $base + ['etat' => 'invalide', 'erreur' => collect($e->errors())->flatten()->first()]);
        }
        $commun = $base + ['volet' => $lien->volet, 'expire' => $lien->expire_at->format('d/m/Y à H:i')];
        // Le formulaire ne s'ouvre qu'une fois le matricule ou le numéro de table reconnu.
        $beneficiaire = $this->derogations->beneficiaireIdentifie($lien);
        if (! $beneficiaire) {
            return Inertia::render('Etudiant/Auth/DemandeDerogation', $commun + [
                'etat' => 'identification',
                'identifier' => route('etudiant.demande_derogation.identifier', ['jeton' => $jeton]),
            ]);
        }

        return Inertia::render('Etudiant/Auth/DemandeDerogation', $commun + [
            'etat' => 'formulaire',
            ...$this->derogations->formulaire($lien->campagne, $lien->volet, $beneficiaire->etudiant),
            'identifiant' => $beneficiaire->identifiant,
            'destinataire' => $beneficiaire->etudiant?->name,
            'envoyer' => route('etudiant.demande_derogation.store', ['jeton' => $jeton]),
        ]);
    }

    /** Matricule ou numéro de table donné par l'étudiant : s'il figure parmi ceux du lien, le formulaire s'ouvre. */
    public function identifier(Request $request, string $jeton): RedirectResponse
    {
        $donnees = $request->validate(
            ['identifiant' => ['required', 'string', 'max:50']],
            ['identifiant.required' => 'Saisissez votre matricule ou votre numéro de table.', 'identifiant.max' => 'Le numéro ne doit pas dépasser 50 caractères.'],
        );
        $this->derogations->identifier($this->derogations->lienUtilisable($jeton), $donnees['identifiant']);

        return redirect()->route('etudiant.demande_derogation', ['jeton' => $jeton]);
    }

    public function store(Request $request, string $jeton, FicheDemandeService $fiches): RedirectResponse
    {
        $lien = $this->derogations->lienUtilisable($jeton);
        $beneficiaire = $this->derogations->beneficiaireIdentifie($lien);
        if (! $beneficiaire) {
            return redirect()->route('etudiant.demande_derogation', ['jeton' => $jeton])
                ->with('error', 'Saisissez votre matricule ou votre numéro de table pour ouvrir le formulaire.');
        }
        $origine = ['campagne' => $lien->campagne, 'motif' => $lien->motif, 'auteur_id' => $lien->cree_par, 'auteur_nom' => $lien->cree_par_nom ?? 'Service Logement', 'lien' => $lien, 'beneficiaire' => $beneficiaire];
        $request->attributes->set('derogation_campagne', (string) $lien->campagne_id);
        if ($lien->volet === 'readmission') {
            $etudiant = $beneficiaire->etudiant;
            if (! $etudiant) {
                throw ValidationException::withMessages(['lien' => 'L’ancien résident de ce numéro est introuvable. Contactez le service Logement du CROU.']);
            }
            $request->attributes->set('student', $etudiant);
            $resultat = $this->derogations->deposerReadmission(app(DemandeDerogationReadmissionRequest::class), $etudiant, $origine);
            $restreinte = true;
        } else {
            $formulaire = app(DemandeDerogationAdmissionRequest::class);
            $restreinte = $formulaire->compteExistant() !== null;
            $resultat = $this->derogations->deposerAdmission($formulaire, $origine);
        }
        $this->derogations->oublierIdentification($lien);

        return redirect()->route('etudiant.demande_derogation', ['jeton' => $jeton])
            ->with('success', 'Votre demande a bien été enregistrée. Le service Logement du CROU vous informera de la suite.')
            ->with('ficheUrl', $fiches->lienPublic($resultat['demande'], $restreinte));
    }
}
