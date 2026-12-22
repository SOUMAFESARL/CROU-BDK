<?php

namespace App\Services;

use App\Http\Services\AttributionRules;
use App\Http\Services\DossierWorkflow;
use App\Http\Services\Eligibilite\CriteresCampagne;
use App\Models\AdmissionDerogation;
use App\Models\AssignationChambre;
use App\Models\Campagne;
use App\Models\DemandeEtudiant;
use App\Models\Etudiant;
use App\Models\Filiere;
use App\Models\Genre;
use App\Models\groupeSanguin;
use App\Models\NiveauEtude;
use App\Models\User;
use App\Support\PeriodeAffichee;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;

/**
 * Onglet « Détail des demandes » du rapport « Campagnes et admissions » (modèle : « Détail des chambres » du parc) :
 * demandes déposées (hors brouillons) de la campagne affichée, ou de toutes les campagnes, avec filtres et exports.
 * Volet, sexe et dérogation suivent les règles des cartes de la vue générale (HousingReportingService::genresAdmissions).
 */
class AdmissionReportingService
{
    public const VOLETS = ['admission' => 'Admission', 'readmission' => 'Réadmission'];

    /**
     * Libellés des états du dossier dans le reporting des campagnes : ceux de DossierWorkflow, sauf « Attribué définitif »
     * affiché « Résident » (chambre attribuée, l'étudiant passe résident : docs/cycle-dossier-hebergement.md) et
     * « Clôturé » affiché « Ancien résident » (dossier clos par l'état des lieux de sortie, étudiant archivé). Le libellé
     * commun (autres écrans, API mobile) ne change pas.
     */
    public static function libellesEtats(): array
    {
        // « Recevable » (dossier validé par un agent) devient « Validé », comme l'onglet « Demandes validées » de la page
        // Admissions : « Recevable » désigne ici la recevabilité d'un dossier soumis (SOUS_ETATS).
        return array_replace(DossierWorkflow::LABELS, ['eligible' => 'Validé', 'attribue_definitif' => 'Résident', 'cloture' => 'Ancien résident']);
    }

    /**
     * État réel d'un dossier encore « Soumis » (ou « En étude », ancien parcours), d'après le classement de la page
     * Admissions (`RecevabiliteDemandes::classer`) : recevable, irrecevable (critère non conforme ou au-delà de la liste
     * élargie), en attente de la commission, ou en cours d'examen (information manquante, ou campagne sans PV rattaché :
     * pas encore classable).
     */
    public const SOUS_ETATS = [
        'recevable' => 'Recevable',
        'irrecevable' => 'Irrecevable',
        'en_attente' => 'En attente (commission)',
        'en_examen' => 'En cours d’examen',
    ];

    /** États du dossier classés plus finement par SOUS_ETATS. */
    private const ETATS_SOUMIS = ['soumis', 'en_etude'];

    /** Classement par campagne (une seule lecture par requête : service à portée de requête). */
    private array $classements = [];

    /** Sous-état par identifiant de demande, par campagne. */
    private array $sousEtats = [];

    /**
     * Classement `RecevabiliteDemandes::classer` (listes d'identifiants d'étudiants) sur la dernière demande de chaque
     * étudiant de la campagne, ou de toutes les campagnes ; `demandes` : identifiant d'étudiant => sa dernière demande.
     */
    public function classement(string $campagne): array
    {
        if (isset($this->classements[$campagne])) {
            return $this->classements[$campagne];
        }
        $population = app(\App\Repositories\EtudiantRepository::class)
            ->getPopulationDemandes($campagne === HousingReportingService::TOUTES_CAMPAGNES ? null : $campagne);
        if ($campagne !== HousingReportingService::TOUTES_CAMPAGNES) {
            $population = $population->filter(fn ($etudiant) => (string) $etudiant->derniereDemande?->campagne_id === $campagne)->values();
        }
        $classement = app(\App\Http\Services\Eligibilite\RecevabiliteDemandes::class)->classer($population);
        $classement['demandes'] = $population->mapWithKeys(fn ($etudiant) => [(string) $etudiant->getKey() => $etudiant->derniereDemande])->all();

        return $this->classements[$campagne] = $classement;
    }

