<?php

namespace App\Services;

use App\Http\Services\PaiementService;
use App\Models\AssignationChambre;
use App\Models\Batiment;
use App\Models\Chambre;
use App\Models\Cite;
use App\Models\Loyer;
use App\Models\OnlinePayment;
use App\Models\Paiement;
use App\Models\TypePaiement;
use App\Support\PeriodeAffichee;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;

/**
 * Rapport « Loyers et paiements » (modèle : « Campagnes et admissions », « Résidents et contrats ») : chiffres de la
 * campagne affichée, ou de toutes les campagnes, calculés comme sur la page Paiements pour que les montants concordent.
 *
 * - **Loyers attendus** : loyers facturés non annulés de la campagne (`Loyer::scopeDeCampagne`, `montant_total`) plus les
 *   mois écoulés non facturés des résidents (relevé « Mes loyers ») ; **recouvrés** : `total_paye` des loyers facturés ;
 *   **taux de recouvrement** = recouvrés / attendus (borné à 100 %), comme la carte de la page Paiements.
 * - **Impayés** : lignes de la page « Loyers impayés » (`EtudiantPaiements::impayesDesResidents` : soldes des loyers
 *   facturés et mois écoulés non facturés), séparés en **en retard** (échéance passée) et **à échoir** ; la carte « Impayés à échoir » a été retirée à la
 *   demande du CROU (la part à échoir reste dans « Recouvrement par cité »).
 * - **Encaissements** : paiements validés de la campagne (`Paiement::scopeDeCampagne`), tous types (loyer, avance,
 *   caution…), datés du paiement (à défaut de la création), comme « Total encaissé » ; cartes « Loyers et avances » et
 *   « Cautions versées ».
 * - **Cautions remboursées** : montants versés des dossiers de remboursement « Remboursé » de la campagne
 *   (`RemboursementReportingService::rembourses`), part des cautions versées.
 *
 * La liste « Détail des paiements » reprend tous les paiements de la campagne (tous statuts), avec filtres et exports,
 * sauf les versements de remboursement de caution (`rembourse`), présentés dans « Détail des remboursements » seulement.
 * Les données sont lues une fois par requête (service `scoped`).
 */
class FinanceReportingService
{
    public const STATUTS = ['valide' => 'Validé', 'en_attente' => 'En attente', 'echoue' => 'Échoué', 'annule' => 'Annulé'];

    /** Moyens de paiement (`Paiement::getMethodeLabelAttribute`). */
    public const CANAUX = [
        'especes' => 'Espèces', 'orange_money' => 'Orange Money', 'mtn_money' => 'MTN Money', 'moov_money' => 'Moov Money',
        'carte_bancaire' => 'Carte bancaire', 'virement' => 'Virement', 'autre' => 'Autre',
    ];

    /**
     * Nature d'un encaissement : clé => [libellé, types de paiement] (les autres types vont dans « Autres frais »). Les
     * « Autres frais » ne servent qu'à la couleur de la colonne « Type » de la liste : la vue générale n'en fait plus de
     * carte (retirée à la demande du CROU).
     */
    public const NATURES = [
        'loyers' => ['Loyers et avances', PaiementService::TYPES_LOYER],
        'cautions' => ['Cautions versées', ['caution']],
        'autres' => ['Autres frais', []],
    ];

    /** Natures présentées en cartes dans la vue générale. */
    private const NATURES_VUE_GENERALE = ['loyers', 'cautions'];

    /** Couleurs des graphiques : recouvré (vert), à échoir (orange), en retard (rouge), validées pour le daltonisme. */
    public const COULEURS_SITUATION = ['#006400', '#E39A00', '#E5484D'];

    /** Vue générale par campagne (une lecture par requête). */
    private array $vues = [];

    /** Impayés par résident et par campagne (une lecture par requête, partagée par les indicateurs et la liste). */
    private array $impayes = [];

