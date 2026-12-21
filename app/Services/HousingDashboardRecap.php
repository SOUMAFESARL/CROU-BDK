<?php

namespace App\Services;

use App\Http\Services\DemandeParDerogation;
use App\Http\Services\Eligibilite\RecevabiliteDemandes;
use App\Http\Services\Eligibilite\ResultatsAdmission;
use App\Http\Services\LoyerService;
use App\Models\AbsenceEtudiant;
use App\Models\AdmissionDerogation;
use App\Models\Annonce;
use App\Models\AssignationChambre;
use App\Models\Campagne;
use App\Models\Chambre;
use App\Models\Cite;
use App\Models\DemandeEtudiant;
use App\Models\DepartureRequest;
use App\Models\DisciplinaryReport;
use App\Models\Equipement;
use App\Models\Etudiant;
use App\Models\OrdreTravail;
use App\Models\ProcesVerbal;
use App\Models\ProcesVerbalImport;
use App\Models\Reaffectation;
use App\Models\Reclamation;
use App\Models\User;
use App\Repositories\EtudiantRepository;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;

/**
 * Récapitulatif du tableau de bord : une carte par module de « Gestion Hébergement » (config/admin_menu.php),
 * avec ses chiffres clés. Seuls les modules que l'utilisateur peut ouvrir sont calculés et renvoyés
 * (même règle que le menu : permission de la route et module actif, cf. AdminAccess).
 */
class HousingDashboardRecap
{
    /** Modules de configuration ou de synthèse : pas de chiffres d'activité à récapituler. */
    private const EXCLUS = ['admin.hebergement.reporting.index', 'admin.hebergement.parametrage-herb.index'];

    /**
     * Ordre des cartes, par priorité pour la direction : finances, admissions, occupation, incidents, puis le suivi courant.
     * Un module absent de la liste vient après, dans l'ordre du menu.
     */
    private const ORDRE = [
        'admin.hebergement.paiements.index',
        'admin.hebergement.campagnes_admission.campagnes',
        'admin.hebergement.resultats.index',
        'admin.hebergement.parc-immobilier.index',
        'admin.hebergement.residents_contrat.admission',
        'admin.hebergement.maintenance.index',
        'admin.hebergement.vie_residentielle.incidents.index',
        'admin.hebergement.reclamations.index',
        'admin.hebergement.depart_etat_des_lieux.depart',
        'admin.hebergement.reaffectations.index',
        'admin.hebergement.absences.index',
        'admin.hebergement.equipements.index',
        'admin.hebergement.vie_residentielle.index',
        'admin.hebergement.annonce.index',
        'admin.hebergement.proces_verbaux.index',
    ];

    /** Route du module => méthode qui calcule ses chiffres clés. */
    private const INDICATEURS = [
        'admin.hebergement.parc-immobilier.index' => 'parc',
        'admin.hebergement.equipements.index' => 'stocks',
        'admin.hebergement.campagnes_admission.campagnes' => 'campagnes',
        'admin.hebergement.resultats.index' => 'resultats',
        'admin.hebergement.reclamations.index' => 'reclamations',
        'admin.hebergement.proces_verbaux.index' => 'procesVerbaux',
        'admin.hebergement.residents_contrat.admission' => 'residents',
        'admin.hebergement.reaffectations.index' => 'reaffectations',
        'admin.hebergement.absences.index' => 'absences',
        'admin.hebergement.paiements.index' => 'paiements',
        'admin.hebergement.vie_residentielle.index' => 'vieResidentielle',
        'admin.hebergement.annonce.index' => 'annonces',
        'admin.hebergement.vie_residentielle.incidents.index' => 'discipline',
        'admin.hebergement.maintenance.index' => 'maintenance',
        'admin.hebergement.depart_etat_des_lieux.depart' => 'departs',
    ];

    /** Couleurs de la charte (mêmes teintes que les graphiques du tableau de bord). */
    private const VERT = '#006400';

    private const VERT_CLAIR = '#86BB46';

    private const VERT_PALE = '#C9E4A8';

    private const ORANGE = '#FAAB04';

    private const GRIS = '#54595F';

    private const GRIS_CLAIR = '#B8BEC4';

    private const ROUGE = '#DC2626';

    public function __construct(private AdminAccess $access) {}