    /** Identifiant de demande => clé de SOUS_ETATS, pour les dossiers soumis classés (dernière demande de l'étudiant). */
    public function sousEtats(string $campagne): array
    {
        if (isset($this->sousEtats[$campagne])) {
            return $this->sousEtats[$campagne];
        }
        $classement = $this->classement($campagne);
        $listes = fn (string $liste) => array_flip(array_map('strval', $classement[$liste] ?? []));
        [$recevables, $irrecevables, $attente] = [$listes('recevables'), $listes('rejetees'), $listes('en_attente')];
        $sousEtats = [];
        foreach ($classement['demandes'] as $etudiant => $demande) {
            if (! $demande?->getKey() || ! in_array($demande->etat_dossier, self::ETATS_SOUMIS, true)) {
                continue;
            }
            $sousEtats[(string) $demande->getKey()] = match (true) {
                isset($recevables[$etudiant]) => 'recevable',
                isset($irrecevables[$etudiant]) => 'irrecevable',
                isset($attente[$etudiant]) => 'en_attente',
                default => 'en_examen',
            };
        }

        return $this->sousEtats[$campagne] = $sousEtats;
    }

    public const GENRES = ['hommes' => 'Hommes', 'femmes' => 'Femmes', 'non_renseigne' => 'Non renseigné'];

    public const DEROGATIONS = ['oui' => 'Dossiers dérogés', 'non' => 'Dossiers non dérogés'];

    /** Situation de bourse déclarée dans la demande (`demande.boursier` ; non renseignée = non boursier). */
    public const BOURSES = ['oui' => 'Boursiers', 'non' => 'Non boursiers'];

    public function __construct(private AttributionRules $regles, private CriteresCampagne $criteres) {}