    /**
     * Indicateurs et tableaux de la vue générale : « Recouvrement par cité » (carte de la vue) et « Encaissements par
     * mois » (repris par la synthèse de direction).
     *
     * @return array{metrics: array<string, int|float>, tables: list<array>}
     */
    public function vueGenerale(string $campagne): array
    {
        if (isset($this->vues[$campagne])) {
            return $this->vues[$campagne];
        }
        $id = $campagne === HousingReportingService::TOUTES_CAMPAGNES ? null : $campagne;
        $noms = Cite::query()->pluck('name', 'id_cite');
        $nomCite = fn ($citeId) => $citeId !== null && $citeId !== '' ? (string) ($noms[$citeId] ?? 'Non renseignée') : 'Non renseignée';

        // Loyers facturés non annulés de la campagne (mêmes loyers que les indicateurs de la page Paiements).
        $loyers = Loyer::query()->where('statut', '!=', 'annule')->when($id, fn ($q) => $q->deCampagne($id))
            ->toBase()->get(['cite_id', 'montant_total', 'total_paye', 'solde_restant']);
        // Page « Loyers impayés » : soldes des loyers facturés et mois écoulés non facturés, un résident par ligne.
        $impayes = $this->impayes($campagne);
        $mois = $impayes->flatMap(fn (array $resident) => collect($resident['mois'])->map(fn (array $ligne) => $ligne + ['residence' => $resident['residence'] ?? null]));

        $impayesTotal = (float) $impayes->sum('montant');
        $retard = (float) $mois->where('en_retard', true)->sum('montant');
        // Mois écoulés non facturés : la part des impayés qui ne vient pas des soldes des loyers facturés.
        $soldesFactures = (float) $loyers->filter(fn ($loyer) => (float) $loyer->solde_restant > 0)->sum(fn ($loyer) => (float) $loyer->solde_restant);
        $nonFactures = max(0, $impayesTotal - $soldesFactures);
        $attendu = (float) $loyers->sum(fn ($loyer) => (float) $loyer->montant_total) + $nonFactures;
        $recouvre = max(0, (float) $loyers->sum(fn ($loyer) => (float) $loyer->total_paye));

        // Résidents dont le séjour confirmé de la campagne a commencé (population de la page « Loyers impayés »).
        $residents = AssignationChambre::query()->where('statut', 'confirmee')->where('date_assignation', '<=', now())
            ->when($id, fn ($q) => $q->where('campagne_id', $id))->distinct()->pluck('etudiant_id')
            ->map(fn ($etudiant) => (string) $etudiant)->unique();
        $enRetard = $impayes->filter(fn (array $resident) => $resident['en_retard'] > 0)->pluck('id')->map(fn ($etudiant) => (string) $etudiant);
        $nombreResidents = $residents->count();
        $residentsEnRetard = $residents->intersect($enRetard)->count();

        $paiements = $this->base($campagne)->toBase()->get(['type_paiement', 'methode_paiement', 'statut_paiement', 'montant', 'date_paiement', 'created_at']);
        $valides = $paiements->where('statut_paiement', 'valide');
        $encaisse = (float) $valides->sum(fn ($paiement) => (float) $paiement->montant);

        $metrics = [
            'Loyers attendus (F CFA)' => $attendu,
            'Loyers recouvrés (F CFA)' => $recouvre,
            'Taux de recouvrement (%)' => $attendu > 0 ? round(min(100, 100 * $recouvre / $attendu), 1) : 0.0,
            'Impayés (F CFA)' => $impayesTotal,
            'Impayés en retard (F CFA)' => $retard,
            'Impayés en retard (%)' => $this->part($retard, $impayesTotal),
            'Mois en retard' => $mois->where('en_retard', true)->count(),
            'Résidents' => $nombreResidents,
            'Résidents à jour' => $nombreResidents - $residentsEnRetard,
            'Résidents à jour (%)' => $this->part($nombreResidents - $residentsEnRetard, $nombreResidents),
            'Résidents en retard' => $residentsEnRetard,
            'Résidents en retard (%)' => $this->part($residentsEnRetard, $nombreResidents),
            'Encaissements validés (F CFA)' => $encaisse,
            'Paiements validés' => $valides->count(),
        ];
        foreach (array_intersect_key(self::NATURES, array_flip(self::NATURES_VUE_GENERALE)) as $nature => [$libelle]) {
            $lot = $valides->filter(fn ($paiement) => $this->nature($paiement->type_paiement) === $nature);
            $montant = (float) $lot->sum(fn ($paiement) => (float) $paiement->montant);
            $metrics[$libelle.' (F CFA)'] = $montant;
            $metrics[$libelle.' (%)'] = $this->part($montant, $encaisse);
            $metrics[$libelle.' · paiements'] = $lot->count();
        }
        // Cautions remboursées aux résidents sortis (dossiers versés de la campagne de l'affectation quittée).
        $remboursees = app(RemboursementReportingService::class)->rembourses($campagne);
        if ($remboursees !== null) {
            $metrics['Cautions remboursées (F CFA)'] = $remboursees['montant'];
            $metrics['Cautions remboursées (%)'] = $this->part($remboursees['montant'], $metrics['Cautions versées (F CFA)']);
            $metrics['Cautions remboursées · dossiers'] = $remboursees['nombre'];
        }
        // Paiements en ligne signalés par le réseau, à vérifier par le service financier (loyers de la campagne).
        if (Schema::hasTable((new OnlinePayment)->getTable())) {
            $metrics['Paiements en ligne à vérifier'] = OnlinePayment::query()->where('status', 'review')
                ->when($id, fn ($q) => $q->whereIn('loyer_id', Loyer::query()->select('id_loyer')->deCampagne($id)))->count();
        }

        // Recouvré par cité (cité du loyer) ; reste dû par cité du logement des résidents (page « Loyers impayés »).
        $parCite = [];
        foreach ($loyers as $loyer) {
            $parCite[$nomCite($loyer->cite_id)][0] = ($parCite[$nomCite($loyer->cite_id)][0] ?? 0) + max(0, (float) $loyer->total_paye);
        }
        foreach ($mois as $ligne) {
            $cle = $ligne['residence'] ?: 'Non renseignée';
            $parCite[$cle][$ligne['en_retard'] ? 2 : 1] = ($parCite[$cle][$ligne['en_retard'] ? 2 : 1] ?? 0) + (float) $ligne['montant'];
        }
        uksort($parCite, fn ($a, $b) => [$a === 'Non renseignée', $a] <=> [$b === 'Non renseignée', $b]);

        $parMois = $valides->groupBy(fn ($paiement) => Carbon::parse($paiement->date_paiement ?? $paiement->created_at)->format('Y-m'))
            ->map(fn (Collection $lot) => (float) $lot->sum(fn ($paiement) => (float) $paiement->montant))->sortKeys();

        return $this->vues[$campagne] = ['metrics' => $metrics, 'tables' => [
            ['kind' => 'stacked', 'title' => 'Recouvrement par cité', 'headers' => ['Cité', 'Recouvré (F CFA)', 'À échoir (F CFA)', 'En retard (F CFA)'], 'colors' => self::COULEURS_SITUATION,
                'rows' => collect($parCite)->map(fn (array $montants, string $cite) => [$cite, $montants[0] ?? 0.0, $montants[1] ?? 0.0, $montants[2] ?? 0.0])->values()->all()],
            ['kind' => 'monthly', 'title' => 'Encaissements par mois', 'headers' => ['Mois', 'Montant (F CFA)'],
                'rows' => $parMois->map(fn (float $montant, string $cle) => [$cle, $montant])->values()->all()],
        ]];
    }

