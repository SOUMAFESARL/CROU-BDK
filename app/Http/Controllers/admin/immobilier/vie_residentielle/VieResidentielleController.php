<?php

namespace App\Http\Controllers\admin\immobilier\vie_residentielle;

use App\Http\Controllers\Controller;
use App\Models\AssignationChambre;
use App\Models\Chambre;
use App\Models\Cite;
use App\Models\Paiement;
use App\Models\Sanction;
use App\Models\DisciplinaryReport;
use App\Models\Loyer;
use App\Http\Services\OrdreTravailService;
use Carbon\Carbon;
use Inertia\Inertia;

class VieResidentielleController extends Controller
{
    private $ordreTravailService;

    public function __construct(OrdreTravailService $ordreTravailService)
    {
        $this->ordreTravailService = $ordreTravailService;
    }

    public function index()
    {
        $viewAccess = app(\App\Services\AdminViewAccess::class)->housing(auth('admin')->user());
        $citeIds = in_array(true, $viewAccess, true) ? Cite::query()->pluck('id_cite') : collect();
        $dansLesCites = fn ($query) => $query->whereIn('cite_id', $citeIds);

        // Occupation : places des chambres et affectations actives des cités.
        $globalCapacity = $viewAccess['occupation'] ? (int) Chambre::whereIn('cite_id', $citeIds)->sum('capacite_max') : 0;
        $globalOccupied = $viewAccess['occupation'] ? AssignationChambre::actives()->whereHas('chambre', $dansLesCites)->count() : 0;
        $globalReaffectations = 0;
        if ($viewAccess['occupation']) {
            $academicStart = Carbon::parse(explode('-', getAnneeUniversitaire())[0].'-09-01')->startOfDay();
            $globalReaffectations = AssignationChambre::where('statut', 'confirmee')
                ->where('type_assignation', 'reaffectation')
                ->where('date_assignation', '>=', $academicStart)
                ->whereHas('chambre', $dansLesCites)
                ->count();
        }

        // Loyers : dû et impayé cumulés ; le payé est borné à zéro pour chaque cité.
        $globalDue = 0.0;
        $globalPaid = 0.0;
        $globalUnpaid = 0.0;
        $loyers = $viewAccess['finance']
            ? Loyer::where('statut', '!=', 'annule')->whereIn('cite_id', $citeIds)->get(['cite_id', 'montant_total', 'solde_restant'])
            : collect();
        foreach ($loyers->groupBy('cite_id') as $loyersCite) {
            $due = (float) $loyersCite->sum(fn ($loyer) => max(0, (float) $loyer->montant_total));
            $unpaid = (float) $loyersCite->sum(fn ($loyer) => max(0, (float) $loyer->solde_restant));
            $globalDue += $due;
            $globalUnpaid += $unpaid;
            $globalPaid += max(0, $due - $unpaid);
        }

        // Maintenance. Ordres ouverts : en attente, en cours ou en attente de pièces ; « urgent » = priorité critique (seule valeur de OrdreTravail::PRIORITES).
        $ordresTravail = $viewAccess['maintenance'] ? $this->ordreTravailService->getAll() : collect();
        $statutsOuverts = ['en_attente', 'en_cours', 'en_attente_pieces'];
        $globalOTTotal = $ordresTravail->count();
        $globalOTResolus = $ordresTravail->where('statut', 'termine')->count();
        $globalOTEnCours = $ordresTravail->whereIn('statut', $statutsOuverts)->count();
        $globalOTUrgents = $ordresTravail->where('priorite', 'critique')->whereIn('statut', $statutsOuverts)->count();

        $paiementsDuMois = $viewAccess['finance'] ? Paiement::where('created_at', '>=', now()->startOfMonth())->count() : 0;
        $sanctionsActives = $viewAccess['discipline'] ? Sanction::where('statut', 'active')->count() : 0;
        $aTraiter = $viewAccess['discipline'] ? DisciplinaryReport::whereIn('statut', ['transmis', 'en_cours'])->count() : 0;
        $sejoursConfirmes = $viewAccess['contracts']
            ? AssignationChambre::where('statut', 'confirmee')->whereHas('chambre', $dansLesCites)->count() : 0;

        $globalOccupationRate = $globalCapacity > 0 ? round(($globalOccupied / $globalCapacity) * 100, 1) : 0;
        $globalRecoveryRate = $globalDue > 0 ? round(($globalPaid / $globalDue) * 100, 1) : 0;
        $globalImpayes = $globalDue > 0 ? round(min(100, $globalUnpaid / $globalDue * 100), 1) : 0;
        $globalReadmissionRate = $globalOccupied > 0 ? round(($globalReaffectations / max(1, $globalOccupied)) * 100, 1) : 0;
        
        // Taux global de résolution des OT
        $globalOTResolutionRate = $globalOTTotal > 0 
            ? round(($globalOTResolus / $globalOTTotal) * 100, 1) 
            : 0;

        // Indicateurs : un par bloc autorisé (les tendances codées en dur de l'ancien écran ne sont plus affichées).
        $kpis = array_values(array_filter([
            $viewAccess['occupation'] ? ['key' => 'occupation', 'label' => "Taux d'occupation", 'value' => $globalOccupationRate, 'unit' => '%', 'extra' => $globalOccupied.' lit(s) occupé(s)', 'tone' => 'green', 'highlight' => $globalOccupationRate < 90] : null,
            $viewAccess['finance'] ? ['key' => 'recouvrement', 'label' => 'Taux de recouvrement', 'value' => $globalRecoveryRate, 'unit' => '%', 'extra' => 'Objectif ≥ 90 %', 'tone' => 'blue', 'highlight' => $globalRecoveryRate < 90] : null,
            $viewAccess['finance'] ? ['key' => 'impayes', 'label' => "Taux d'impayés", 'value' => $globalImpayes, 'unit' => '%', 'extra' => $globalImpayes >= 10 ? 'À corriger' : 'Sous contrôle', 'tone' => 'amber', 'highlight' => $globalImpayes >= 10] : null,
            $viewAccess['occupation'] ? ['key' => 'readmission', 'label' => 'Taux de réadmission', 'value' => $globalReadmissionRate, 'unit' => '%', 'extra' => $globalReaffectations.' réaffectation(s)', 'tone' => 'plum', 'highlight' => false] : null,
            $viewAccess['maintenance'] ? ['key' => 'ot_en_cours', 'label' => 'OT en cours', 'value' => $globalOTEnCours, 'unit' => '', 'extra' => $globalOTUrgents.' urgent(s)', 'tone' => 'amber', 'highlight' => $globalOTUrgents > 0] : null,
            $viewAccess['maintenance'] ? ['key' => 'ot_resolution', 'label' => 'Résolution des OT', 'value' => $globalOTResolutionRate, 'unit' => '%', 'extra' => 'Objectif ≥ 85 %', 'tone' => 'green', 'highlight' => $globalOTResolutionRate < 85] : null,
        ]));

        $access = app(\App\Services\AdminAccess::class);
        $admin = auth('admin')->user();
        $url = fn (string $route, array $parametres = []) => $access->allows($admin, $route) ? route($route, $parametres) : null;

        // Raccourcis : lien seulement si la route est autorisée, compteur seulement si le bloc de données l'est.
        $raccourcis = array_values(array_filter([
            ['key' => 'etudiants', 'label' => 'Vie étudiante', 'description' => 'Dossier complet de l’étudiant', 'icon' => 'graduation-cap', 'href' => $url('admin.hebergement.vie_residentielle.etudiants.index'), 'badge' => null, 'alerte' => false],
            ['key' => 'paiements', 'label' => 'Paiements des loyers', 'description' => 'Encaissements et suivi des impayés', 'icon' => 'wallet', 'href' => $url('admin.hebergement.paiements.index'),
                'badge' => $viewAccess['finance'] ? $paiementsDuMois.' paiement(s) ce mois' : null, 'alerte' => false],
            ['key' => 'maintenance', 'label' => 'Maintenance', 'description' => 'Ordres de travail et interventions', 'icon' => 'wrench', 'href' => $url('admin.hebergement.maintenance.index'),
                'badge' => $viewAccess['maintenance'] ? $globalOTUrgents.' OT urgent(s)' : null, 'alerte' => $viewAccess['maintenance'] && $globalOTUrgents > 0],
            ['key' => 'annonces', 'label' => 'Annonces', 'description' => 'Diffuser une information aux résidents', 'icon' => 'megaphone', 'href' => $url('admin.hebergement.annonce.index'), 'badge' => null, 'alerte' => false],
            ['key' => 'incidents', 'label' => 'Rapports disciplinaires', 'description' => 'Transmission et décision du Service Sécurité', 'icon' => 'shield-alert', 'href' => $url('admin.hebergement.vie_residentielle.incidents.index'),
                'badge' => $viewAccess['discipline'] ? $aTraiter.' à traiter' : null, 'alerte' => $viewAccess['discipline'] && $aTraiter > 0],
            ['key' => 'sanctions', 'label' => 'Sanctions disciplinaires', 'description' => 'Avertissements, blâmes, suspensions', 'icon' => 'gavel', 'href' => $url('admin.hebergement.vie_residentielle.sanctions.index'),
                'badge' => $viewAccess['discipline'] ? $sanctionsActives.' active(s)' : null, 'alerte' => false],
            ['key' => 'departs', 'label' => 'Départs & états des lieux', 'description' => 'Sorties, contrats et états des lieux', 'icon' => 'door-open', 'href' => $url('admin.hebergement.depart_etat_des_lieux.depart'),
                'badge' => $viewAccess['contracts'] ? $sejoursConfirmes.' séjour(s) confirmé(s)' : null, 'alerte' => false],
        ], fn ($raccourci) => $raccourci['href'] !== null));

        return Inertia::render('Admin/Hebergement/VieResidentielle/Index', [
            'kpis' => $kpis,
            'raccourcis' => $raccourcis,
            'periode' => now()->year.'-'.(now()->year + 1),
            'miseAJour' => now()->format('d/m/Y H:i'),
        ]);
    }
}