    /**
     * Filtres lus dans la requête et leurs choix : état et niveau ne proposent que les valeurs présentes dans les demandes
     * de la campagne affichée ; un choix absent ou inconnu est abandonné.
     *
     * `depot` / `depot_repere` : période de dépôt (types et canevas de PeriodeAffichee, comme le tableau de bord) ;
     * `depot_debut` / `depot_fin` en sont les bornes calculées (non reprises dans les liens).
     *
     * @return array{filtres: array{recherche: string, etat: string, volet: string, genre: string, niveau: string, filiere: string, groupe_sanguin: string, boursier: string, derogation: string, depot: string, depot_repere: string, depot_debut: string, depot_fin: string}, options: array}
     */
    public function filtresEtOptions(array $entree, string $campagne): array
    {
        $texte = fn (string $cle) => is_string($entree[$cle] ?? null) ? trim($entree[$cle]) : '';
        $perimetre = fn () => $this->base($campagne);
        $etats = $perimetre()->distinct()->pluck('etat_dossier')->all();
        // Dossiers soumis : remplacés par leur état réel (SOUS_ETATS) ; « Soumis » ne reste que pour ceux non classés.
        $sousEtats = $this->sousEtats($campagne);
        $soumis = $perimetre()->whereIn('etat_dossier', self::ETATS_SOUMIS)->toBase()->get(['id_demande', 'etat_dossier']);
        $presents = $soumis->map(fn ($demande) => $sousEtats[(string) $demande->id_demande] ?? null)->filter()->unique()->all();
        $nonClasses = $soumis->reject(fn ($demande) => isset($sousEtats[(string) $demande->id_demande]))->pluck('etat_dossier')->unique()->all();
        $choixEtats = collect(self::libellesEtats())->flatMap(fn ($label, $etat) => match (true) {
            $etat === 'soumis' => collect(self::SOUS_ETATS)->only($presents)->all() + (in_array('soumis', $nonClasses, true) ? ['soumis' => $label] : []),
            in_array($etat, self::ETATS_SOUMIS, true) => in_array($etat, $nonClasses, true) ? [$etat => $label] : [],
            default => in_array($etat, $etats, true) ? [$etat => $label] : [],
        });
        $codes = $perimetre()->whereNotNull('niveau_etude_actuel_code')->distinct()->pluck('niveau_etude_actuel_code')->all();
        $niveaux = NiveauEtude::query()->whereIn('id_niveau_etude', $codes)->orderBy('ordre')->orderBy('name')->pluck('name', 'id_niveau_etude');
        $liste = fn ($valeurs) => collect($valeurs)->map(fn ($label, $id) => ['id' => (string) $id, 'name' => (string) $label])->values();
        // Filière de la demande (`demande.filiere_code` = `filiere.id_filiere`) et groupe sanguin de l'étudiant
        // (`etudiants.groupe_sanguin_id`) : seules les valeurs présentes dans les demandes de la campagne.
        $filieres = Schema::hasColumn('demande', 'filiere_code') && Schema::hasTable('filiere')
            ? Filiere::query()->whereIn('id_filiere', $perimetre()->whereNotNull('filiere_code')->distinct()->pluck('filiere_code')->all())
                ->orderBy('name')->pluck('name', 'id_filiere')
            : collect();
        $groupes = Schema::hasColumn('etudiants', 'groupe_sanguin_id') && Schema::hasTable('groupe_sanguins')
            ? groupeSanguin::query()->whereIn('id', Etudiant::withTrashed()->whereIn('id_etudiant', $perimetre()->select('etudiant_id'))
                ->whereNotNull('groupe_sanguin_id')->distinct()->pluck('groupe_sanguin_id')->all())->orderBy('id')->pluck('name', 'id')
            : collect();

        $options = [
            'etats' => $liste($choixEtats),
            'volets' => $liste(self::VOLETS),
            'genres' => $liste(self::GENRES),
            'niveaux' => $liste($niveaux),
            'filieres' => $liste($filieres),
            'groupes_sanguins' => $liste($groupes),
            'derogations' => Schema::hasTable((new AdmissionDerogation)->getTable()) ? $liste(self::DEROGATIONS) : collect(),
            'bourses' => Schema::hasColumn('demande', 'boursier') ? $liste(self::BOURSES) : collect(),
        ];
        $filtres = ['recherche' => mb_substr($texte('recherche'), 0, 50)];
        // Date de dépôt (choix du tableau de bord : type de période puis canevas précis) ; sans type, toutes les dates.
        $periodes = app(PeriodeAffichee::class);
        $depot = $texte('depot');
        if (array_key_exists($depot, PeriodeAffichee::PERIODS)) {
            [$depot, $debut, $fin, $repere] = $periodes->resolvePeriod($depot, $texte('depot_repere'));
            $filtres += ['depot' => $depot, 'depot_repere' => $repere, // Début en date seule (périodes commencées à minuit), comme le rapport : comparaison sûre avec une date sans heure.
                'depot_debut' => $debut->toDateString(), 'depot_fin' => $fin->toDateTimeString()];
            $options['reperes'] = collect($periodes->periodReferences($depot, $depot === 'campaign' ? $periodes->campaignYears() : []));
            $options['depot_libelle'] = $this->libelleDepot($depot, $repere, $options['reperes']);
        } else {
            $filtres += ['depot' => '', 'depot_repere' => '', 'depot_debut' => '', 'depot_fin' => ''];
            $options['reperes'] = collect();
            $options['depot_libelle'] = null;
        }
        foreach (['etat' => 'etats', 'volet' => 'volets', 'genre' => 'genres', 'niveau' => 'niveaux', 'filiere' => 'filieres',
            'groupe_sanguin' => 'groupes_sanguins', 'boursier' => 'bourses', 'derogation' => 'derogations'] as $cle => $choix) {
            $valeur = $texte($cle);
            $filtres[$cle] = $options[$choix]->contains('id', $valeur) ? $valeur : '';
        }

        return compact('filtres', 'options');
    }