    /**
     * Filtres lus dans la requête et leurs choix : seules les valeurs présentes dans les paiements de la campagne sont
     * proposées ; le bâtiment ne se choisit qu'avec la cité (ou d'emblée avec une seule cité). Un choix absent ou inconnu
     * est abandonné. `date` / `date_repere` : période de paiement (types et canevas de PeriodeAffichee, comme le tableau
     * de bord) ; `date_debut` / `date_fin` en sont les bornes calculées (non reprises dans les liens).
     */
    public function filtresEtOptions(array $entree, string $campagne): array
    {
        $texte = fn (string $cle) => is_string($entree[$cle] ?? null) ? trim($entree[$cle]) : '';
        $liste = fn ($valeurs) => collect($valeurs)->map(fn ($label, $id) => ['id' => (string) $id, 'name' => (string) $label])->values();
        $presents = fn (string $colonne) => $this->base($campagne)->whereNotNull($colonne)->distinct()->pluck($colonne)->map(fn ($valeur) => (string) $valeur)->filter()->all();

        $cites = Cite::query()->whereIn('id_cite', $presents('cite_id'))->orderBy('name')->pluck('name', 'id_cite');
        $filtres = ['recherche' => mb_substr($texte('recherche'), 0, 50)];
        $filtres['residence'] = $cites->has($texte('residence')) ? $texte('residence') : '';
        $citeBatiments = $filtres['residence'] !== '' ? $filtres['residence'] : ($cites->count() === 1 ? (string) $cites->keys()->first() : null);
        $batiments = $citeBatiments !== null && Schema::hasTable((new Batiment)->getTable())
            ? Batiment::query()->where('cite_id', $citeBatiments)
                ->whereIn('id_batiment', Chambre::query()->select('batiment_id')->whereIn('id_chambre', $this->base($campagne)->select('chambre_id')))
                ->orderBy('name')->pluck('name', 'id_batiment')
            : collect();
        $filtres['batiment'] = $batiments->has($texte('batiment')) ? $texte('batiment') : '';
        $types = collect($presents('type_paiement'))->mapWithKeys(fn (string $code) => [$code => TypePaiement::libelle($code)])->sort();

        $options = [
            'cites' => $liste($cites),
            'batiments' => $liste($batiments),
            'statuts' => $liste(array_intersect_key(self::STATUTS, array_flip($presents('statut_paiement')))),
            'types' => $liste($types),
            'canaux' => $liste(array_intersect_key(self::CANAUX, array_flip($presents('methode_paiement')))),
        ];
        foreach (['statut' => 'statuts', 'type' => 'types', 'canal' => 'canaux'] as $cle => $choix) {
            $valeur = $texte($cle);
            $filtres[$cle] = $options[$choix]->contains('id', $valeur) ? $valeur : '';
        }
        // Date de paiement (choix du tableau de bord : type de période puis canevas précis) ; sans type, toutes les dates.
        $periodes = app(PeriodeAffichee::class);
        $date = $texte('date');
        if (array_key_exists($date, PeriodeAffichee::PERIODS)) {
            [$date, $debut, $fin, $repere] = $periodes->resolvePeriod($date, $texte('date_repere'));
            $filtres += ['date' => $date, 'date_repere' => $repere, 'date_debut' => $debut->toDateString(), 'date_fin' => $fin->toDateTimeString()];
            $options['reperes'] = collect($periodes->periodReferences($date, $date === 'campaign' ? $periodes->campaignYears() : []));
            $options['date_libelle'] = $date === 'today' ? 'Aujourd’hui' : (string) ($options['reperes']->firstWhere('value', $repere)['label'] ?? $repere);
        } else {
            $filtres += ['date' => '', 'date_repere' => '', 'date_debut' => '', 'date_fin' => ''];
            $options['reperes'] = collect();
            $options['date_libelle'] = null;
        }

        return compact('filtres', 'options');
    }