    /**
     * @return list<array{key: string, label: string, icon: string, href: string, color: ?string, description: ?string,
     *     chart: ?array{kind: string, title: string, center: ?string, caption: ?string,
     *         items: list<array{label: string, value: float, display: string, color: string}>},
     *     attention: ?string, unavailable: bool}>
     */
    public function forUser(User $user): array
    {
        $menu = collect(config('admin_menu', []))->firstWhere('route', 'admin.hebergement.index');
        $rang = array_flip(self::ORDRE);

        return collect($menu['children'] ?? [])
            ->values()
            // Par priorité (ORDRE), puis dans l'ordre du menu.
            ->sortBy(fn (array $module, int $index) => [$rang[$module['route']] ?? count(self::ORDRE), $index])
            ->reject(fn (array $module) => in_array($module['route'], self::EXCLUS, true))
            ->filter(fn (array $module) => Route::has($module['route']) && $this->access->allows($user, $module['route']))
            ->map(function (array $module) use ($user) {
                $methode = self::INDICATEURS[$module['route']] ?? null;
                $graphique = $methode ? $this->safe(fn () => $this->$methode($user)) : null;

                return [
                    'key' => $module['route'],
                    'label' => $module['label'],
                    'icon' => $module['icon'],
                    'href' => route($module['route'], $module['params'] ?? []),
                    'color' => $module['color'] ?? null,
                    'description' => $module['description'] ?? null,
                    'chart' => $graphique ? Arr::except($graphique, 'attention') : null,
                    // Point d'attention du module (ex. « 3 à traiter »), affiché dans l'en-tête du graphique.
                    'attention' => $graphique['attention'] ?? null,
                    // Données momentanément illisibles (table absente, erreur SQL) : le panneau reste, sans graphique.
                    'unavailable' => $methode !== null && $graphique === null,
                ];
            })
            ->values()
            ->all();
    }

    /**
     * Graphique d'un module. `donut` : anneau, total au centre et légende ; `bars` : barres horizontales par catégorie ;
     * `columns` : colonnes par catégorie ou par mois ; `area` : courbe des six derniers mois.
     *
     * @param  list<array{0: string, 1: int|float, 2: string, 3?: string}>  $items  [libellé, valeur, couleur, affichage]
     */
    private function chart(string $kind, string $title, array $items, ?string $center = null, ?string $caption = null, ?string $attention = null): array
    {
        return [
            'kind' => $kind,
            'title' => $title,
            'center' => $center,
            'caption' => $caption,
            'items' => array_map(fn (array $item) => [
                'label' => $item[0],
                'value' => (float) $item[1],
                'display' => $item[3] ?? $this->nombre($item[1]),
                'color' => $item[2],
            ], $items),
            'attention' => $attention,
        ];
    }

    private function nombre(int|float $valeur): string
    {
        return number_format($valeur, 0, ',', ' ');
    }

    private function pluriel(int $nombre, string $singulier, string $pluriel): string
    {
        return $this->nombre($nombre).' '.($nombre > 1 ? $pluriel : $singulier);
    }

    /** @return \Illuminate\Support\Collection<string, int> nombre de lignes par valeur de `$colonne` */
    private function compter($query, string $colonne = 'statut')
    {
        return $query->selectRaw($colonne.', count(*) as total')->groupBy($colonne)->pluck('total', $colonne)->map(fn ($total) => (int) $total);
    }

    /** Six derniers mois (du plus ancien au mois courant) : clé `Y-m` => libellé court. */
    private function sixMois(): array
    {
        return collect(range(5, 0))->mapWithKeys(function (int $recul) {
            $mois = now()->startOfMonth()->subMonths($recul);

            return [$mois->format('Y-m') => ucfirst($mois->locale('fr')->translatedFormat('M Y'))];
        })->all();
    }

    /**
     * Courbe des six derniers mois : nombre de lignes de `$query` par mois de `$colonne`.
     *
     * @return list<array{0: string, 1: int, 2: string}>
     */
    private function parMois($query, string $colonne, string $couleur): array
    {
        $debut = now()->startOfMonth()->subMonths(5);
        $compteurs = (clone $query)->where($colonne, '>=', $debut)->where($colonne, '<=', now())->pluck($colonne)
            ->filter()->countBy(fn ($date) => Carbon::parse($date)->format('Y-m'));

        return collect($this->sixMois())->map(fn ($libelle, $cle) => [$libelle, $compteurs[$cle] ?? 0, $couleur])->values()->all();
    }

