<?php

namespace App\Services;

use App\Http\Services\AttributionRules;
use App\Http\Services\Eligibilite\CriteresCampagne;
use App\Models\AssignationChambre;
use App\Models\Etudiant;
use App\Models\Filiere;
use App\Models\Genre;
use App\Models\NiveauEtude;
use App\Models\StudentContractApproval;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Rapport « Résidents et contrats » (modèle : « Campagnes et admissions ») : uniquement les étudiants résidents
 * (`statut_inscription = residents`), de la campagne affichée ou de toutes les campagnes.
 *
 * Un résident appartient à une campagne comme sur la page « Résidents et contrats » (`EtudiantRepository::filtrerCampagne`) :
 * sa dernière demande est de cette campagne, ou il y a une affectation confirmée. Son logement est son affectation
 * confirmée en cours la plus récente (celle du contrat : `StudentContractApprovalService::current`).
 *
 * Les données de chaque résident sont lues une fois par requête (service `scoped`) : la vue générale, la liste et les
 * exports filtrent la même collection.
 */
class ResidentReportingService
{
    public const VOLETS = AdmissionReportingService::VOLETS;

    public const GENRES = AdmissionReportingService::GENRES;

    public const BOURSES = AdmissionReportingService::BOURSES;

    /** Contrat de logement de l'affectation en cours : approuvé par le résident, ou pas encore. */
    public const CONTRATS = ['approuve' => 'Contrat approuvé', 'a_approuver' => 'Contrat à approuver'];

    /** Résidents par campagne (une lecture par requête). */
    private array $residents = [];

    public function __construct(private AttributionRules $regles, private CriteresCampagne $criteres) {}

    /**
     * Étudiants résidents de la campagne (dernière demande, ou affectation confirmée en cours), ou de toutes les campagnes.
     * Contrairement à la page « Résidents et contrats », une affectation terminée (date de fin passée) ne rattache pas
     * le résident à son ancienne campagne : un réadmis n'est compté que dans sa campagne actuelle.
     */
    public function base(string $campagne): Builder
    {
        return Etudiant::query()->where(DB::raw('LOWER(statut_inscription)'), 'residents')
            ->when($campagne !== HousingReportingService::TOUTES_CAMPAGNES, fn ($query) => $query->where(fn ($q) => $q
                ->whereHas('derniereDemande', fn ($d) => $d->where('campagne_id', $campagne))
                ->orWhereHas('assignationsChambre', fn ($a) => $a->where('statut', 'confirmee')->where('campagne_id', $campagne)
                    ->where(fn ($c) => $c->whereNull('date_fin')->orWhere('date_fin', '>', now())))));
    }