    /** Demandes filtrées, les plus récentes d'abord. */
    public function requete(string $campagne, array $filtres): Builder
    {
        return $this->base($campagne)
            ->when($filtres['etat'], fn ($query, $etat) => $this->filtrerEtat($query, $campagne, $etat))
            ->when(($filtres['depot'] ?? '') !== '', fn ($query) => $query->whereRaw('COALESCE(date_demande, created_at) BETWEEN ? AND ?', [$filtres['depot_debut'], $filtres['depot_fin']]))
            ->when($filtres['niveau'], fn ($query, $niveau) => $query->where('niveau_etude_actuel_code', $niveau))
            ->when($filtres['filiere'] ?? '', fn ($query, $filiere) => $query->where('filiere_code', $filiere))
            ->when($filtres['boursier'] ?? '', fn ($query, $bourse) => $bourse === 'oui'
                ? $query->where('boursier', true)
                : $query->where(fn ($q) => $q->where('boursier', false)->orWhereNull('boursier')))
            ->when($filtres['groupe_sanguin'] ?? '', fn ($query, $groupe) => $query->whereIn('etudiant_id', Etudiant::withTrashed()->select('id_etudiant')->where('groupe_sanguin_id', $groupe)))
            ->when($filtres['volet'], fn ($query, $volet) => $this->filtrerVolet($query, $volet))
            ->when($filtres['genre'], fn ($query, $genre) => $this->filtrerGenre($query, $genre))
            ->when($filtres['derogation'], fn ($query, $derogation) => $derogation === 'oui'
                ? $query->whereIn('id_demande', $this->derogees())
                : $query->whereNotIn('id_demande', $this->derogees()))
            ->when($filtres['recherche'], function ($query, $recherche) {
                $motif = '%'.addcslashes($recherche, '%_\\').'%';
                $query->where(fn ($q) => $q->where('numero_demande', 'like', $motif)
                    ->orWhereIn('etudiant_id', Etudiant::withTrashed()->select('id_etudiant')->where(fn ($e) => $e
                        ->where('name', 'like', $motif)->orWhere('matricule', 'like', $motif)->orWhere('telephone1', 'like', $motif))));
            })
            ->orderByDesc('date_demande')->orderByDesc('created_at')->orderBy('id_demande');
    }

    /** Page de la liste (10 demandes) ; les liens de pagination gardent les filtres et rouvrent l'onglet. */
    public function liste(string $campagne, array $filtres, User $user): LengthAwarePaginator
    {
        $page = $this->requete($campagne, $filtres)->paginate(10)->withQueryString()->appends('onglet', 'demandes');

        return $page->setCollection(collect($this->lignes($page->getCollection(), $user, $campagne)));
    }

