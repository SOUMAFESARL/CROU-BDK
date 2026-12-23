<?php

namespace App\Http\Controllers\api\etudiant;

use App\Http\Controllers\Controller;
use App\Http\Services\AbsenceService;
use App\Http\Services\Eligibilite\ResultatsAdmission;
use App\Http\Services\ReclamationService;
use App\Http\Services\RemboursementCautionService;
use App\Models\AbsenceEtudiant;
use App\Models\Reclamation;
use App\Models\RemboursementCaution;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class DemarchesController extends Controller
{
    private function json($data, int $status = 200)
    {
        return response()->json(['success' => true, 'data' => $data], $status)
            ->header('Cache-Control', 'private, no-store');
    }

    public function periode(ReclamationService $service)
    {
        $periode = $service->periodeOuverte();
        return $this->json([
            'periode' => $periode ? [
                'campagne' => $periode->campagne->libelle,
                'annee' => $periode->campagne->annee_campagne,
                'date_fin' => $periode->date_fin->toDateString(),
            ] : null,
            'types' => $periode ? collect($service->typesOuverts($periode->campagne))
                ->map(fn ($type) => ['value' => $type, 'label' => Reclamation::TYPES[$type]])->values() : [],
        ]);
    }

    public function reclamer(Request $request, ReclamationService $service)
    {
        $periode = $service->periodeOuverte();
        abort_unless($periode, 409, 'Les réclamations sont fermées.');
        $data = $request->validate([
            'nom_prenoms' => 'required|string|min:3|max:150',
            'num_bac_matricule' => 'required|string|max:50',
            'type_demande' => ['required', Rule::in($service->typesOuverts($periode->campagne))],
            'motif' => 'required|string|min:10|max:2000',
        ]);
        return $this->json(['numero' => $service->deposer($periode, $data)->numero], 201);
    }

    public function campagnes(ResultatsAdmission $service)
    {
        return $this->json($service->campagnesConsultables()->map(fn ($c) => $c->only('libelle', 'annee_campagne'))->values());
    }

    public function resultat(Request $request, ResultatsAdmission $service)
    {
        $data = $request->validate(['numero' => 'required|string|max:50']);
        return $this->json($service->consulter($data['numero']));
    }

    private function pagination(Request $request, array $statuts): array
    {
        return $request->validate([
            'statut' => ['sometimes', Rule::in(array_keys($statuts))],
            'page' => 'sometimes|integer|min:1',
            'per_page' => 'sometimes|integer|between:1,100',
        ]);
    }

    private function detailAbsence(AbsenceEtudiant $a): array
    {
        return $a->only('numero', 'type', 'date_depart', 'date_retour', 'motif', 'statut', 'decide_at', 'commentaire_decision') + [
            'id' => $a->getKey(),
            'libelle' => AbsenceEtudiant::STATUTS[$a->statut] ?? $a->statut,
            'fiche_url' => route('api.student.absences.fiche', $a->getKey()),
        ];
    }

    public function absences(Request $request)
    {
        $f = $this->pagination($request, AbsenceEtudiant::STATUTS);
        $liste = AbsenceEtudiant::withTrashed()->where('etudiant_id', $request->user()->getKey())
            ->when(isset($f['statut']), fn ($q) => $q->where('statut', $f['statut']))
            ->latest()->orderByDesc('id_absence')->paginate($f['per_page'] ?? 15)->withQueryString()
            ->through(fn ($a) => $this->detailAbsence($a));
        return $this->json(['types' => AbsenceEtudiant::TYPES, 'statuts' => AbsenceEtudiant::STATUTS, 'demandes' => $liste]);
    }

    public function demanderAbsence(Request $request, AbsenceService $service)
    {
        $data = $request->validate([
            'type' => ['required', Rule::in(array_keys(AbsenceEtudiant::TYPES))],
            'date_depart' => ['required', 'date_format:Y-m-d\TH:i', 'after:now'],
            'date_retour' => ['required', 'date_format:Y-m-d\TH:i', 'after:date_depart'],
            'motif' => 'required|string',
        ]);
        return $this->json($this->detailAbsence($service->demander($request->user(), $data)), 201);
    }

    private function trouverAbsence(Request $request, string $id, bool $archives = true): AbsenceEtudiant
    {
        return AbsenceEtudiant::withTrashed($archives)->where('etudiant_id', $request->user()->getKey())->findOrFail($id);
    }

    public function absence(Request $request, string $id)
    {
        return $this->json($this->detailAbsence($this->trouverAbsence($request, $id)));
    }

    public function annuler(Request $request, string $id, AbsenceService $service)
    {
        $service->annuler($this->trouverAbsence($request, $id, false));
        return $this->absence($request, $id);
    }

    public function fiche(Request $request, string $id, AbsenceService $service)
    {
        return $service->fiche($this->trouverAbsence($request, $id), true);
    }

    private function detailCaution(RemboursementCaution $d): array
    {
        return $d->only('reference', 'statut', 'created_at', 'motif_rejet') + [
            'id' => $d->getKey(),
            'libelle' => $d->statut_label,
            'montant_du' => $d->montantDu(),
            'recu_url' => $d->statut === RemboursementCaution::VERSE ? route('api.student.caution.recu', $d->getKey()) : null,
        ];
    }

    public function cautions(Request $request, RemboursementCautionService $service)
    {
        $f = $this->pagination($request, RemboursementCaution::STATUTS);
        $eligibilite = $service->eligibilite($request->user());
        $liste = RemboursementCaution::with('decompte')->where('etudiant_id', $request->user()->getKey())
            ->when(isset($f['statut']), fn ($q) => $q->where('statut', $f['statut']))
            ->latest()->paginate($f['per_page'] ?? 15)->withQueryString()
            ->through(fn ($d) => $this->detailCaution($d));
        return $this->json(['raison' => $eligibilite['raison'], 'statuts' => RemboursementCaution::STATUTS, 'demandes' => $liste]);
    }

    private function engagement(Request $request): array
    {
        return $request->validate(['observations' => 'nullable|string|max:1000', 'certification' => 'accepted']);
    }

    public function demanderCaution(Request $request, RemboursementCautionService $service)
    {
        return $this->json($this->detailCaution($service->demander($request->user(), $this->engagement($request))), 201);
    }

    private function trouverCaution(Request $request, string $id): RemboursementCaution
    {
        return RemboursementCaution::where('etudiant_id', $request->user()->getKey())->findOrFail($id);
    }

    public function caution(Request $request, string $id)
    {
        return $this->json($this->detailCaution($this->trouverCaution($request, $id)));
    }

    public function valider(Request $request, string $id, RemboursementCautionService $service)
    {
        $dossier = $this->trouverCaution($request, $id);
        return $this->json($this->detailCaution($service->confirmer($request->user(), $dossier, $this->engagement($request))));
    }

    public function recu(Request $request, string $id, RemboursementCautionService $service)
    {
        return $service->recu($this->trouverCaution($request, $id));
    }
}
