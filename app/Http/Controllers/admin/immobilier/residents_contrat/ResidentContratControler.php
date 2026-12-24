<?php

namespace App\Http\Controllers\admin\immobilier\residents_contrat;

use App\Http\Controllers\Controller;
use App\Http\Services\CampagneValidationService;
use App\Http\Services\EtudiantEditionService;
use App\Http\Services\EtudiantService;
use App\Http\Services\PaiementsAvantAttribution;
use App\Models\AssignationChambre;
use App\Models\Campagne;
use App\Models\Etudiant;
use App\Repositories\EtudiantRepository;
use App\Services\AdminAccess;
use App\Services\AdminViewAccess;
use App\Support\SimpleXlsx;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

class ResidentContratControler extends Controller
{
    /** Filtres de la page : admis à loger (liste définitive publiée) et étudiants déjà logés. */
    private const FILTRES = ['admis_a_loger', 'residents'];

    /** Statut d'inscription (`EtudiantRepository`) de chaque filtre. */
    private const STATUTS = ['admis_a_loger' => 'en_verification', 'residents' => 'residents'];

    /** Filtre « Paiement » des admis à loger : caution et avance exigées avant l'attribution, versées en totalité ou non. */
    private const PAIEMENTS = ['effectue' => 'Paiement effectué', 'non_effectue' => 'Paiement non effectué ou partiel'];

    private const ROUTE = 'admin.hebergement.residents_contrat.';

    /** Nombre maximal d'étudiants dans le PDF (au-delà : Excel, ou filtres plus précis). */
    public const LIMITE_PDF = 1000;

    private const MEMOIRE_PDF = '512M';

    public function __construct(protected EtudiantService $etudiantService) {}

    public function liste(Request $request, ?string $etat = null)
    {
        // Ancienne adresse de la liste « Admis à loger » (liens enregistrés).
        if ($etat === 'en_verification' && ! $request->wantsJson()) {
            return redirect()->route('admin.hebergement.residents_contrat.admission', ['etat' => 'admis_a_loger'] + $request->query());
        }

        try {
            if (! $request->wantsJson()) {
                return $this->pageResidents($request, $etat ?? $request->get('etat'));
            }

            $etat ??= $request->get('etat');
            $result = $this->etudiantService->getListeEtudiantsWithStats(self::STATUTS[$etat] ?? $etat);

            return response()->json(app(\App\Services\AdminViewData::class)->filter($result, $request->user('admin')));
        } catch (\Exception $e) {
            if ($request->wantsJson()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Erreur lors de la récupération de la liste',
                    'error' => \App\Support\UserFacingErrors::caught($e),
                ], 500);
            }