    /** Paiements filtrés, les plus récents d'abord. */
    public function requete(string $campagne, array $filtres): Builder
    {
        $mots = preg_split('/\s+/u', (string) ($filtres['recherche'] ?? ''), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return $this->base($campagne)
            ->when($filtres['residence'] ?? '', fn ($q, $cite) => $q->where('cite_id', $cite))
            ->when($filtres['batiment'] ?? '', fn ($q, $batiment) => $q->whereIn('chambre_id', Chambre::query()->select('id_chambre')->where('batiment_id', $batiment)))
            ->when($filtres['statut'] ?? '', fn ($q, $statut) => $q->where('statut_paiement', $statut))
            ->when($filtres['type'] ?? '', fn ($q, $type) => $q->where('type_paiement', $type))
            ->when($filtres['canal'] ?? '', fn ($q, $canal) => $q->where('methode_paiement', $canal))
            ->when(($filtres['date'] ?? '') !== '', fn ($q) => $q->whereRaw('COALESCE(date_paiement, created_at) BETWEEN ? AND ?', [$filtres['date_debut'], $filtres['date_fin']]))
            // Chaque mot saisi : dans le n° de paiement ou de quittance, ou dans le nom, les prénoms, le matricule ou le
            // téléphone du résident.
            ->when($mots !== [], fn ($q) => $q->where(function ($recherche) use ($mots) {
                foreach ($mots as $mot) {
                    $recherche->where(fn ($champ) => $champ->where('numero_paiement', 'LIKE', "%{$mot}%")
                        ->when(Schema::hasColumn('paiements', 'numero_quittance'), fn ($c) => $c->orWhere('numero_quittance', 'LIKE', "%{$mot}%"))
                        ->orWhereHas('resident', fn ($etudiant) => $etudiant->where(fn ($e) => $e->where('name', 'LIKE', "%{$mot}%")
                            ->when(Schema::hasColumn('etudiants', 'nom'), fn ($n) => $n->orWhere('nom', 'LIKE', "%{$mot}%")->orWhere('prenoms', 'LIKE', "%{$mot}%"))
                            ->orWhere('matricule', 'LIKE', "%{$mot}%")->orWhere('telephone1', 'LIKE', "%{$mot}%"))));
                }
            }))
            ->orderByRaw('COALESCE(date_paiement, created_at) DESC')->orderByDesc('created_at');
    }

    /** Page de la liste (10 paiements) ; les liens de pagination gardent les filtres et rouvrent l'onglet. */
    public function liste(string $campagne, array $filtres): LengthAwarePaginator
    {
        $parametres = array_filter(\Illuminate\Support\Arr::except($filtres, ['date_debut', 'date_fin'])) + ['campagne' => $campagne, 'onglet' => 'paiements'];
        $fiche = $this->ficheAccessible();

        return $this->requete($campagne, $filtres)->with($this->relations())->paginate(10)->appends($parametres)
            ->through(fn (Paiement $paiement) => $this->affichage($paiement, $fiche));
    }

    /** Lignes de la page « Loyers impayés », un résident par ligne. */
    private function impayes(string $campagne): Collection
    {
        return $this->impayes[$campagne] ??= collect(app(EtudiantPaiements::class)
            ->impayesDesResidents($campagne === HousingReportingService::TOUTES_CAMPAGNES ? null : $campagne));
    }

    /**
     * Étudiants ayant des impayés, pour la vue générale : ceux en retard d'abord, puis du plus gros montant dû au plus
     * petit. `total` compte tous les étudiants concernés ; `lien` ouvre la page « Loyers impayés » de la campagne.
     */
    public function etudiantsImpayes(string $campagne, int $nombre = 5): array
    {
        $fiche = $this->ficheAccessible();
        $impayes = $this->impayes($campagne);

        return [
            'total' => $impayes->count(),
            'lien' => route('admin.hebergement.paiements.impayes', ['campagne' => $campagne]),
            'lignes' => $impayes->sortBy([fn ($a, $b) => ($b['en_retard'] > 0) <=> ($a['en_retard'] > 0), ['montant', 'desc']])->take($nombre)
                ->map(fn (array $resident) => [
                    'id' => (string) $resident['id'],
                    'resident' => trim(($resident['nom'] ?? '').' '.($resident['prenoms'] ?? '')) ?: '—',
                    'chambre' => $resident['chambre'] ?? null,
                    'lit' => $resident['lit'] ?? null,
                    'mois' => count($resident['mois']),
                    'en_retard' => (int) $resident['en_retard'],
                    'montant' => (float) $resident['montant'],
                    'lien' => $fiche ? route('admin.hebergement.campagnes_admission.show', (string) $resident['id']) : null,
                ])->values()->all(),
        ];
    }

    /**
     * Encaissements validés par jour, pour le graphique interactif de la vue générale : lignes [`aaaa-mm-jj`, montant],
     * dans l'ordre des dates. Même total que « Encaissements validés ».
     *
     * @return list<array{0: string, 1: float}>
     */
    public function encaissementsParJour(string $campagne): array
    {
        return $this->base($campagne)->where('statut_paiement', 'valide')->toBase()->get(['montant', 'date_paiement', 'created_at'])
            ->groupBy(fn ($paiement) => Carbon::parse($paiement->date_paiement ?? $paiement->created_at)->format('Y-m-d'))
            ->sortKeys()
            ->map(fn (Collection $lot, string $jour) => [$jour, (float) $lot->sum(fn ($paiement) => (float) $paiement->montant)])
            ->values()->all();
    }

    /** Colonnes des exports : celles du tableau (sans le statut, retiré du tableau à la demande du CROU). */
    public function export(string $campagne, array $filtres): array
    {
        return [
            'entetes' => ['Date', 'N° de paiement', 'Résident', 'Matricule', 'Cité', 'Logement', 'Type', 'Mois', 'Moyen de paiement', 'Montant (F CFA)'],
            'lignes' => $this->requete($campagne, $filtres)->with($this->relations())->get()->map(function (Paiement $paiement) {
                $ligne = $this->affichage($paiement, false);

                return [$ligne['date'], $ligne['numero'], $ligne['resident'], $ligne['matricule'], $ligne['cite'], $ligne['logement'],
                    $ligne['type'], $ligne['mois'], $ligne['canal'], $ligne['montant']];
            })->all(),
        ];
    }

    /**
     * Paiements reçus de la campagne (`Paiement::scopeDeCampagne`), ou de toutes les campagnes. Le versement d'un
     * remboursement de caution est enregistré comme un paiement `rembourse` (RemboursementCautionService) : argent rendu,
     * il n'a pas sa place ici.
     */
    private function base(string $campagne): Builder
    {
        return Paiement::query()->where('statut_paiement', '!=', 'rembourse')
            ->when($campagne !== HousingReportingService::TOUTES_CAMPAGNES, fn ($q) => $q->deCampagne($campagne));
    }

    private function relations(): array
    {
        return ['resident', 'cite', 'chambre.batiment', 'contrat.lit'];
    }

    /** Ligne envoyée à la page : libellés prêts à afficher, date au format français. */
    private function affichage(Paiement $paiement, bool $fiche): array
    {
        $chambre = $paiement->chambre;
        $lit = $paiement->contrat?->lit;
        $lit = $lit && (string) $lit->chambre_id === (string) $paiement->chambre_id ? $lit->numero : null;
        $mois = $paiement->mois ? formatPaiementMois($paiement->mois, 0, true) : '—';

        return [
            'id' => (string) $paiement->getKey(),
            'date' => ($paiement->date_paiement ?? $paiement->created_at)?->format('d/m/Y') ?? '—',
            'numero' => $paiement->numero_paiement ?: '—',
            'resident' => $paiement->resident?->name ?: '—',
            'matricule' => $paiement->resident?->matricule ?: '—',
            'cite' => $paiement->cite?->name ?? '—',
            'batiment' => $chambre?->batiment?->name ?? '—',
            'chambre' => $chambre?->numero_chambre ?: null,
            'lit' => $lit ? (int) $lit : null,
            'logement' => $chambre?->numero_chambre ? 'Chambre '.$chambre->numero_chambre.($lit ? ' · lit '.$lit : '') : '—',
            'type' => (string) (TypePaiement::libelle($paiement->type_paiement) ?: '—'),
            // Nature du type (NATURES) : couleur de la colonne « Type » (une avance compte comme un loyer).
            'nature' => $this->nature($paiement->type_paiement),
            'mois' => $mois === '-' ? '—' : $mois,
            'canal' => self::CANAUX[$paiement->methode_paiement] ?? ($paiement->methode_paiement ?: '—'),
            'montant' => (float) $paiement->montant,
            'statut' => (string) $paiement->statut_paiement,
            'statut_label' => self::STATUTS[$paiement->statut_paiement] ?? ((string) $paiement->statut_paiement ?: '—'),
            'lien' => $fiche && $paiement->resident_id ? route('admin.hebergement.campagnes_admission.show', (string) $paiement->resident_id) : null,
        ];
    }

    /** L'agent peut-il ouvrir le dossier d'un étudiant ? */
    private function ficheAccessible(): bool
    {
        $user = auth('admin')->user();

        return $user !== null && app(AdminAccess::class)->allows($user, 'admin.hebergement.campagnes_admission.show');
    }

    /** Nature d'un type de paiement (NATURES). */
    private function nature(?string $type): string
    {
        foreach (self::NATURES as $nature => [, $types]) {
            if (in_array((string) $type, $types, true)) {
                return $nature;
            }
        }

        return 'autres';
    }

    private function part(int|float $valeur, int|float $total): float
    {
        return $total > 0 ? round(100 * $valeur / $total, 1) : 0.0;
    }
}