    /**
     * Un tableau par résident, du plus récent entré au plus ancien : identité, sexe (`m`, `f` ou null), volet de sa
     * dernière demande (`CriteresCampagne::voletsDemandes`, admission sans demande), niveau, filière, bourse, logement
     * (cité, bâtiment, chambre, lit, type de chambre), date d'entrée et contrat.
     */
    public function residents(string $campagne): Collection
    {
        if (isset($this->residents[$campagne])) {
            return $this->residents[$campagne];
        }

        $etudiants = $this->base($campagne)->with(['derniereDemande.campagne' => fn ($q) => $q->withTrashed()])->get();
        $ids = $etudiants->map(fn (Etudiant $etudiant) => (string) $etudiant->getKey())->all();
        $sexes = Genre::query()->pluck('name', 'id')->map(fn ($nom) => $this->regles->sexeGenre($nom));
        $volets = $etudiants->pluck('derniereDemande')->filter()->groupBy('campagne_id')
            ->flatMap(fn ($lot) => $this->criteres->voletsDemandes($lot))->all();
        // Logement en cours : affectation confirmée non terminée la plus récente (comme le contrat).
        $logements = $ids === [] ? collect() : AssignationChambre::query()->confirmees()->whereIn('etudiant_id', $ids)
            ->where(fn ($q) => $q->whereNull('date_fin')->orWhere('date_fin', '>', now()))
            ->with(['chambre.cite', 'chambre.batiment', 'chambre.typeChambre', 'lit'])
            ->orderByDesc('date_assignation')->orderByDesc('created_at')->get()
            ->unique(fn (AssignationChambre $assignation) => (string) $assignation->etudiant_id)
            ->keyBy(fn (AssignationChambre $assignation) => (string) $assignation->etudiant_id);
        $contrats = $logements->isEmpty() || ! Schema::hasTable((new StudentContractApproval)->getTable()) ? collect()
            : StudentContractApproval::query()->whereIn('assignment_id', $logements->map->getKey()->values()->all())
                ->get(['assignment_id', 'approved_at'])->keyBy(fn ($contrat) => (string) $contrat->assignment_id);
        $niveaux = NiveauEtude::query()->whereIn('id_niveau_etude', $etudiants->pluck('derniereDemande.niveau_etude_actuel_code')->filter()->unique()->values())
            ->orderBy('ordre')->orderBy('name')->get(['id_niveau_etude', 'name', 'ordre'])->keyBy(fn ($niveau) => (string) $niveau->id_niveau_etude);
        $filieres = Schema::hasTable('filiere')
            ? Filiere::query()->whereIn('id_filiere', $etudiants->pluck('derniereDemande.filiere_code')->filter()->unique()->values())->pluck('name', 'id_filiere')
            : collect();
        $acces = app(AdminAccess::class);
        $user = auth('admin')->user();
        $fiche = $user && $acces->allows($user, 'admin.hebergement.campagnes_admission.show');

        return $this->residents[$campagne] = $etudiants->map(function (Etudiant $etudiant) use ($sexes, $volets, $logements, $contrats, $niveaux, $filieres, $fiche) {
            $id = (string) $etudiant->getKey();
            $demande = $etudiant->derniereDemande;
            /** @var AssignationChambre|null $logement */
            $logement = $logements->get($id);
            $chambre = $logement?->chambre;
            $contrat = $logement ? $contrats->get((string) $logement->getKey()) : null;
            $approbation = $contrat?->approved_at ? Carbon::parse($contrat->approved_at) : null;
            $niveau = $niveaux->get((string) $demande?->niveau_etude_actuel_code);
            $lit = $logement?->lit && (string) $logement->lit->chambre_id === (string) $logement->chambre_id ? $logement->lit->numero : null;

            return [
                'id' => $id,
                'etudiant' => $etudiant->name ?: '—',
                'matricule' => $etudiant->matricule ?: '—',
                'telephone' => (string) ($etudiant->telephone1 ?? ''),
                'sexe' => $sexes[$etudiant->genre_id] ?? null,
                'pmr' => $etudiant->pmr_confirme ? 'oui' : 'non',
                'groupe_sanguin' => (string) ($etudiant->groupe_sanguin_id ?? 'inconnu'),
                'volet' => $volets[$id] ?? 'admission',
                'niveau_id' => $niveau ? (string) $niveau->id_niveau_etude : '',
                'niveau' => $niveau?->name ?? ($demande?->niveau_etude_actuel_code ?: '—'),
                'niveau_ordre' => $niveau?->ordre,
                'filiere_id' => (string) ($demande?->filiere_code ?? ''),
                'filiere' => $filieres[$demande?->filiere_code] ?? '—',
                'boursier' => (bool) ($demande?->boursier ?? false),
                'campagne' => $demande?->campagne?->libelle ?: ($demande?->campagne?->annee_campagne ?? '—'),
                'cite_id' => (string) ($chambre?->cite_id ?? ''),
                'cite' => $chambre?->cite?->name ?? '—',
                'batiment_id' => (string) ($chambre?->batiment_id ?? ''),
                'batiment' => $chambre?->batiment?->name ?? '—',
                'chambre_id' => (string) ($logement?->chambre_id ?? ''),
                'chambre' => $chambre?->numero_chambre ?? '—',
                'lit' => $lit,
                'type_id' => (string) ($chambre?->type_chambre_id ?? ''),
                'type' => $chambre?->typeChambre?->name ?? '—',
                'entree' => $logement?->date_assignation ? Carbon::parse($logement->date_assignation) : null,
                'contrat' => $approbation ? 'approuve' : 'a_approuver',
                'approbation' => $approbation,
                'lien' => $fiche ? route('admin.hebergement.campagnes_admission.show', $id) : null,
            ];
        })->sortByDesc(fn (array $resident) => $resident['entree']?->timestamp ?? 0)->values();
    }

