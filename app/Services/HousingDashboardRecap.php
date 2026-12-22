<?php

namespace App\Services;

use App\Http\Services\AttributionRules;
use App\Http\Services\DemandeParDerogation;
use App\Http\Services\Eligibilite\RecevabiliteDemandes;
use App\Http\Services\LoyerService;
use App\Models\AbsenceEtudiant;
use App\Models\AdmissionDerogation;
use App\Models\AssignationChambre;
use App\Models\Campagne;
use App\Models\Chambre;
use App\Models\DemandeEtudiant;
use App\Models\DepartureRequest;
use App\Models\DisciplinaryReport;
use App\Models\Equipement;
use App\Models\Etudiant;
use App\Models\Genre;
use App\Models\OrdreTravail;
use App\Models\Reaffectation;
use App\Models\User;
use App\Repositories\EtudiantRepository;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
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
    /**
     * Modules sans carte : configuration ou synthèse (pas de chiffres d'activité à récapituler), et « Résultats
     * d'admission », « Réclamations » et « Vie résidentielle », retirés du tableau de bord à la demande de l'utilisateur
     * (2026-12-21), puis « Procès-verbaux » et « Annonces » (2026-12-22).
     */
    private const EXCLUS = ['admin.hebergement.reporting.index', 'admin.hebergement.parametrage-herb.index', 'admin.hebergement.resultats.index',
        'admin.hebergement.reclamations.index', 'admin.hebergement.vie_residentielle.index', 'admin.hebergement.proces_verbaux.index',
        'admin.hebergement.annonce.index'];

    /**
     * Ordre des cartes, par priorité pour la direction : finances, admissions, occupation, puis le suivi courant.
     * « Maintenance » et « Réaffectations » se suivent : elles partagent une ligne du tableau de bord (moitié de la
     * largeur chacune, `HALF_CARDS` de Dashboard/Index.tsx) ; « Discipline » vient après elles (page 3).
     * Un module absent de la liste vient après, dans l'ordre du menu.
     */
    private const ORDRE = [
        'admin.hebergement.paiements.index',
        'admin.hebergement.campagnes_admission.campagnes',
        'admin.hebergement.parc-immobilier.index',
        'admin.hebergement.residents_contrat.admission',
        'admin.hebergement.depart_etat_des_lieux.depart',
        'admin.hebergement.maintenance.index',
        'admin.hebergement.reaffectations.index',
        'admin.hebergement.vie_residentielle.incidents.index',
        'admin.hebergement.absences.index',
        'admin.hebergement.equipements.index',
    ];

    /** Route du module => méthode qui calcule ses chiffres clés. */
    private const INDICATEURS = [
        'admin.hebergement.parc-immobilier.index' => 'parc',
        'admin.hebergement.equipements.index' => 'stocks',
        'admin.hebergement.campagnes_admission.campagnes' => 'campagnes',
        'admin.hebergement.residents_contrat.admission' => 'residents',
        'admin.hebergement.reaffectations.index' => 'reaffectations',
        'admin.hebergement.absences.index' => 'absences',
        'admin.hebergement.paiements.index' => 'paiements',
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

    /**
     * Teintes des cartes KPI (`KPI_TONES` de stat-card.tsx) : part (version plus foncée du fond de la carte),
     * fond de la carte (ligne de légende) et texte de la carte (libellé, contraste ≥ 6:1 sur la part).
     * `blue` : carte « Étudiants enregistrés » ; `plum` : carte « Interventions ouvertes ».
     */
    private const KPI_BLEU = ['#9DBFE8', '#E3EEFA', '#0B3A6E'];

    private const KPI_PRUNE = ['#E2AFCB', '#F8E4EF', '#6E1F4E'];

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
     * `columns` : colonnes par catégorie ou par mois ; `area` : courbe des six derniers mois ; `pie` : camembert plein,
     * libellé et nombre dans chaque part (shadcn « Pie Chart - Label List ») ; `breakdown` : anneau et
     * tableau (nombre, lien), complété par l'appelant (`period`).
     *
     * @param  list<array{0: string, 1: int|float, 2: ?string, 3?: ?string, 4?: array<string, mixed>}>  $items  [libellé, valeur, couleur, affichage, clés en plus]
     */
    private function chart(string $kind, string $title, array $items, ?string $center = null, ?string $caption = null, ?string $attention = null): array
    {
        return [
            'kind' => $kind,
            'title' => $title,
            'center' => $center,
            'caption' => $caption,
            // `$item[4]` : clés propres à un type de graphique (ex. `href`, `overlap` du type `breakdown`, `legend`, `text` du type `pie`).
            'items' => array_map(fn (array $item) => [
                'label' => $item[0],
                'value' => (float) $item[1],
                'display' => $item[3] ?? $this->nombre($item[1]),
                'color' => $item[2],
            ] + ($item[4] ?? []), $items),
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
        // Ligne du tableau : lien vers l'onglet de la page Admissions (le rôle peut l'ouvrir, sinon la ligne est absente).
        $lien = fn (string $etat, array $plus = []) => ['href' => $permissions->url($user, $etat)] + $plus;

        $items = [];
        $recevables = $voir('recevables');
        if ($recevables) {
            // Historique compris, comme la page « Demandes recevables » : demandes à décider, validées, en file d'attente
            // et approuvées en liste définitive (`RecevabiliteDemandes::suites`).
            $items[] = ['Recevables', count(RecevabiliteDemandes::suites($classement)), self::VERT_CLAIR, null, $lien('recevables')];
        }
        if ($voir('rejetees')) {
            $items[] = ['Non recevables', count($classement['rejetees']), self::GRIS, null, $lien('rejetees')];
        }
        if ($voir('refusees')) {
            $items[] = ['Refusées', count($classement['refusees']), self::ROUGE, null, $lien('refusees')];
        }
        $definitives = $permissions->sections($user, 'definitives');
        if ($definitives !== []) {
            $populationDefinitives = (string) $admisDefinitives === (string) $admisOnglets ? $population
                : $repository->getPopulationDemandes($admisDefinitives === null ? null : (string) $admisDefinitives);
            $retenus = $recevabilite->classer($populationDefinitives)['definitives'];
            // Déjà comptées parmi les recevables (historique) : ligne « dont » du tableau, hors de l'anneau, juste sous
            // « Recevables » ; catégorie de l'anneau pour un rôle qui ne voit pas les demandes recevables.
            $ligneDefinitives = ['Listes définitives', count($definitives) === 2 ? count($retenus) : $populationDefinitives->whereIn('id_etudiant', $retenus)
                ->filter(fn (Etudiant $etudiant) => isset($definitives[$etudiant->derniereDemande?->liste_approbation_commission === 'attente' ? 'attente' : 'validees']))
                ->count(), self::VERT, null, $lien('definitives', $recevables ? ['overlap' => true] : [])];
            if ($recevables) {
                array_splice($items, 1, 0, [$ligneDefinitives]);
            } else {
                $items[] = $ligneDefinitives;
            }
        }
        $toutes = $voir('toutes') ? ($campagne ? $repository->demandesCampagne((string) $campagne->getKey())->count() : $populationCampagne->count()) : null;
        if ($toutes !== null) {
            // L'anneau fait le tour du total : les demandes d'aucune catégorie affichée (à compléter, catégorie que le
            // rôle ne voit pas…) forment « Autres demandes ».
            $autres = $toutes - array_sum(array_column(array_filter($items, fn (array $item) => ! ($item[4]['overlap'] ?? false)), 1));
            if ($autres > 0) {
                $items[] = ['Autres demandes', $autres, self::GRIS_CLAIR, null, $lien('toutes')];
            }
            if ($campagne) {
                // Déjà comptées dans les catégories ci-dessus : ligne « dont » du tableau, hors de l'anneau.
                $items[] = ['Par dérogation', $this->demandesParDerogation($repository, $campagne), self::ORANGE, null,
                    $lien('toutes', ['overlap' => true])];
            }
        }
        $ouvertes = Campagne::query()->admissionsOuvertes()->count();

        return [...$this->chart('breakdown', 'Demandes'.($campagne?->libelle ? ' — '.$campagne->libelle : ''), $items,
            $toutes === null ? null : $this->nombre($toutes), $toutes === null ? null : ($toutes > 1 ? 'demandes au total' : 'demande au total'),
            $ouvertes > 0 ? $this->pluriel($ouvertes, 'campagne ouverte', 'campagnes ouvertes') : null),
            'period' => $this->periodeCampagne($campagne),
        ];
    }

    /** « Campagne du 01/09/2026 au 31/08/2027 », à défaut le libellé de la campagne. */
    private function periodeCampagne(?Campagne $campagne): ?string
    {
        if (! $campagne) {
            return null;
        }
        if ($campagne->periode_debut && $campagne->periode_fin) {
            return 'Campagne du '.$campagne->periode_debut->format('d/m/Y').' au '.$campagne->periode_fin->format('d/m/Y');
        }

        return $campagne->libelle ? 'Campagne '.$campagne->libelle : null;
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

    /** Étudiants résidents (assignation active) répartis entre hommes et femmes, d'après le genre de l'étudiant. */
    private function residents(): array
    {
        $parGenre = $this->compter(Etudiant::query()->whereIn('id_etudiant', AssignationChambre::actives()->select('etudiant_id')), 'genre_id');
        $genres = Genre::query()->whereIn('id', $parGenre->keys()->filter())->pluck('name', 'id');
        $regles = app(AttributionRules::class);
        $parSexe = ['m' => 0, 'f' => 0, '' => 0];
        foreach ($parGenre as $genreId => $total) {
            $parSexe[$regles->sexeGenre($genres[$genreId] ?? null) ?? ''] += $total;
        }

        return $this->chart('pie', 'Étudiants résidents par sexe', array_values(array_filter([
            // Couleurs des cartes KPI : teinte foncée pour la part, fond de la carte pour la légende, son texte pour les libellés.
            ['Hommes', $parSexe['m'], self::KPI_BLEU[0], null, ['legend' => self::KPI_BLEU[1], 'text' => self::KPI_BLEU[2]]],
            ['Femmes', $parSexe['f'], self::KPI_PRUNE[0], null, ['legend' => self::KPI_PRUNE[1], 'text' => self::KPI_PRUNE[2]]],
            // Genre absent ou non reconnu : affiché seulement s'il y en a.
            $parSexe[''] > 0 ? ['Non renseigné', $parSexe[''], self::GRIS_CLAIR] : null,
        ])), $this->nombre(array_sum($parSexe)), 'étudiants résidents');
    }

    private function reaffectations(): array
    {
        $compteurs = $this->compter(Reaffectation::query());
        $couleurs = [Reaffectation::ATTENTE_ACCORD => self::VERT_PALE, Reaffectation::EN_ATTENTE => self::ORANGE, Reaffectation::VALIDEE => self::VERT,
            Reaffectation::REJETEE => self::ROUGE, Reaffectation::REFUS_TIERS => self::GRIS, Reaffectation::ANNULEE => self::GRIS_CLAIR];

        // Pas de point d'attention « x demandes en cours » : retiré à la demande de l'utilisateur (2026-12-22).
        return $this->chart('bars', 'Demandes par statut',
            collect(Reaffectation::STATUTS)->map(fn ($libelle, $statut) => [$libelle, $compteurs[$statut] ?? 0, $couleurs[$statut] ?? self::GRIS])->values()->all(),
            $this->nombre($compteurs->sum()), 'demandes');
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
        $du = $paye + $impaye;

        return $this->chart('donut', 'Recouvrement des loyers (campagne en cours)', [
            ['Payé', $paye, self::VERT, formatSystemAmount($paye)],
            ['Impayés', $impaye, self::ORANGE, formatSystemAmount($impaye)],
        // Sans point d'attention « x loyers en retard » : retiré à la demande de l'utilisateur (2026-12-22).
        ], ($du > 0 ? str_replace('.', ',', (string) round(100 * $paye / $du, 1)) : '0').' %', 'taux de recouvrement');
    }

    private function discipline(): array
    {
        // Sans point d'attention « x rapports à traiter » : retiré à la demande de l'utilisateur (2026-12-22).
        return $this->chart('area', 'Incidents des six derniers mois',
            $this->parMois(DisciplinaryReport::query(), 'date_incident', self::ROUGE),
            $this->nombre(DisciplinaryReport::query()->count()), 'rapports au total');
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
