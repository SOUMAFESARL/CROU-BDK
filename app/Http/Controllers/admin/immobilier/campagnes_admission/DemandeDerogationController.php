<?php

namespace App\Http\Controllers\admin\immobilier\campagnes_admission;

use App\Http\Controllers\Controller;
use App\Http\Requests\DemandeDerogationAdmissionRequest;
use App\Http\Requests\DemandeDerogationReadmissionRequest;
use App\Http\Services\DemandeParDerogation;
use App\Models\Campagne;
use App\Models\Etudiant;
use App\Services\AdmissionPermissions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Demande par dérogation depuis la liste des demandes (bouton « Demande par dérogation », docs/notes/demande-par-derogation.md) :
 * saisie par l'agent (même formulaire que l'étudiant) ou lien temporaire pour un ou plusieurs étudiants.
 */
class DemandeDerogationController extends Controller
{
    public function __construct(private DemandeParDerogation $derogations) {}

    /** Anciens résidents proposés pour une réadmission par dérogation (recherche de la fenêtre). */
    public function etudiants(Request $request): JsonResponse
    {
        $campagne = Campagne::findOrFail((string) $request->query('campagne'));

        return response()->json(['data' => $this->derogations->anciensResidents($campagne, (string) $request->query('q', ''))]);
    }

    /** Fenêtre « Demande par dérogation » → « Saisir la demande » : la saisie est préparée, puis le formulaire s'ouvre. */
    public function preparer(Request $request): RedirectResponse
    {
        [$campagne, $volet, $etudiant, $donnees] = $this->choix($request, ['motif' => ['required', 'string', 'max:2000']]);
        $cle = $this->derogations->preparerSaisie($request->user('admin'), $campagne, $volet, $etudiant, $donnees['motif']);

        return redirect()->route(AdmissionPermissions::ROUTE.'demandes_derogation.create', $cle);
    }

    /** Formulaire de la demande (admission ou réadmission), le même que celui de l'étudiant, dans l'espace d'administration. */
    public function create(Request $request, string $cle): Response|RedirectResponse
    {
        $saisie = $this->derogations->saisie($cle, $request->user('admin'));
        $campagne = $saisie ? Campagne::find($saisie['campagne']) : null;
        if (! $saisie || ! $campagne) {
            return redirect()->route(AdmissionPermissions::ROUTE.'admission', ['etat' => 'toutes'])
                ->with('error', 'Cette saisie a expiré : recommencez depuis « Demande par dérogation ».');
        }
        $etudiant = $saisie['etudiant'] ? Etudiant::find($saisie['etudiant']) : null;

        return Inertia::render('Admin/Hebergement/Admissions/DemandeDerogation', [
            ...$this->derogations->formulaire($campagne, $saisie['volet'], $etudiant),
            'contexte' => [
                'campagne' => collect([$campagne->libelle ?: 'Campagne', $campagne->annee_campagne])->filter()->implode(' · '),
                'volet' => DemandeParDerogation::LIBELLES_VOLETS[$saisie['volet']] ?? $saisie['volet'],
                'etudiant' => $etudiant?->name,
                'motif' => $saisie['motif'],
            ],
            'urls' => [
                'envoyer' => route(AdmissionPermissions::ROUTE.'demandes_derogation.store', $cle),
                'retour' => route(AdmissionPermissions::ROUTE.'admission', ['etat' => 'toutes', 'campagne' => (string) $campagne->getKey()]),
            ],
        ]);
    }

    /** Enregistrement de la demande saisie par l'agent ; la fiche du dossier s'ouvre ensuite. */
    public function store(Request $request, string $cle): RedirectResponse
    {
        $agent = $request->user('admin');
        $saisie = $this->derogations->saisie($cle, $agent);
        $campagne = $saisie ? Campagne::find($saisie['campagne']) : null;
        if (! $saisie || ! $campagne) {
            return redirect()->route(AdmissionPermissions::ROUTE.'admission', ['etat' => 'toutes'])
                ->with('error', 'Cette saisie a expiré : recommencez depuis « Demande par dérogation ».');
        }
        $origine = ['campagne' => $campagne, 'motif' => $saisie['motif'], 'auteur_id' => (string) $agent->getKey(), 'auteur_nom' => $agent->name ?? (string) $agent->getKey(), 'lien' => null];
        $request->attributes->set('derogation_campagne', (string) $campagne->getKey());
        if ($saisie['volet'] === 'readmission') {
            $etudiant = Etudiant::findOrFail($saisie['etudiant']);
            $request->attributes->set('student', $etudiant);
            $resultat = $this->derogations->deposerReadmission(app(DemandeDerogationReadmissionRequest::class), $etudiant, $origine);
        } else {
            $resultat = $this->derogations->deposerAdmission(app(DemandeDerogationAdmissionRequest::class), $origine);
        }
        $this->derogations->oublierSaisie($cle);

        return redirect()->route(AdmissionPermissions::ROUTE.'show', ['id' => $resultat['etudiant']->getKey()])
            ->with('success', DemandeParDerogation::messageReussite($resultat['etape']));
    }