    /**
     * Filtres lus dans la requête et leurs choix : seules les valeurs présentes parmi les résidents de la campagne sont
     * proposées, et en cascade (le bâtiment ne se choisit qu'avec la cité, ou d'emblée s'il n'y a qu'une cité). Un choix
     * absent, inconnu ou plus proposé est abandonné. Pas de filtre de date d'entrée (retiré à la demande du CROU).
     */
    public function filtresEtOptions(array $entree, string $campagne): array
    {
        $texte = fn (string $cle) => is_string($entree[$cle] ?? null) ? trim($entree[$cle]) : '';
        $residents = $this->residents($campagne);
        $liste = fn ($valeurs) => collect($valeurs)->map(fn ($label, $id) => ['id' => (string) $id, 'name' => (string) $label])->values();
        $presents = fn (Collection $lignes, string $id, string $nom) => $lignes->filter(fn (array $ligne) => $ligne[$id] !== '')
            ->mapWithKeys(fn (array $ligne) => [$ligne[$id] => $ligne[$nom]])->sort();
        $cites = $presents($residents, 'cite_id', 'cite');
        $filtres = ['recherche' => mb_substr($texte('recherche'), 0, 50)];
        $filtres['residence'] = $cites->has($texte('residence')) ? $texte('residence') : '';
        $dansCite = $filtres['residence'] !== '' || $cites->count() === 1
            ? $residents->filter(fn (array $ligne) => $filtres['residence'] === '' || $ligne['cite_id'] === $filtres['residence'])
            : null;
        $batiments = $dansCite ? $presents($dansCite, 'batiment_id', 'batiment') : collect();
        $filtres['batiment'] = $batiments->has($texte('batiment')) ? $texte('batiment') : '';
        $perimetre = ($dansCite ?? $residents)->filter(fn (array $ligne) => $filtres['batiment'] === '' || $ligne['batiment_id'] === $filtres['batiment']);
        $niveaux = $perimetre->filter(fn (array $ligne) => $ligne['niveau_id'] !== '')
            ->sortBy(fn (array $ligne) => [$ligne['niveau_ordre'] ?? PHP_INT_MAX, $ligne['niveau']])
            ->mapWithKeys(fn (array $ligne) => [$ligne['niveau_id'] => $ligne['niveau']]);

        $groupes = collect();
        if (Schema::hasTable('groupe_sanguins')) {
            $ids = $perimetre->pluck('groupe_sanguin')->unique();
            $groupes = DB::table('groupe_sanguins')->whereIn('id', $ids->reject(fn ($id) => $id === 'inconnu'))
                ->orderBy('name')->pluck('name', 'id');
            if ($ids->containsStrict('inconnu')) {
                $groupes->put('inconnu', 'Non renseigné');
            }
        }
        $options = [
            'cites' => $liste($cites),
            'batiments' => $liste($batiments),
            'types' => $liste($presents($perimetre, 'type_id', 'type')),
            'genres' => $liste(self::GENRES),
            'pmr' => Schema::hasColumn('etudiants', 'pmr_confirme') ? $liste(['oui' => 'Oui', 'non' => 'Non']) : collect(),
            'groupes_sanguins' => $liste($groupes),
            'volets' => $liste(self::VOLETS),
            'niveaux' => $liste($niveaux),
            'filieres' => $liste($presents($perimetre, 'filiere_id', 'filiere')),
            'bourses' => Schema::hasColumn('demande', 'boursier') ? $liste(self::BOURSES) : collect(),
            'contrats' => $liste(self::CONTRATS),
        ];
        foreach (['type' => 'types', 'genre' => 'genres', 'volet' => 'volets', 'niveau' => 'niveaux', 'filiere' => 'filieres',
            'pmr' => 'pmr', 'groupe_sanguin' => 'groupes_sanguins', 'boursier' => 'bourses', 'contrat' => 'contrats'] as $cle => $choix) {
            $valeur = $texte($cle);
            $filtres[$cle] = $options[$choix]->contains('id', $valeur) ? $valeur : '';
        }

        return compact('filtres', 'options');
    }