    private function parc(): array
    {
        $etats = $this->compter(Chambre::query()->whereNotNull('numero_chambre'), 'etat');
        // Une chambre n'est « occupée » qu'une fois pleine (Chambre::actualiserOccupation) : une chambre qui a des résidents
        // et encore une place libre reste « disponible ». Elle est comptée à part pour que le graphique reflète les résidents.
        $partielles = Chambre::query()->whereNotNull('numero_chambre')->where('etat', 'disponible')->where('occupants_actuels', '>', 0)->count();
        $couleurs = ['disponible' => self::VERT_CLAIR, 'occupee' => self::VERT, 'reservee' => self::ORANGE, 'maintenance' => self::GRIS, 'hors_service' => self::ROUGE, 'fermee' => self::GRIS_CLAIR];
        $indisponibles = (int) (($etats['maintenance'] ?? 0) + ($etats['hors_service'] ?? 0) + ($etats['fermee'] ?? 0));
        $items = collect(Chambre::ETATS)->flatMap(fn ($libelle, $etat) => $etat === 'disponible'
            ? [[$libelle, max(0, ($etats[$etat] ?? 0) - $partielles), $couleurs[$etat]], ['Partiellement occupée', $partielles, self::VERT_PALE]]
            : [[$libelle, $etats[$etat] ?? 0, $couleurs[$etat] ?? self::GRIS]]);

        return $this->chart('donut', 'Chambres par état',
            $items->values()->all(),
            $this->nombre($etats->sum()), 'chambres',
            $indisponibles > 0 ? $this->pluriel($indisponibles, 'chambre indisponible', 'chambres indisponibles') : null);
    }

    private function stocks(): array
    {
        $materiels = Equipement::with('mouvements')->get();
        $rupture = $materiels->filter(fn ($materiel) => $materiel->stock_actuel <= 0)->count();
        $faible = $materiels->filter(fn ($materiel) => $materiel->stock_actuel > 0 && $materiel->stock_actuel <= $materiel->threshold)->count();
        $alertes = $rupture + $faible;

        return $this->chart('donut', 'État des stocks', [
            ['Disponible', $materiels->count() - $alertes, self::VERT],
            ['Stock faible', $faible, self::ORANGE],
            ['En rupture', $rupture, self::ROUGE],
        ], $this->nombre($materiels->count()), 'références', $alertes > 0 ? $this->pluriel($alertes, 'référence à réapprovisionner', 'références à réapprovisionner') : null);
    }