    /**
     * Une ligne par demande : étudiant (lien vers son dossier si l'agent peut l'ouvrir), sexe, volet, niveau, campagne,
     * date de dépôt, état du dossier et dérogation approuvée.
     *
     * @param  \Illuminate\Support\Collection<int, DemandeEtudiant>  $demandes
     */
    public function lignes($demandes, User $user, ?string $campagne = null): array
    {
        $sousEtats = $campagne === null ? [] : $this->sousEtats($campagne);
        $demandes = collect($demandes);
        $demandes->each(fn (DemandeEtudiant $demande) => $demande->loadMissing(['campagne' => fn ($q) => $q->withTrashed()]));
        $etudiants = Etudiant::withTrashed()->whereIn('id_etudiant', $demandes->pluck('etudiant_id')->filter()->unique()->values())
            ->get(['id_etudiant', 'name', 'matricule', 'genre_id'])->keyBy(fn (Etudiant $etudiant) => (string) $etudiant->getKey());
        $sexes = $this->sexes();
        $niveaux = NiveauEtude::query()->whereIn('id_niveau_etude', $demandes->pluck('niveau_etude_actuel_code')->filter()->unique()->values())
            ->pluck('name', 'id_niveau_etude');
        $volets = $demandes->groupBy('campagne_id')->map(fn ($lot) => $this->criteres->voletsDemandes($lot));
        $derogees = Schema::hasTable((new AdmissionDerogation)->getTable())
            ? AdmissionDerogation::query()->where('status', 'approved')->whereIn('demande_id', $demandes->map(fn (DemandeEtudiant $demande) => $demande->getKey())->all())
                ->distinct()->pluck('demande_id')->map(fn ($id) => (string) $id)->flip()
            : collect();
        $acces = app(AdminAccess::class);
        $fiche = $acces->allows($user, 'admin.hebergement.campagnes_admission.show');

        return $demandes->map(function (DemandeEtudiant $demande) use ($etudiants, $sexes, $niveaux, $volets, $derogees, $fiche, $sousEtats) {
            $sousEtat = $sousEtats[(string) $demande->getKey()] ?? null;
            $etudiant = $etudiants->get((string) $demande->etudiant_id);
            $date = $demande->date_demande ?? $demande->created_at;

            return [
                'id' => (string) $demande->getKey(),
                'numero' => (string) ($demande->numero_demande ?? '—'),
                'etudiant' => $etudiant?->name ?: '—',
                'matricule' => $etudiant?->matricule ?: '—',
                'genre' => match ($sexes[$etudiant?->genre_id] ?? null) {
                    'm' => 'Homme',
                    'f' => 'Femme',
                    default => '—',
                },
                'volet' => self::VOLETS[$volets[$demande->campagne_id][(string) $demande->etudiant_id] ?? 'admission'],
                'niveau' => $niveaux[$demande->niveau_etude_actuel_code] ?? ($demande->niveau_etude_actuel_code ?: '—'),
                'campagne' => $demande->campagne?->libelle ?: ($demande->campagne?->annee_campagne ?? '—'),
                'date' => $date ? \Illuminate\Support\Carbon::parse($date)->format('d/m/Y') : '—',
                'etat' => (string) $demande->etat_dossier,
                // Dossier soumis classé : son état réel (recevable, irrecevable…) à la place de « Soumis ».
                'sous_etat' => $sousEtat,
                'etat_label' => $sousEtat ? self::SOUS_ETATS[$sousEtat] : (self::libellesEtats()[$demande->etat_dossier] ?? (string) $demande->etat_dossier),
                'derogation' => $derogees->has((string) $demande->getKey()),
                'lien' => $fiche && $etudiant ? route('admin.hebergement.campagnes_admission.show', $etudiant->getKey()) : null,
            ];
        })->values()->all();
    }

    /** Colonnes des exports : celles du tableau (la campagne seulement pour « Toutes les campagnes »). */
    public function export(string $campagne, array $filtres, User $user): array
    {
        $toutes = $campagne === HousingReportingService::TOUTES_CAMPAGNES;
        $lignes = collect($this->lignes($this->requete($campagne, $filtres)->get(), $user, $campagne));

        return [
            'entetes' => [...($toutes ? ['Campagne'] : []), 'N° demande', 'Étudiant', 'Matricule', 'Genre', 'Type de demande', 'Niveau', 'Dépôt', 'État du dossier', 'Dérogation'],
            'lignes' => $lignes->map(fn (array $ligne) => [
                ...($toutes ? [$ligne['campagne']] : []),
                $ligne['numero'], $ligne['etudiant'], $ligne['matricule'], $ligne['genre'], $ligne['volet'], $ligne['niveau'],
                $ligne['date'], $ligne['etat_label'], $ligne['derogation'] ? 'Oui' : 'Non',
            ])->all(),
        ];
    }