    /**
     * Lien temporaire pour un ou plusieurs étudiants, désignés par leur matricule ou leur numéro de table ; il est rendu
     * une fois à l'agent, pour être copié.
     */
    public function storeLien(Request $request): RedirectResponse
    {
        [$campagne, $volet, , $donnees] = $this->choix($request, [
            'motif' => ['required', 'string', 'max:2000'],
            'identifiants' => ['required', 'array', 'min:1', 'max:'.DemandeParDerogation::MAX_BENEFICIAIRES],
            'identifiants.*' => ['required', 'string', 'max:50'],
            'duree' => ['required', 'integer', 'min:'.DemandeParDerogation::DUREE_MIN, 'max:'.DemandeParDerogation::DUREE_MAX],
        ], lien: true);
        $resultat = $this->derogations->creerLien($request->user('admin'), $campagne, $volet, $donnees['identifiants'], $donnees['motif'], (int) $donnees['duree']);
        $nombre = count($resultat['identifiants']);

        return back()
            ->with('success', 'Lien créé pour '.($nombre > 1 ? $nombre.' étudiants' : 'un étudiant').', valable jusqu’au '.$resultat['lien']->expire_at->format('d/m/Y à H:i').'. Copiez-le pour le transmettre.')
            ->with('lienDerogation', ['url' => $resultat['url'], 'identifiants' => $resultat['identifiants']]);
    }

    /** Annulation d'un lien encore en attente. */
    public function destroyLien(Request $request, string $lien): RedirectResponse
    {
        $this->derogations->revoquer($request->user('admin'), $lien);

        return back()->with('success', 'Lien annulé : il ne peut plus servir.');
    }

    /**
     * Campagne, type de demande et ancien résident choisis dans la fenêtre, puis les autres champs validés.
     *
     * @return array{0: Campagne, 1: string, 2: ?Etudiant, 3: array}
     */
    private function choix(Request $request, array $regles, bool $lien = false): array
    {
        // Lien : l'ancien résident est retrouvé d'après le numéro ; saisie : il est choisi dans la fenêtre.
        $avecEtudiant = ! $lien && $request->input('volet') === 'readmission';
        $donnees = $request->validate([
            'campagne' => ['required', 'string'],
            'volet' => ['required', Rule::in(array_keys(DemandeParDerogation::LIBELLES_VOLETS))],
            'etudiant' => [$avecEtudiant ? 'required' : 'nullable', 'string'],
            ...$regles,
        ], [
            'volet.required' => 'Choisissez le type de demande.',
            'etudiant.required' => 'Choisissez l’ancien résident concerné.',
            'motif.required' => 'Le motif de la dérogation est obligatoire.',
            'motif.max' => 'Le motif ne doit pas dépasser 2 000 caractères.',
            'identifiants.required' => 'Saisissez le matricule ou le numéro de table de l’étudiant.',
            'identifiants.max' => 'Un lien ne peut pas concerner plus de '.DemandeParDerogation::MAX_BENEFICIAIRES.' étudiants.',
            'identifiants.*.required' => 'Un numéro est vide.',
            'identifiants.*.max' => 'Un numéro ne doit pas dépasser 50 caractères.',
            'duree.required' => 'Indiquez la durée de validité du lien.',
            'duree.min' => 'Le lien doit être valable au moins '.DemandeParDerogation::DUREE_MIN.' heure.',
            'duree.max' => 'Le lien ne peut pas être valable plus de '.DemandeParDerogation::DUREE_MAX.' heures (30 jours).',
        ]);
        $campagne = Campagne::findOrFail($donnees['campagne']);
        $etudiant = $avecEtudiant ? Etudiant::findOrFail($donnees['etudiant']) : null;

        return [$campagne, $donnees['volet'], $etudiant, $donnees];
    }
}