    /**
     * Mêmes compteurs et mêmes droits que les indicateurs de la page Admissions (CampagnesAdmissionController::pageAdmissions),
     * sur sa campagne par défaut (la campagne active, sinon la plus récente) : un onglet que le rôle ne peut pas ouvrir
     * n'est pas affiché.
     */
    private function campagnes(User $user): array
    {
        $permissions = app(AdmissionPermissions::class);
        $repository = app(EtudiantRepository::class);
        $recevabilite = app(RecevabiliteDemandes::class);
        $active = Campagne::query()->where('statut', 'active')->orderByDesc('created_at')->first();
        $campagne = $active ?? Campagne::query()->orderByDesc('created_at')->first();
        // Campagne des étudiants admis à loger : la campagne affichée ; pour les listes définitives, la campagne active,
        // à défaut celle de la demande la plus récente (CampagnesAdmissionController::campagneAdmis).
        $parDemande = fn () => DemandeEtudiant::query()->whereHas('campagne')->orderByDesc('created_at')->value('campagne_id');
        $admisOnglets = $campagne ? (string) $campagne->getKey() : $parDemande();
        $admisDefinitives = $active ? (string) $active->getKey() : $parDemande();
        $population = $repository->getPopulationDemandes($admisOnglets === null ? null : (string) $admisOnglets);
        // Onglets de la liste des demandes : demandes en cours déposées pour la campagne affichée.
        $populationCampagne = $campagne
            ? $population->filter(fn (Etudiant $etudiant) => (string) $etudiant->derniereDemande?->campagne_id === (string) $campagne->getKey())->values()
            : $population;
        $classement = $recevabilite->classer($populationCampagne);
        $voir = fn (string $etat) => $permissions->url($user, $etat) !== null;

        $items = [];
        if ($voir('recevables')) {
            $items[] = ['Recevables', count($classement['recevables']), self::VERT_CLAIR];
        }
        if ($voir('rejetees')) {
            $items[] = ['Non recevables', count($classement['rejetees']), self::GRIS];
        }
        if ($voir('refusees')) {
            $items[] = ['Refusées', count($classement['refusees']), self::ROUGE];
        }
        if ($voir('toutes') && $campagne) {
            $items[] = ['Par dérogation', $this->demandesParDerogation($repository, $campagne), self::ORANGE];
        }
        $commission = $permissions->sections($user, 'validees');
        if ($commission !== []) {
            $items[] = ['Rapport de la commission', (isset($commission['validees']) ? count($classement['validees']) : 0)
                + (isset($commission['attente']) ? count($classement['en_attente']) : 0), self::VERT_PALE];
        }
        $definitives = $permissions->sections($user, 'definitives');
        if ($definitives !== []) {
            $populationDefinitives = (string) $admisDefinitives === (string) $admisOnglets ? $population
                : $repository->getPopulationDemandes($admisDefinitives === null ? null : (string) $admisDefinitives);
            $retenus = $recevabilite->classer($populationDefinitives)['definitives'];
            $items[] = ['Listes définitives', count($definitives) === 2 ? count($retenus) : $populationDefinitives->whereIn('id_etudiant', $retenus)
                ->filter(fn (Etudiant $etudiant) => isset($definitives[$etudiant->derniereDemande?->liste_approbation_commission === 'attente' ? 'attente' : 'validees']))
                ->count(), self::VERT];
        }
        $toutes = $voir('toutes') ? ($campagne ? $repository->demandesCampagne((string) $campagne->getKey())->count() : $populationCampagne->count()) : null;
        $ouvertes = Campagne::query()->admissionsOuvertes()->count();

        return $this->chart('bars', 'Demandes'.($campagne?->libelle ? ' — '.$campagne->libelle : ''), $items,
            $toutes === null ? null : $this->nombre($toutes), $toutes === null ? null : ($toutes > 1 ? 'demandes au total' : 'demande au total'),
            $ouvertes > 0 ? $this->pluriel($ouvertes, 'campagne ouverte', 'campagnes ouvertes') : null);
    }

    /** Demandes par dérogation de la campagne (dérogation `integration` approuvée, docs/notes/demande-par-derogation.md). */
    private function demandesParDerogation(EtudiantRepository $repository, Campagne $campagne): int
    {
        if (! Schema::hasTable('admission_derogations') || ! Schema::hasColumn('admission_derogations', 'type')) {
            return 0;
        }

        return $repository->demandesCampagne((string) $campagne->getKey())
            ->whereIn('id_demande', AdmissionDerogation::query()->select('demande_id')
                ->where('type', DemandeParDerogation::TYPE)->where('status', 'approved'))
            ->pluck('etudiant_id')->unique()->count();
    }

    private function resultats(): array
    {
        $resultats = app(ResultatsAdmission::class);
        $compteurs = collect();
        if ($resultats->disponible()) {
            // Dernière campagne publiée : celle affichée par défaut sur la page Résultats.
            $campagne = DB::table(ResultatsAdmission::TABLE)->groupBy('campagne_id')
                ->selectRaw('campagne_id, max(publie_at) as publie_at')->orderByDesc('publie_at')->value('campagne_id');
            $compteurs = $campagne === null ? collect() : $this->compter(DB::table(ResultatsAdmission::TABLE)->where('campagne_id', $campagne), 'resultat');
        }

        return $this->chart('bars', 'Dernière campagne publiée', [
            ['Admis', $compteurs[ResultatsAdmission::ADMIS] ?? 0, self::VERT],
            ['File d’attente', $compteurs[ResultatsAdmission::RECEVABLE_NON_ADMIS] ?? 0, self::ORANGE],
            ['Non recevables', $compteurs[ResultatsAdmission::NON_RECEVABLE] ?? 0, self::ROUGE],
        ], $this->nombre($compteurs->sum()), 'résultats publiés');
    }