    /** Libellé de la période de dépôt choisie (« Aujourd’hui », « Ce mois · Décembre 2026 »…), pour le PDF. */
    private function libelleDepot(string $depot, string $repere, Collection $reperes): string
    {
        if ($depot === 'today') {
            return 'Aujourd’hui';
        }

        return (string) ($reperes->firstWhere('value', $repere)['label'] ?? $repere);
    }

    /** Filtre « État du dossier » : un état du parcours, ou un état réel de dossier soumis (SOUS_ETATS). */
    private function filtrerEtat(Builder $query, string $campagne, string $etat): Builder
    {
        $sousEtats = $this->sousEtats($campagne);
        if (isset(self::SOUS_ETATS[$etat])) {
            return $query->whereIn('id_demande', array_map('strval', array_keys(array_filter($sousEtats, fn ($cle) => $cle === $etat))));
        }

        return $query->where('etat_dossier', $etat)
            ->when(in_array($etat, self::ETATS_SOUMIS, true) && $sousEtats !== [], fn ($q) => $q->whereNotIn('id_demande', array_map('strval', array_keys($sousEtats))));
    }

    /** Demandes déposées (hors brouillons) de la campagne, ou de toutes les campagnes. */
    private function base(string $campagne): Builder
    {
        return DemandeEtudiant::query()->where('etat_dossier', '!=', 'brouillon')
            ->when($campagne !== HousingReportingService::TOUTES_CAMPAGNES, fn ($query) => $query->where('campagne_id', $campagne));
    }

    /** Identifiants de genre => 'm', 'f' ou null (`AttributionRules::sexeGenre`). */
    private function sexes(): Collection
    {
        return Genre::query()->pluck('name', 'id')->map(fn ($nom) => $this->regles->sexeGenre($nom));
    }

    private function filtrerGenre(Builder $query, string $genre): Builder
    {
        $sexes = $this->sexes();
        $ids = fn (string $sexe) => $sexes->filter(fn ($valeur) => $valeur === $sexe)->keys()->all();
        $etudiants = fn (array $genres) => Etudiant::withTrashed()->select('id_etudiant')->whereIn('genre_id', $genres);

        return match ($genre) {
            'hommes' => $query->whereIn('etudiant_id', $etudiants($ids('m'))),
            'femmes' => $query->whereIn('etudiant_id', $etudiants($ids('f'))),
            default => $query->whereNotIn('etudiant_id', $etudiants([...$ids('m'), ...$ids('f')])),
        };
    }

    /**
     * Volet en SQL (même règle que `CriteresCampagne::voletsDemandes`) : celui de la campagne si elle n'en ouvre qu'un ;
     * sinon (campagne mixte, ou sans volet coché) réadmission pour un ancien résident, logé hors de cette campagne.
     */
    private function filtrerVolet(Builder $query, string $volet): Builder
    {
        $seul = fn (bool $admission) => Campagne::withTrashed()->select('id_campagne')
            ->where('admission', $admission)->where('readmission', ! $admission);
        $mixtes = Campagne::withTrashed()->select('id_campagne')->whereColumn('admission', 'readmission');
        $table = (new AssignationChambre)->getTable();
        $ancien = fn ($q) => $q->whereExists(fn ($sous) => $sous->from($table)
            ->whereColumn("$table.etudiant_id", 'demande.etudiant_id')
            ->where(fn ($c) => $c->whereNull("$table.campagne_id")->orWhereColumn("$table.campagne_id", '!=', 'demande.campagne_id')));

        return $volet === 'readmission'
            ? $query->where(fn ($q) => $q->whereIn('campagne_id', $seul(false))
                ->orWhere(fn ($m) => $ancien($m->whereIn('campagne_id', $mixtes))))
            : $query->where(fn ($q) => $q->whereIn('campagne_id', $seul(true))
                ->orWhere(fn ($m) => $m->whereIn('campagne_id', $mixtes)->whereNot(fn ($n) => $ancien($n))));
    }

    private function derogees()
    {
        return AdmissionDerogation::query()->where('status', 'approved')->select('demande_id');
    }
}