    /** Résidents retenus par les filtres (`filtresEtOptions`), dans l'ordre de `residents()`. */
    public function filtrer(string $campagne, array $filtres): Collection
    {
        $sexe = ['hommes' => 'm', 'femmes' => 'f'];
        $mots = preg_split('/\s+/u', $this->normaliser($filtres['recherche'] ?? ''), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return $this->residents($campagne)->filter(function (array $ligne) use ($filtres, $sexe, $mots) {
            $egal = fn (string $filtre, string $champ) => ($filtres[$filtre] ?? '') === '' || $ligne[$champ] === $filtres[$filtre];
            if (! $egal('residence', 'cite_id') || ! $egal('batiment', 'batiment_id') || ! $egal('type', 'type_id')
                || ! $egal('pmr', 'pmr') || ! $egal('groupe_sanguin', 'groupe_sanguin')
                || ! $egal('volet', 'volet') || ! $egal('niveau', 'niveau_id') || ! $egal('filiere', 'filiere_id') || ! $egal('contrat', 'contrat')) {
                return false;
            }
            if (($filtres['genre'] ?? '') !== '' && $ligne['sexe'] !== ($sexe[$filtres['genre']] ?? null)) {
                return false;
            }
            if (($filtres['boursier'] ?? '') !== '' && $ligne['boursier'] !== ($filtres['boursier'] === 'oui')) {
                return false;
            }
            // Chaque mot saisi : dans le nom, le matricule, le téléphone ou le numéro de chambre (sans accents ni casse).
            $texte = $this->normaliser(implode(' ', [$ligne['etudiant'], $ligne['matricule'], $ligne['telephone'], $ligne['chambre']]));

            return collect($mots)->every(fn (string $mot) => str_contains($texte, $mot));
        })->values();
    }

    /** Page de la liste (10 résidents) ; les liens de pagination gardent les filtres et rouvrent l'onglet. */
    public function liste(string $campagne, array $filtres, int $page = 1): LengthAwarePaginator
    {
        $lignes = $this->filtrer($campagne, $filtres);
        $parPage = 10;
        $page = max(1, min($page, (int) ceil(max(1, $lignes->count()) / $parPage)));
        $parametres = array_filter($filtres) + ['campagne' => $campagne, 'onglet' => 'residents'];

        return (new LengthAwarePaginator($lignes->forPage($page, $parPage)->map(fn (array $ligne) => $this->affichage($ligne))->values(),
            $lignes->count(), $parPage, $page, ['path' => request()->url()]))->appends($parametres);
    }

    /** Colonnes des exports : celles du tableau (la campagne seulement pour « Toutes les campagnes »). */
    public function export(string $campagne, array $filtres): array
    {
        $toutes = $campagne === HousingReportingService::TOUTES_CAMPAGNES;

        return [
            'entetes' => [...($toutes ? ['Campagne'] : []), 'Étudiant', 'Matricule', 'Genre', 'Type de demande', 'Niveau', 'Cité', 'Bâtiment', 'Chambre', 'Type de chambre', 'Entrée', 'Contrat'],
            'lignes' => $this->filtrer($campagne, $filtres)->map(function (array $ligne) use ($toutes) {
                $affiche = $this->affichage($ligne);

                return [
                    ...($toutes ? [$ligne['campagne']] : []),
                    $ligne['etudiant'], $ligne['matricule'], $affiche['genre'], $affiche['volet'], $ligne['niveau'], $ligne['cite'], $ligne['batiment'],
                    $affiche['logement'], $ligne['type'], $affiche['entree'], $affiche['contrat_label'],
                ];
            })->all(),
        ];
    }

    /** Ligne envoyée à la page : libellés prêts à afficher, dates au format français. */
    private function affichage(array $ligne): array
    {
        return [
            'id' => $ligne['id'],
            'etudiant' => $ligne['etudiant'],
            'matricule' => $ligne['matricule'],
            'genre' => match ($ligne['sexe']) {
                'm' => 'Homme',
                'f' => 'Femme',
                default => '—',
            },
            'volet' => self::VOLETS[$ligne['volet']] ?? self::VOLETS['admission'],
            'niveau' => $ligne['niveau'],
            'campagne' => $ligne['campagne'],
            'cite' => $ligne['cite'],
            'batiment' => $ligne['batiment'],
            'chambre' => $ligne['chambre'] === '—' ? null : $ligne['chambre'],
            'lit' => $ligne['lit'] ? (int) $ligne['lit'] : null,
            'logement' => $ligne['chambre'] === '—' ? '—' : 'Chambre '.$ligne['chambre'].($ligne['lit'] ? ' · lit '.$ligne['lit'] : ''),
            'type' => $ligne['type'],
            'entree' => $ligne['entree']?->format('d/m/Y') ?? '—',
            'contrat' => $ligne['contrat'],
            'contrat_label' => $ligne['approbation'] ? 'Approuvé le '.$ligne['approbation']->format('d/m/Y') : 'À approuver',
            'lien' => $ligne['lien'],
        ];
    }

    private function normaliser(string $texte): string
    {
        return mb_strtolower(\Illuminate\Support\Str::ascii($texte));
    }
}