    private function reclamations(): array
    {
        $compteurs = $this->compter(Reclamation::query());
        $attente = $compteurs[Reclamation::EN_ATTENTE] ?? 0;

        return $this->chart('columns', 'Suivi des réclamations', [
            ['À traiter', $attente, self::ORANGE],
            ['Acceptées', $compteurs[Reclamation::ACCEPTEE] ?? 0, self::VERT],
            ['Rejetées', $compteurs[Reclamation::REJETEE] ?? 0, self::ROUGE],
        ], $this->nombre($compteurs->sum()), 'réclamations', $attente > 0 ? $this->pluriel($attente, 'à traiter', 'à traiter') : null);
    }

    private function procesVerbaux(): array
    {
        $listes = ProcesVerbalImport::query()->latest('created_at')->limit(6)->get(['id_import', 'titre']);
        $lignes = $this->compter(ProcesVerbal::query()->whereIn('import_id', $listes->pluck('id_import')), 'import_id');

        return $this->chart('bars', 'Lignes par liste importée (6 dernières)',
            $listes->map(fn ($liste) => [$liste->titre, $lignes[$liste->id_import] ?? 0, self::VERT])->all());
    }

    private function residents(): array
    {
        return $this->chart('area', 'Entrées des six derniers mois',
            $this->parMois(AssignationChambre::query()->where('statut', 'confirmee'), 'date_assignation', self::VERT_CLAIR),
            $this->nombre(AssignationChambre::actives()->distinct()->count('etudiant_id')), 'résidents logés');
    }

    private function reaffectations(): array
    {
        $compteurs = $this->compter(Reaffectation::query());
        $couleurs = [Reaffectation::ATTENTE_ACCORD => self::VERT_PALE, Reaffectation::EN_ATTENTE => self::ORANGE, Reaffectation::VALIDEE => self::VERT,
            Reaffectation::REJETEE => self::ROUGE, Reaffectation::REFUS_TIERS => self::GRIS, Reaffectation::ANNULEE => self::GRIS_CLAIR];
        $ouvertes = (int) collect(Reaffectation::OUVERTS)->sum(fn ($statut) => $compteurs[$statut] ?? 0);

        return $this->chart('bars', 'Demandes par statut',
            collect(Reaffectation::STATUTS)->map(fn ($libelle, $statut) => [$libelle, $compteurs[$statut] ?? 0, $couleurs[$statut] ?? self::GRIS])->values()->all(),
            $this->nombre($compteurs->sum()), 'demandes', $ouvertes > 0 ? $this->pluriel($ouvertes, 'demande en cours', 'demandes en cours') : null);
    }

    private function absences(): array
    {
        $attente = AbsenceEtudiant::query()->where('statut', AbsenceEtudiant::EN_ATTENTE)->count();
        $absents = AbsenceEtudiant::query()->where('statut', AbsenceEtudiant::ACCORDEE)
            ->where('date_depart', '<=', now())->where('date_retour', '>=', now())->count();

        return $this->chart('area', 'Demandes des six derniers mois',
            $this->parMois(AbsenceEtudiant::query(), 'created_at', self::ORANGE),
            $this->nombre($absents), $absents > 1 ? 'résidents absents' : 'résident absent',
            $attente > 0 ? $this->pluriel($attente, 'demande à traiter', 'demandes à traiter') : null);
    }

    private function paiements(): array
    {
        // Même calcul que les indicateurs de la page Paiements sur sa campagne par défaut (la campagne active, sinon la plus récente) :
        // soldes de la table `loyers` + mois écoulés non facturés des résidents.
        $campagnes = Campagne::query()->orderByDesc('created_at')->get(['id_campagne', 'statut']);
        $campagneId = ($campagnes->firstWhere('statut', 'active') ?? $campagnes->first())?->id_campagne;
        $loyers = app(LoyerService::class)->getStatistiquesLoyers(null, null, null, $campagneId);
        $nonFactures = app(EtudiantPaiements::class)->moisNonFacturesDesResidents($campagneId);
        $paye = max(0, (float) ($loyers['total_paye'] ?? 0));
        $impaye = max(0, (float) ($loyers['total_solde_restant'] ?? 0) + (float) ($nonFactures['montant'] ?? 0));
        $enRetard = (int) ($loyers['nombre_en_retard'] ?? 0) + (int) ($nonFactures['enRetard'] ?? 0);
        $du = $paye + $impaye;

        return $this->chart('donut', 'Recouvrement des loyers (campagne en cours)', [
            ['Payé', $paye, self::VERT, formatSystemAmount($paye)],
            ['Impayés', $impaye, self::ORANGE, formatSystemAmount($impaye)],
        ], ($du > 0 ? str_replace('.', ',', (string) round(100 * $paye / $du, 1)) : '0').' %', 'taux de recouvrement',
            $enRetard > 0 ? $this->pluriel($enRetard, 'loyer en retard', 'loyers en retard') : null);
    }

