<?php

namespace App\Services;

use App\Http\Services\AttributionRules;
use App\Http\Services\DemandeParDerogation;
use App\Http\Services\Eligibilite\RecevabiliteDemandes;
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
use App\Models\Loyer;
use App\Models\OrdreTravail;
use App\Models\Reaffectation;
use App\Models\User;
use App\Repositories\EtudiantRepository;
use App\Support\PeriodeAffichee;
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

    /** Texte foncé écrit sur les parts claires (vert clair, gris clair) : contraste ≥ 6:1. */
    private const TEXTE_FONCE = '#1F2937';

    public function __construct(private AdminAccess $access) {}

    /**
     * `$debut` / `$fin` : période choisie sur le tableau de bord (à défaut, l'année de campagne en cours). Toutes
     * les cartes la suivent : demandes, incidents… enregistrés pendant la période, ou situation à sa fin (parc, résidents, stocks).
     *
     * @return list<array{key: string, label: string, icon: string, href: string, color: ?string, description: ?string,
     *     chart: ?array{kind: string, title: string, center: ?string, caption: ?string,
     *         items: list<array{label: string, value: float, display: string, color: string}>},
     *     attention: ?string, unavailable: bool}>
     */
    public function forUser(User $user, ?Carbon $debut = null, ?Carbon $fin = null): array
    {
        $debut ??= Carbon::instance(app(PeriodeAffichee::class)->periodStart(PeriodeAffichee::DEFAULT_PERIOD, now()));
        $fin ??= now();
        $menu = collect(config('admin_menu', []))->firstWhere('route', 'admin.hebergement.index');
        $rang = array_flip(self::ORDRE);

        return collect($menu['children'] ?? [])
            ->values()
            // Par priorité (ORDRE), puis dans l'ordre du menu.
            ->sortBy(fn (array $module, int $index) => [$rang[$module['route']] ?? count(self::ORDRE), $index])
            ->reject(fn (array $module) => in_array($module['route'], self::EXCLUS, true))
            ->filter(fn (array $module) => Route::has($module['route']) && $this->access->allows($user, $module['route']))
            ->map(function (array $module) use ($user, $debut, $fin) {
                $methode = self::INDICATEURS[$module['route']] ?? null;
                $graphique = $methode ? $this->safe(fn () => $this->$methode($user, $debut, $fin)) : null;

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
     * `columns` : colonnes par catégorie ou par mois ; `area` : courbe sur la période ; `pie` : camembert plein,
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

    /**
     * Courbe de la période : nombre de lignes de `$query` selon `$colonne`, par heure (un jour), par jour (jusqu'à un mois)
     * ou par mois, comme les encaissements du tableau de bord.
     *
     * @return list<array{0: string, 1: int, 2: string}>
     */
    private function courbe($query, string $colonne, string $couleur, Carbon $debut, Carbon $fin): array
    {
        [$format, $libelle, $pas] = match (true) {
            $debut->isSameDay($fin) => ['Y-m-d H', 'H\h', 'addHour'],
            $debut->copy()->addMonth()->gt($fin) => ['Y-m-d', 'd M', 'addDay'],
            default => ['Y-m', 'M Y', 'addMonth'],
        };
        $compteurs = (clone $query)->whereBetween($colonne, [$debut, $fin])->pluck($colonne)
            ->filter()->countBy(fn ($date) => Carbon::parse($date)->format($format));
        $points = [];
        for ($date = $debut->copy()->locale('fr'); $date->lte($fin); $date = $date->copy()->{$pas}()) {
            $points[] = [ucfirst($date->translatedFormat($libelle)), $compteurs[$date->format($format)] ?? 0, $couleur];
        }

        return $points;
    }

    /**
     * Période en cours : état actuel des chambres. Période passée : occupation reconstituée d'après les séjours à la fin de la
     * période ; l'historique des autres états (maintenance, hors service, fermée) n'est pas conservé : état actuel.
     */
    private function parc(User $user, Carbon $debut, Carbon $fin): array
    {
        $chambres = Chambre::query()->whereNotNull('numero_chambre');
        if (now()->lte($fin)) {
            $etats = $this->compter(clone $chambres, 'etat');
            // Une chambre n'est « occupée » qu'une fois pleine (Chambre::actualiserOccupation) : une chambre qui a des résidents
            // et encore une place libre reste « disponible ». Elle est comptée à part pour que le graphique reflète les résidents.
            $partielles = (clone $chambres)->where('etat', 'disponible')->where('occupants_actuels', '>', 0)->count();
        } else {
            $occupants = AssignationChambre::query()->activesAu($fin)->pluck('chambre_id')->countBy();
            $partielles = 0;
            $etats = $chambres->toBase()->get(['id_chambre', 'etat', 'capacite_max'])->countBy(function ($chambre) use ($occupants, &$partielles) {
                $nombre = $occupants[$chambre->id_chambre] ?? 0;
                if ($nombre > 0 && $nombre >= (int) $chambre->capacite_max) {
                    return 'occupee';
                }
                $partielles += $nombre > 0 ? 1 : 0;

                return $nombre > 0 || in_array($chambre->etat, ['occupee', 'reservee'], true) ? 'disponible' : $chambre->etat;
            });
        }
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

    /** Stocks à la fin de la période : matériels déjà enregistrés et mouvements passés à cette date. */
    private function stocks(User $user, Carbon $debut, Carbon $fin): array
    {
        $materiels = Equipement::with(['mouvements' => fn ($query) => $query->where('created_at', '<=', $fin)])
            ->where(fn ($query) => $query->whereNull('created_at')->orWhere('created_at', '<=', $fin))->get();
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
     * Demandes déposées pendant la période, toutes campagnes confondues, avec le classement et les droits de la page Admissions
     * (CampagnesAdmissionController::pageAdmissions) : un onglet que le rôle ne peut pas ouvrir n'est pas affiché. Chaque
     * campagne est classée en entier (la coupure de la liste élargie en dépend), puis limitée aux demandes de la période.
     */
    private function campagnes(User $user, Carbon $debut, Carbon $fin): array
    {
        $permissions = app(AdmissionPermissions::class);
        $repository = app(EtudiantRepository::class);
        $recevabilite = app(RecevabiliteDemandes::class);
        $voir = fn (string $etat) => $permissions->url($user, $etat) !== null;
        $definitives = $permissions->sections($user, 'definitives');

        $campagnes = Campagne::query()->whereIn('id_campagne', DemandeEtudiant::query()->select('campagne_id')
            ->whereNotNull('campagne_id')->deposeesEntre($debut, $fin))->orderByDesc('created_at')->get();
        $total = ['recevables' => 0, 'definitives' => 0, 'rejetees' => 0, 'refusees' => 0, 'toutes' => 0, 'derogation' => 0];
        foreach ($campagnes as $campagne) {
            $id = (string) $campagne->getKey();
            $demandes = $repository->demandesCampagne($id)->deposeesEntre($debut, $fin)->pluck('etudiant_id', 'id_demande');
            $population = $repository->getPopulationDemandes($id)
                ->filter(fn (Etudiant $etudiant) => (string) $etudiant->derniereDemande?->campagne_id === $id)->values();
            $classement = $recevabilite->classer($population);
            $retenus = $population->filter(fn (Etudiant $etudiant) => $demandes->has((string) $etudiant->derniereDemande->getKey()))
                ->keyBy(fn (Etudiant $etudiant) => (string) $etudiant->getKey());
            $nombre = fn (array $ids) => $retenus->only(array_map('strval', $ids))->count();

            // Historique compris, comme la page « Demandes recevables » : demandes à décider, validées, en file d'attente
            // et approuvées en liste définitive (`RecevabiliteDemandes::suites`).
            $total['recevables'] += $nombre(array_keys(RecevabiliteDemandes::suites($classement)));
            $total['rejetees'] += $nombre($classement['rejetees']);
            $total['refusees'] += $nombre($classement['refusees']);
            // Seules les listes définitives (validées, attente) que le rôle peut ouvrir.
            $total['definitives'] += $retenus->only(array_map('strval', $classement['definitives']))
                ->filter(fn (Etudiant $etudiant) => isset($definitives[$etudiant->derniereDemande->liste_approbation_commission === 'attente' ? 'attente' : 'validees']))
                ->count();
            $total['toutes'] += $demandes->count();
            $total['derogation'] += $this->demandesParDerogation($demandes->keys()->all());
        }

        // Ligne du tableau : lien vers l'onglet de la page Admissions, sur la campagne s'il n'y en a qu'une.
        $unique = $campagnes->count() === 1 ? $campagnes->first() : null;
        $lien = fn (string $etat, array $plus = []) => ['href' => $permissions->url($user, $etat, $unique && $etat !== 'definitives' ? ['campagne' => $unique->getKey()] : [])] + $plus;
        $items = [];
        $recevables = $voir('recevables');
        if ($recevables) {
            $items[] = ['Recevables', $total['recevables'], self::VERT_CLAIR, null, $lien('recevables')];
        }
        if ($definitives !== []) {
            // Déjà comptées parmi les recevables (historique) : ligne « dont » du tableau, hors de l'anneau, juste sous
            // « Recevables » ; catégorie de l'anneau pour un rôle qui ne voit pas les demandes recevables.
            $items[] = ['Listes définitives', $total['definitives'], self::VERT, null, $lien('definitives', $recevables ? ['overlap' => true] : [])];
        }
        if ($voir('rejetees')) {
            $items[] = ['Non recevables', $total['rejetees'], self::GRIS, null, $lien('rejetees')];
        }
        if ($voir('refusees')) {
            $items[] = ['Refusées', $total['refusees'], self::ROUGE, null, $lien('refusees')];
        }
        $toutes = $voir('toutes') ? $total['toutes'] : null;
        if ($toutes !== null) {
            // L'anneau fait le tour du total : les demandes d'aucune catégorie affichée (à compléter, catégorie que le
            // rôle ne voit pas…) forment « Autres demandes ».
            $autres = $toutes - array_sum(array_column(array_filter($items, fn (array $item) => ! ($item[4]['overlap'] ?? false)), 1));
            if ($autres > 0) {
                $items[] = ['Autres demandes', $autres, self::GRIS_CLAIR, null, $lien('toutes')];
            }
            // Déjà comptées dans les catégories ci-dessus : ligne « dont » du tableau, hors de l'anneau.
            $items[] = ['Par dérogation', $total['derogation'], self::ORANGE, null, $lien('toutes', ['overlap' => true])];
        }

        return [...$this->chart('breakdown', 'Demandes'.($unique?->libelle ? ' — '.$unique->libelle : ''), $items,
            $toutes === null ? null : $this->nombre($toutes), $toutes === null ? null : ($toutes > 1 ? 'demandes au total' : 'demande au total')),
            'period' => 'Demandes déposées du '.$debut->format('d/m/Y').' au '.$fin->format('d/m/Y'),
        ];
    }

    /**
     * Demandes par dérogation (dérogation `integration` approuvée, docs/notes/demande-par-derogation.md).
     *
     * @param  list<string>  $demandes
     */
    private function demandesParDerogation(array $demandes): int
    {
        if ($demandes === [] || ! Schema::hasTable('admission_derogations') || ! Schema::hasColumn('admission_derogations', 'type')) {
            return 0;
        }

        return collect($demandes)->chunk(500)->flatMap(fn ($lot) => AdmissionDerogation::query()->whereIn('demande_id', $lot->all())
            ->where('type', DemandeParDerogation::TYPE)->where('status', 'approved')->pluck('etudiant_id'))->unique()->count();
    }

    /** Étudiants résidents (séjour en cours à la fin de la période) répartis entre hommes et femmes, d'après le genre de l'étudiant. */
    private function residents(User $user, Carbon $debut, Carbon $fin): array
    {
        $parGenre = $this->compter(Etudiant::query()->whereIn('id_etudiant', AssignationChambre::query()->activesAu($fin)->select('etudiant_id')), 'genre_id');
        $genres = Genre::query()->whereIn('id', $parGenre->keys()->filter())->pluck('name', 'id');
        $regles = app(AttributionRules::class);
        $parSexe = ['m' => 0, 'f' => 0, '' => 0];
        foreach ($parGenre as $genreId => $total) {
            $parSexe[$regles->sexeGenre($genres[$genreId] ?? null) ?? ''] += $total;
        }

        return $this->chart('pie', 'Étudiants résidents par sexe', array_values(array_filter([
            // Couleurs de la charte : vert foncé (libellés en blanc) et vert clair (libellés foncés). Fonds de légende
            // distincts : vert foncé éclairci (#006400 à 20 % sur #F8F8F8) pour les hommes, #EBF8DE pour les femmes.
            ['Hommes', $parSexe['m'], self::VERT, null, ['legend' => '#C6DAC6']],
            ['Femmes', $parSexe['f'], self::VERT_CLAIR, null, ['legend' => '#EBF8DE', 'text' => self::TEXTE_FONCE]],
            // Genre absent ou non reconnu : affiché seulement s'il y en a.
            $parSexe[''] > 0 ? ['Non renseigné', $parSexe[''], self::GRIS_CLAIR, null, ['legend' => '#F8F8F8', 'text' => self::TEXTE_FONCE]] : null,
        ])), $this->nombre(array_sum($parSexe)), 'étudiants résidents');
    }

    private function reaffectations(User $user, Carbon $debut, Carbon $fin): array
    {
        $compteurs = $this->compter(Reaffectation::query()->whereBetween('created_at', [$debut, $fin]));
        $couleurs = [Reaffectation::ATTENTE_ACCORD => self::VERT_PALE, Reaffectation::EN_ATTENTE => self::ORANGE, Reaffectation::VALIDEE => self::VERT,
            Reaffectation::REJETEE => self::ROUGE, Reaffectation::REFUS_TIERS => self::GRIS, Reaffectation::ANNULEE => self::GRIS_CLAIR];

        // Pas de point d'attention « x demandes en cours » : retiré à la demande de l'utilisateur (2026-12-22).
        return $this->chart('bars', 'Demandes par statut',
            collect(Reaffectation::STATUTS)->map(fn ($libelle, $statut) => [$libelle, $compteurs[$statut] ?? 0, $couleurs[$statut] ?? self::GRIS])->values()->all(),
            $this->nombre($compteurs->sum()), 'demandes');
    }

    private function absences(User $user, Carbon $debut, Carbon $fin): array
    {
        $demandes = AbsenceEtudiant::query()->whereBetween('created_at', [$debut, $fin]);
        $attente = (clone $demandes)->where('statut', AbsenceEtudiant::EN_ATTENTE)->count();
        // Résidents absents à la fin de la période (maintenant, pour une période en cours).
        $instant = now()->min($fin);
        $absents = AbsenceEtudiant::query()->where('statut', AbsenceEtudiant::ACCORDEE)
            ->where('date_depart', '<=', $instant)->where('date_retour', '>=', $instant)->count();

        return $this->chart('area', 'Demandes de la période',
            $this->courbe($demandes, 'created_at', self::ORANGE, $debut, $fin),
            $this->nombre($absents), $absents > 1 ? 'résidents absents' : 'résident absent',
            $attente > 0 ? $this->pluriel($attente, 'demande à traiter', 'demandes à traiter') : null);
    }

    /**
     * Recouvrement des loyers des mois compris dans la période choisie, toutes campagnes confondues : un loyer compte pour
     * son mois de facturation, quelle que soit la date de son paiement. Pour un jour ou une semaine : loyers du mois.
     * Mêmes montants que la page Paiements : soldes de la table `loyers` + mois écoulés non facturés des résidents.
     */
    private function paiements(User $user, Carbon $debut, Carbon $fin): array
    {
        $rang = fn (Carbon $date) => $date->year * 12 + $date->month;
        $loyers = Loyer::query()->where('statut', '!=', 'annule')
            ->whereRaw('annee_facturation * 12 + mois_facturation BETWEEN ? AND ?', [$rang($debut), $rang($fin)])
            ->toBase()->get(['total_paye', 'solde_restant']);
        $nonFactures = app(EtudiantPaiements::class)->moisNonFacturesDesResidents(null, $debut->format('Y-m'), $fin->format('Y-m'));
        $paye = max(0, (float) $loyers->sum('total_paye'));
        $impaye = max(0, (float) $loyers->sum('solde_restant') + (float) $nonFactures['montant']);
        $du = $paye + $impaye;

        return $this->chart('donut', 'Recouvrement des loyers ('.$this->moisAffiches($debut, $fin).')', [
            ['Payé', $paye, self::VERT, formatSystemAmount($paye)],
            ['Impayés', $impaye, self::ORANGE, formatSystemAmount($impaye)],
        // Sans point d'attention « x loyers en retard » : retiré à la demande de l'utilisateur (2026-12-22).
        ], $du > 0 ? str_replace('.', ',', (string) round(100 * $paye / $du, 1)).' %' : '—', $du > 0 ? 'taux de recouvrement' : 'aucun loyer dû');
    }

    /** Mois couverts par la période : « décembre 2026 », « janvier – décembre 2026 », « septembre 2025 – août 2026 ». */
    private function moisAffiches(Carbon $debut, Carbon $fin): string
    {
        $debut = $debut->copy()->locale('fr');
        $dernier = $fin->copy()->locale('fr')->translatedFormat('F Y');

        return match (true) {
            $debut->isSameMonth($fin) => $dernier,
            $debut->year === $fin->year => $debut->translatedFormat('F').' – '.$dernier,
            default => $debut->translatedFormat('F Y').' – '.$dernier,
        };
    }

    private function discipline(User $user, Carbon $debut, Carbon $fin): array
    {
        $rapports = DisciplinaryReport::query()->whereBetween('date_incident', [$debut, $fin]);

        // Sans point d'attention « x rapports à traiter » : retiré à la demande de l'utilisateur (2026-12-22).
        return $this->chart('area', 'Incidents de la période',
            $this->courbe($rapports, 'date_incident', self::ROUGE, $debut, $fin),
            $this->nombre($rapports->count()), 'rapports sur la période');
    }

    private function maintenance(User $user, Carbon $debut, Carbon $fin): array
    {
        // Interventions créées pendant la période, selon leur statut actuel.
        $interventions = OrdreTravail::query()->whereBetween('created_at', [$debut, $fin]);
        $compteurs = $this->compter(clone $interventions);
        $urgents = (clone $interventions)->enCours()->whereIn('priorite', ['critique', 'urgente', 'urgent'])->count();

        return $this->chart('bars', 'Interventions par statut', [
            ['En attente', $compteurs['en_attente'] ?? 0, self::ORANGE],
            ['En cours', $compteurs['en_cours'] ?? 0, self::VERT_CLAIR],
            ['Attente de pièces', $compteurs['en_attente_pieces'] ?? 0, self::VERT_PALE],
            ['Terminées', $compteurs['termine'] ?? 0, self::VERT],
            ['Reportées', $compteurs['reporte'] ?? 0, self::GRIS],
            ['Annulées', $compteurs['annule'] ?? 0, self::GRIS_CLAIR],
        ], $this->nombre($compteurs->sum()), 'interventions', $urgents > 0 ? $this->pluriel($urgents, 'urgente', 'urgentes') : null);
    }

    private function departs(User $user, Carbon $debut, Carbon $fin): array
    {
        $compteurs = $this->compter(DepartureRequest::query()->whereBetween('date_demande', [$debut->toDateString(), $fin->toDateString()]));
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