            return redirect()->back()->with('error', 'Erreur lors de la récupération de la liste');
        }
    }

    /**
     * Résidents et contrats (page React `Admin/Hebergement/Residents/Index`).
     * Colonnes personnelles et historique envoyés seulement avec les droits correspondants ;
     * chaque URL d'action n'est envoyée que si `AdminAccess` l'autorise.
     */
    private function pageResidents(Request $request, ?string $filtre)
    {
        $admin = $request->user('admin');
        $access = app(AdminAccess::class);
        $vues = app(AdminViewAccess::class);
        $personnel = $vues->allows($admin, 'admissions.personal');
        $historique = $vues->allows($admin, 'admissions.history');
        $etat = in_array($filtre, self::FILTRES, true) ? $filtre : 'residents';
        $url = fn (string $route, array $parametres = []) => $access->allows($admin, $route) ? route($route, $parametres) : null;
        $repository = app(EtudiantRepository::class);
        ['campagne' => $campagne, 'toutes' => $toutes, 'recherche' => $recherche, 'filtres' => $filtres, 'options' => $options, 'requete' => $requete]
            = $this->contexte($request, $etat);
        $campagneId = $campagne ? (string) $campagne->getKey() : null;
        // Choix conservé par les liens des indicateurs quand il figure dans l'adresse.
        $choixCampagne = $request->filled('campagne') ? ['campagne' => $toutes ? 'toutes' : $campagneId] : [];

        $page = $this->avecChambre($requete->paginate(10)->withQueryString());

        // Admis à loger : paiements exigés avant l'attribution (caution et avance, ou avance en réadmission).
        $admis = $etat === 'admis_a_loger';
        $paiements = [];
        if ($admis) {
            $page->getCollection()->load('derniereDemande.campagne');
            $paiements = app(PaiementsAvantAttribution::class)->etatsAvantChambre($page->getCollection());
        }
        $montantsVisibles = $access->allows($admin, 'admin.hebergement.paiements.index');

        return Inertia::render('Admin/Hebergement/Residents/Index', [
            'residents' => $page->through(function (Etudiant $etudiant) use ($personnel, $historique, $url, $etat, $admis, $paiements, $montantsVisibles) {
                $assignation = $this->logement($etudiant);
                $chambre = $assignation?->chambre;
                $paiement = $paiements[(string) $etudiant->getKey()] ?? null;

                return [
                    'id' => (string) $etudiant->id_etudiant,
                    'name' => $etudiant->name,
                    ...$etudiant->nomPrenoms(),
                    'numero_demande' => $etudiant->derniereDemande?->numero_demande,
                    'date' => $etudiant->created_at?->format('Y-m-d H:i'),
                    'personnel' => $personnel ? [
                        'telephone' => $etudiant->telephone1,
                        'date_naissance' => $etudiant->date_naissance?->toDateString(),
                    ] : null,
                    // Résidents logés seulement : nombre de demandes, chambre et contrat.
                    'demandes' => $historique && $etat === 'residents' ? (int) $etudiant->demandes_count : null,
                    'chambre' => $assignation ? [
                        'numero' => $chambre?->numero_chambre,
                        'lit' => $assignation->lit?->numero,
                        'lieu' => collect([$chambre?->batiment?->name, $chambre?->cite?->name])->filter()->implode(' · ') ?: null,
                    ] : null,
                    // Admis à loger seulement : montants envoyés avec le droit de consulter les paiements.
                    'paiement' => $paiement ? [
                        'readmission' => $paiement['volet'] === 'readmission',
                        'types' => collect($paiement['types'])->map(fn (array $solde, string $type) => [
                            'type' => $type,
                            'statut' => $solde['reste'] <= 0 ? 'paye' : ($solde['verse'] > 0 ? 'partiel' : 'non_paye'),
                            'verse' => $montantsVisibles ? $solde['verse'] : null,
                            'exige' => $montantsVisibles ? $solde['exige'] : null,
                        ])->values()->all(),
                    ] : null,
                    'urls' => [
                        'dossier' => $url('admin.hebergement.campagnes_admission.show', ['id' => $etudiant->id_etudiant]),
                        // Étudiant admis à loger : attribution de la chambre (formulaire présélectionné sur l'étudiant),
                        // une fois payées la caution et l'avance exigées.
                        'attribuer' => $admis && ($paiement['paye'] ?? false) && $etudiant->derniereDemande?->etat_dossier === 'confirme'
                            ? $url('admin.hebergement.residents_contrat.attribution', [
                                'campagneId' => $etudiant->derniereDemande->campagne_id,
                                'etudiant_id' => $etudiant->id_etudiant,
                            ])
                            : null,
                        'contrat' => $etat === 'residents' ? $url('admin.etudiant.contrat', ['etudiant' => $etudiant->id_etudiant]) : null,
                    ],
                ];
            }),
            'stats' => [
                'residents' => $repository->compterAdmissions('residents', $campagneId),
                'admis_a_loger' => $repository->compterAdmissions(self::STATUTS['admis_a_loger'], $campagneId),
            ],
            'etat' => $etat,
            'filters' => ['q' => $recherche, 'campagne' => $toutes ? 'toutes' : (string) $campagneId] + $filtres,
            'choixFiltres' => $options,
            // Liste à télécharger, filtres en cours appliqués ; `null` sans le droit, `pdf` absent au-delà de la limite.
            'exports' => $access->allows($admin, self::ROUTE.'export') ? collect(['excel', 'pdf'])
                ->reject(fn (string $format) => $format === 'pdf' && $page->total() > self::LIMITE_PDF)
                ->mapWithKeys(fn (string $format) => [$format => route(self::ROUTE.'export', ['etat' => $etat, 'format' => $format]
                    + array_filter(['q' => $recherche] + $choixCampagne + $filtres, fn ($valeur) => $valeur !== ''))])->all() : null,
            'colonnes' => ['personnel' => $personnel, 'historique' => $historique],
            // Campagne affichée (`null` : toutes les campagnes).
            'campagneActive' => $campagne ? ['id' => $campagneId, 'annee' => $campagne->annee_campagne] : null,
            'urls' => [
                'admissionDirecte' => $url('admin.etudiant.admission_directe'),
                'filtres' => $access->allows($admin, 'admin.hebergement.residents_contrat.admission')
                    ? collect(self::FILTRES)->mapWithKeys(fn ($f) => [$f => route('admin.hebergement.residents_contrat.admission', ['etat' => $f] + $choixCampagne)])
                    : null,
            ],
        ]);
    }

    /**
     * Campagne affichée, recherche, filtres et requête communs à la page et aux exports. Un filtre inconnu, ou qui n'est
     * plus proposé, est abandonné.
     *
     * @return array{campagne: ?Campagne, toutes: bool, recherche: string, filtres: array<string, string>, options: array<string, list<array{id: string, name: string}>>, requete: Builder}
     */
    private function contexte(Request $request, string $etat): array
    {
        // Campagne affichée : la campagne active, ou celle de l'adresse (`?campagne=`), `toutes` = aucun filtre.
        $campagnes = Campagne::query()->orderByDesc('created_at')->get();
        $choix = (string) $request->query('campagne', '');
        $toutes = $choix === 'toutes';
        $campagne = $toutes ? null : (($choix !== '' ? $campagnes->first(fn (Campagne $c) => (string) $c->getKey() === $choix) : null)
            ?? app(CampagneValidationService::class)->getCampagneActive()
            ?? $campagnes->first());
        $campagneId = $campagne ? (string) $campagne->getKey() : null;
        $texte = fn (string $cle): string => is_string($valeur = $request->query($cle)) ? mb_substr(trim($valeur), 0, 100) : '';
        $repository = app(EtudiantRepository::class);
        $options = $repository->optionsResidents(self::STATUTS[$etat], $campagneId, $texte('cite'))
            + ['paiements' => $etat === 'admis_a_loger' ? collect(self::PAIEMENTS)->map(fn ($name, $id) => compact('id', 'name'))->values()->all() : []];
        $filtres = [];
        foreach (['cite' => 'cites', 'batiment' => 'batiments', 'genre' => 'genres', 'filiere' => 'filieres', 'niveau' => 'niveaux', 'paiement' => 'paiements'] as $cle => $choixPossibles) {
            $filtres[$cle] = in_array($texte($cle), array_column($options[$choixPossibles], 'id'), true) ? $texte($cle) : '';
        }
        $recherche = $texte('q');

        $requete = $repository->requeteResidents(self::STATUTS[$etat], $campagneId, $recherche, $filtres);
        if ($filtres['paiement'] !== '') {
            // Montants exigés calculés (volet, conditions de la campagne) : même état que la colonne « Caution / Avance ».
            $etats = app(PaiementsAvantAttribution::class)->etatsAvantChambre((clone $requete)->with('derniereDemande.campagne')->get());
            $requete->whereKey(collect($etats)->filter(fn (array $paiement) => $paiement['paye'] === ($filtres['paiement'] === 'effectue'))
                ->keys()->map(fn ($id) => (string) $id)->all());
        }

        return compact('campagne', 'toutes', 'recherche', 'filtres', 'options', 'requete');
    }

    /**
     * Charge la chambre confirmée (bâtiment, cité, lit) des étudiants d'une page ou d'un export.
     *
     * @template T of LengthAwarePaginator|Collection
     *
     * @param  T  $etudiants
     * @return T
     */
    private function avecChambre(LengthAwarePaginator|Collection $etudiants): LengthAwarePaginator|Collection
    {
        ($etudiants instanceof Collection ? $etudiants : $etudiants->getCollection())
            ->load(['assignationsChambre' => fn ($q) => $q->where('statut', 'confirmee')->with(['chambre.batiment', 'chambre.cite', 'lit'])]);

        return $etudiants;
    }

    /**
     * Liste affichée, toutes pages confondues et filtres appliqués : classeur Excel, ou PDF A4 paysage montré dans la fenêtre
     * d'aperçu. Mêmes colonnes que l'écran, selon les mêmes droits.
     */
    public function export(Request $request, string $etat, string $format)
    {
        $admin = $request->user('admin');
        $vues = app(AdminViewAccess::class);
        $personnel = $vues->allows($admin, 'admissions.personal');
        $residents = $etat === 'residents';
        $historique = $residents && $vues->allows($admin, 'admissions.history');
        ['campagne' => $campagne, 'recherche' => $recherche, 'filtres' => $filtres, 'options' => $options, 'requete' => $requete] = $this->contexte($request, $etat);

        $nombre = (clone $requete)->count();
        if ($format === 'pdf' && $nombre > self::LIMITE_PDF) {
            throw ValidationException::withMessages(['export' => "Trop d’étudiants ({$nombre}) pour un PDF : affinez les filtres (".self::LIMITE_PDF.' au plus) ou choisissez Excel.']);
        }

        $etudiants = $this->avecChambre($requete->get());
        $paiements = [];
        if (! $residents) {
            $etudiants->load('derniereDemande.campagne');
            $paiements = app(PaiementsAvantAttribution::class)->etatsAvantChambre($etudiants);
        }
        $statut = fn (?array $solde): string => match (true) {
            $solde === null => 'Non exigée',
            $solde['reste'] <= 0 => 'Payée',
            $solde['verse'] > 0 => 'Partielle',
            default => 'Non payée',
        };

        // [en-tête, largeur relative dans le PDF, valeur].
        $colonnes = [
            ['Nom', 13, fn (Etudiant $e) => $e->nomPrenoms()['nom']],
            ['Prénoms', 18, fn (Etudiant $e) => $e->nomPrenoms()['prenoms']],
            ['N° de demande', 14, fn (Etudiant $e) => $e->derniereDemande?->numero_demande],
            ['Date de demande', 11, fn (Etudiant $e) => $e->created_at?->format('d/m/Y H:i')],
            ...($personnel ? [['Téléphone', 11, fn (Etudiant $e) => $e->telephone1]] : []),
            ...($personnel && ! $residents ? [['Date de naissance', 10, fn (Etudiant $e) => $e->date_naissance?->format('d/m/Y')]] : []),
            ...($historique ? [['Demandes', 7, fn (Etudiant $e) => (int) $e->demandes_count]] : []),
            ...($residents ? [
                ['Cité', 13, fn (Etudiant $e) => $this->logement($e)?->chambre?->cite?->name],
                ['Bâtiment', 11, fn (Etudiant $e) => $this->logement($e)?->chambre?->batiment?->name],
                ['Chambre', 8, fn (Etudiant $e) => $this->logement($e)?->chambre?->numero_chambre ?? 'Sans chambre'],
                ['Lit', 4, fn (Etudiant $e) => $this->logement($e)?->lit?->numero],
            ] : [
                ['Type de demande', 12, fn (Etudiant $e) => ($paiements[(string) $e->getKey()]['volet'] ?? '') === 'readmission' ? 'Réadmission' : 'Nouvelle admission'],
                ['Caution', 9, fn (Etudiant $e) => $statut($paiements[(string) $e->getKey()]['types']['caution'] ?? null)],
                ['Avance', 9, fn (Etudiant $e) => $statut($paiements[(string) $e->getKey()]['types']['avance'] ?? null)],
            ]),
        ];
        $entetes = ['N°', ...array_column($colonnes, 0)];
        $lignes = $etudiants->values()->map(fn (Etudiant $etudiant, int $index) => [
            $index + 1,
            ...array_map(fn (array $colonne) => $colonne[2]($etudiant) ?? '', $colonnes),
        ])->all();
        $titre = $residents ? 'Résidents logés' : 'Admis à loger';
        $fichier = ($residents ? 'residents-loges-' : 'admis-a-loger-').now()->format('Y-m-d');

        if ($format === 'excel') {
            $classeur = SimpleXlsx::download($fichier.'.xlsx', $titre, $entetes, $lignes);
            $classeur->headers->set('Cache-Control', 'private, no-store');

            return $classeur;
        }

        $memoire = ini_parse_quantity((string) ini_get('memory_limit'));
        if ($memoire > 0 && $memoire < ini_parse_quantity(self::MEMOIRE_PDF)) {
            ini_set('memory_limit', self::MEMOIRE_PDF);
        }
        $nom = fn (string $cle, string $liste): ?string => $filtres[$cle] === '' ? null : collect($options[$liste])->firstWhere('id', $filtres[$cle])['name'];
        // Largeurs ramenées à 100 %, colonne « N° » comprise.
        $largeurs = [4, ...array_column($colonnes, 1)];

        return Pdf::loadView('pdf.liste-provisoire', [
            'titre' => $titre,
            'campagne' => $campagne ? ($campagne->libelle ?: $campagne->annee_campagne) : null,
            'precisions' => collect([
                'Campagne' => $campagne ? null : 'toutes',
                'Cité' => $nom('cite', 'cites'),
                'Bâtiment' => $nom('batiment', 'batiments'),
                'Sexe' => $nom('genre', 'genres'),
                'Filière' => $nom('filiere', 'filieres'),
                'Niveau' => $nom('niveau', 'niveaux'),
                'Caution et avance' => $nom('paiement', 'paiements'),
                'Recherche' => $recherche !== '' ? '« '.$recherche.' »' : null,
            ])->filter()->map(fn (string $valeur, string $libelle) => "{$libelle} : {$valeur}")->implode(' · '),
            'entetes' => $entetes,
            'lignes' => $lignes,
            'par_page' => 25,
            'largeurs' => array_map(fn (int $largeur) => round($largeur * 100 / array_sum($largeurs), 2), $largeurs),
            'resume' => 'étudiant(s)',
            'vide' => 'Aucun étudiant pour ces filtres.',
            'pied' => 'Document confidentiel à usage interne ; situation à la date d’édition.',
        ])->setPaper('a4', 'landscape')->stream($fichier.'.pdf')->header('Cache-Control', 'private, no-store');
    }

    /** Affectation confirmée la plus récente (chargée par `avecChambre`). */
    private function logement(Etudiant $etudiant): ?AssignationChambre
    {
        return $etudiant->assignationsChambre->sortByDesc('created_at')->first();
    }

    /**
     * Modification des informations d'un étudiant (`EtudiantEditionService`) ; plus proposée dans la liste des résidents.
     * Le statut, le dossier et l'affectation ne sont pas modifiables ici (cycle géré par `DossierWorkflow`).
     */
    public function updateEtudiant(Request $request, string $etudiant, EtudiantEditionService $edition): RedirectResponse
    {
        $edition->mettreAJour($request, Etudiant::with('derniereDemande')->findOrFail($etudiant));

        return back()->with('success', 'Informations de l’étudiant mises à jour.');
    }
}