    private function vieResidentielle(): array
    {
        $parCite = AssignationChambre::actives()->with('chambre:id_chambre,cite_id')->get(['id_assignation', 'chambre_id'])
            ->countBy(fn ($assignation) => $assignation->chambre?->cite_id);
        $cites = Cite::query()->orderBy('name')->get(['id_cite', 'name']);

        return $this->chart('bars', 'Résidents par cité',
            $cites->map(fn ($cite) => [$cite->name ?: 'Cité sans nom', $parCite[$cite->id_cite] ?? 0, self::VERT])->all());
    }

    private function annonces(): array
    {
        $planifiees = Annonce::query()->where('statut', 'planifie')->count();

        return $this->chart('columns', 'Annonces publiées par mois',
            $this->parMois(Annonce::query()->where('statut', 'publie'), 'date_publication', self::VERT),
            $this->nombre(Annonce::query()->where('statut', 'publie')->count()), 'annonces publiées',
            $planifiees > 0 ? $this->pluriel($planifiees, 'annonce planifiée', 'annonces planifiées') : null);
    }

    private function discipline(): array
    {
        $compteurs = $this->compter(DisciplinaryReport::query());
        $aTraiter = ($compteurs['transmis'] ?? 0) + ($compteurs['en_cours'] ?? 0);

        return $this->chart('area', 'Incidents des six derniers mois',
            $this->parMois(DisciplinaryReport::query(), 'date_incident', self::ROUGE),
            $this->nombre($compteurs->sum()), 'rapports au total',
            $aTraiter > 0 ? $this->pluriel($aTraiter, 'rapport à traiter', 'rapports à traiter') : null);
    }

    private function maintenance(): array
    {
        $compteurs = $this->compter(OrdreTravail::query());
        $urgents = OrdreTravail::query()->enCours()->whereIn('priorite', ['critique', 'urgente', 'urgent'])->count();

        return $this->chart('bars', 'Interventions par statut', [
            ['En attente', $compteurs['en_attente'] ?? 0, self::ORANGE],
            ['En cours', $compteurs['en_cours'] ?? 0, self::VERT_CLAIR],
            ['Attente de pièces', $compteurs['en_attente_pieces'] ?? 0, self::VERT_PALE],
            ['Terminées', $compteurs['termine'] ?? 0, self::VERT],
            ['Reportées', $compteurs['reporte'] ?? 0, self::GRIS],
            ['Annulées', $compteurs['annule'] ?? 0, self::GRIS_CLAIR],
        ], $this->nombre($compteurs->sum()), 'interventions', $urgents > 0 ? $this->pluriel($urgents, 'urgente', 'urgentes') : null);
    }

    private function departs(): array
    {
        $compteurs = $this->compter(DepartureRequest::query());
        $attente = $compteurs['en_attente'] ?? 0;

        return $this->chart('columns', 'Demandes de sortie', [
            ['En attente', $attente, self::ORANGE],
            ['Approuvées', $compteurs['approuvee'] ?? 0, self::VERT_CLAIR],
            ['Clôturées', $compteurs['cloturee'] ?? 0, self::VERT],
            ['Refusées', $compteurs['refusee'] ?? 0, self::ROUGE],
            ['Annulées', ($compteurs['annulee'] ?? 0) + ($compteurs['archivee'] ?? 0), self::GRIS_CLAIR],
        ], $this->nombre($compteurs->sum()), 'demandes', $attente > 0 ? $this->pluriel($attente, 'demande à traiter', 'demandes à traiter') : null);
    }

    /** Une erreur de lecture ne casse pas le tableau de bord : le panneau s'affiche sans graphique. */
    private function safe(callable $calcul): ?array
    {
        try {
            return $calcul();
        } catch (\Throwable $exception) {
            Log::warning('Récapitulatif du tableau de bord indisponible', ['message' => $exception->getMessage()]);

            return null;
        }
    }
}
