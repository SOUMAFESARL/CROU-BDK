<?php

namespace App\Services;

use App\Http\Services\CatalogueSanctions;
use App\Models\Chambre;
use App\Models\Cite;
use App\Models\DepartureRequest;
use App\Models\DisciplinaryReport;
use App\Models\EtatDesLieux;
use App\Models\MotifCloture;
use App\Models\OrdreTravail;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;

/**
 * Listes détaillées des onglets de « Vie résidentielle » : ordres de travail, demandes de sortie, incidents
 * (« Liste des annonces » retirée à la demande du CROU : l'onglet Annonces n'a que ses indicateurs et graphiques).
 * Même période et même cité que les indicateurs de l'onglet ; les sorties encore à réaliser y figurent toujours.
 * Une cellule est une valeur simple, ou un tableau `texte` avec `sous` (2e ligne), `ton` (pastille) et `lien`.
 */
class VieResidentielleReportingService
{
    /** Onglet => droit de consultation. */
    public const DROITS = [
        'maintenance' => 'hebergement.maintenance.view',
        'departs' => 'hebergement.departs.view',
        'etats-lieux' => 'hebergement.departs.view',
        'discipline' => 'hebergement.discipline.view',
    ];

    private const MODELES = [
        'maintenance' => OrdreTravail::class,
        'departs' => DepartureRequest::class,
        'etats-lieux' => EtatDesLieux::class,
        'discipline' => DisciplinaryReport::class,
    ];

    private const TITRES = [
        'maintenance' => 'Demandes de maintenance et ordres de travail',
        'departs' => 'Liste des demandes de sortie',
        'etats-lieux' => 'Liste des états des lieux',
        'discipline' => 'Liste des incidents',
    ];

    private const RECHERCHES = [
        'maintenance' => 'N° d’OT, intervention, chambre…',
        'departs' => 'Nom, matricule, chambre…',
        'etats-lieux' => 'Nom, matricule, chambre…',
        'discipline' => 'Nom, matricule, n° de rapport…',
    ];

    public const SITUATIONS_SORTIE = ['a_traiter' => 'À traiter', 'a_venir' => 'Sortie à venir', 'en_retard' => 'Sortie en retard', 'cloturee' => 'Clôturée', 'refusee' => 'Refusée ou annulée'];

    private const TONS_SORTIE = ['a_traiter' => 'warning', 'a_venir' => 'info', 'en_retard' => 'danger', 'cloturee' => 'success', 'refusee' => 'neutral'];

    public const PRIORITES = ['critique' => 'Critique', 'elevee' => 'Élevée', 'moyenne' => 'Moyenne', 'faible' => 'Faible'];

    public const GRAVITES = ['critique' => 'Critique', 'grave' => 'Grave', 'moyenne' => 'Moyenne', 'faible' => 'Faible'];

    public const AUDIENCES = ['all' => 'Tous les étudiants', 'cite' => 'Par cité', 'batiment' => 'Par bâtiment', 'chambre' => 'Par chambre', 'specific' => 'Sélection d’étudiants'];

    public const CANAUX = ['flux' => 'Espace étudiant', 'sms' => 'SMS', 'email' => 'E-mail'];

    private const TONS = ['critique' => 'danger', 'elevee' => 'warning', 'grave' => 'danger', 'moyenne' => 'warning', 'faible' => 'neutral'];

    public function disponible(string $onglet, ?User $user): bool
    {
        return isset(self::DROITS[$onglet]) && $user !== null && $user->hasPermission(self::DROITS[$onglet])
            && Schema::hasTable((new (self::MODELES[$onglet]))->getTable());
    }

    /** Catégories des ordres de travail, sans pictogramme. */
    public static function categories(): array
    {
        return array_map(fn ($nom) => trim(preg_replace('/^[^\p{L}]+/u', '', $nom)), OrdreTravail::CATEGORIES_INTERVENTIONS);
    }

    /**
     * Liste d'un onglet pour la page.
     *
     * @param  array  $entree  paramètres de la requête, pris en compte seulement si l'onglet est celui qui est ouvert
     * @param  array  $base  paramètres du rapport (période, cité) conservés dans les liens
     */
    public function props(string $onglet, array $entree, array $period, ?string $cite, User $user, array $base): array
    {
        // Deux listes partagent l’onglet Départs. Conserver les filtres et la page de l’autre liste.
        $edl = $onglet === 'etats-lieux';
        $tab = $edl ? 'departs' : $onglet;
        $entree = ($entree['onglet'] ?? null) === $tab ? $entree : [];
        $page = $edl ? 'edl_page' : 'page';
        $autres = [];
        if ($tab === 'departs') {
            $cles = $edl ? ['recherche', 'motif', 'situation', 'residence', 'page']
                : ['edl_recherche', 'edl_residence', 'edl_type_etat', 'edl_validation', 'edl_page'];
            $autres = array_filter(array_intersect_key($entree, array_flip($cles)), 'is_string');
        }
        if ($edl) {
            $entree = collect($entree)->filter(fn ($v, $cle) => str_starts_with($cle, 'edl_'))
                ->mapWithKeys(fn ($v, $cle) => [substr($cle, 4) => $v])->all();
        }
        ['requete' => $requete, 'filtres' => $filtres, 'choix' => $choix] = $this->preparer($onglet, $entree, $period, $cite);
        $colonnes = $this->colonnes($onglet, app(AdminAccess::class), $user);
        $parametres = array_filter($filtres, fn ($valeur) => $valeur !== '') + $base;
        $navigation = $base + $autres + ['onglet' => $tab];
        foreach ($filtres as $cle => $valeur) {
            if ($valeur !== '') {
                $navigation[($edl ? 'edl_' : '').$cle] = $valeur;
            }
        }
        $liste = $requete->paginate(10, ['*'], $page, max(1, (int) (is_scalar($entree['page'] ?? 1) ? $entree['page'] ?? 1 : 1)))
            ->withPath(route('admin.hebergement.reporting.module', ['module' => 'vie-cite']))->appends($navigation)
            ->through(fn (Model $ligne) => ['id' => (string) $ligne->getKey(), 'cellules' => array_map(fn ($colonne) => $colonne[2]($ligne), $colonnes)]);

        return [
            'titre' => self::TITRES[$onglet],
            'placeholder' => self::RECHERCHES[$onglet],
            'colonnes' => array_column($colonnes, 0),
            'liste' => $liste,
            'filtres' => $filtres,
            'choix' => $choix,
            'base' => $base + $autres,
            'exports' => ! $user->hasPermission('hebergement.reporting.export') ? null : collect(['excel', 'pdf'])->mapWithKeys(fn ($format) => [
                $format => route('admin.hebergement.reporting.vie-cite.export', ['onglet' => $onglet, 'format' => $format] + $parametres),
            ])->all(),
        ];
    }

    /** Toutes les lignes filtrées, en texte, pour l'Excel et le PDF. */
    public function export(string $onglet, array $entree, array $period, ?string $cite, User $user): array
    {
        ['requete' => $requete, 'filtres' => $filtres, 'choix' => $choix] = $this->preparer($onglet, $entree, $period, $cite);
        $colonnes = $this->colonnes($onglet, null, $user);
        $texte = fn ($cellule) => is_array($cellule)
            ? $cellule['texte'].(filled($cellule['sous'] ?? null) ? ' ('.$cellule['sous'].')' : '') : ($cellule ?? '—');
        $precisions = collect($choix)->filter(fn ($item) => $filtres[$item['cle']] !== '')
            ->map(fn ($item) => $item['label'].' : '.collect($item['options'])->firstWhere('id', $filtres[$item['cle']])['name']);
        if ($filtres['recherche'] !== '') {
            $precisions->push('Recherche « '.$filtres['recherche'].' »');
        }

        return [
            'titre' => self::TITRES[$onglet],
            'entetes' => array_column($colonnes, 0),
            'largeurs' => array_column($colonnes, 1),
            'lignes' => $requete->get()->map(fn (Model $ligne) => array_map(fn ($colonne) => $texte($colonne[2]($ligne)), $colonnes))->all(),
            'precisions' => $precisions->implode(' · '),
        ];
    }

    /** Situation d'une demande de sortie : l'approbation est portée par `decision`, le statut restant « en attente » jusqu'à la clôture. */
    public static function situationSortie(DepartureRequest $demande): string
    {
        return match (true) {
            $demande->statut === 'cloturee' => 'cloturee',
            in_array($demande->statut, ['annulee', 'refusee'], true) => 'refusee',
            $demande->decision !== 'approuvee' => 'a_traiter',
            (bool) $demande->date_sortie_prevue?->lt(today()) => 'en_retard',
            default => 'a_venir',
        };
    }

    /** Requête filtrée, filtres retenus (un choix inconnu est abandonné) et choix proposés (valeurs présentes seulement). */
    private function preparer(string $onglet, array $entree, array $period, ?string $cite): array
    {
        $lire = fn (string $cle) => is_string($entree[$cle] ?? null) ? trim($entree[$cle]) : '';
        $base = $this->base($onglet, $period, $cite);
        $requete = clone $base;
        $filtres = ['recherche' => mb_substr($lire('recherche'), 0, 50)];
        $choix = [];

        $colonneCite = $onglet === 'etats-lieux' ? 'id_cite' : 'cite_id';
        $cites = $onglet === 'departs'
            ? Chambre::query()->whereIn('id_chambre', (clone $base)->select('chambre_id'))->distinct()->pluck('cite_id')
            : (clone $base)->distinct()->pluck($colonneCite);
        $noms = Cite::query()->whereIn('id_cite', $cites)->orderBy('name')->pluck('name', 'id_cite');
        $filtres['residence'] = $noms->has($lire('residence')) ? $lire('residence') : '';
        if ($noms->count() > 1) {
            $choix[] = $this->choix('residence', 'Cité', 'Toutes les cités', $noms);
        }
        if ($filtres['residence'] !== '') {
            $onglet === 'departs'
                ? $requete->whereIn('chambre_id', Chambre::query()->where('cite_id', $filtres['residence'])->select('id_chambre'))
                : $requete->where($colonneCite, $filtres['residence']);
        }

        if ($onglet === 'etats-lieux') {
            // Ne pas charger les images de signature dans la liste ou dans les exports.
            $signature = "NULLIF(TRIM(signature_crou), '')";
            $requete->select(['etat_des_lieux_id', 'date_etat', 'id_etudiant', 'id_cite', 'id_chambre', 'type_etat'])
                ->selectRaw("CASE WHEN $signature IS NULL THEN 0 ELSE 1 END AS valide_crou");
            $options = collect(['valide' => 'Validé', 'attente' => 'En attente de signature']);
            $filtres['validation'] = $options->has($lire('validation')) ? $lire('validation') : '';
            $choix[] = $this->choix('validation', 'Validation administrative', 'Tous les statuts', $options);
            if ($filtres['validation'] !== '') {
                $requete->whereRaw("$signature IS ".($filtres['validation'] === 'valide' ? 'NOT NULL' : 'NULL'));
            }
        }

        if ($onglet === 'maintenance') {
            $origines = collect(['etudiant' => 'Étudiant', 'administration' => 'Administration']);
            $filtres['origine'] = $origines->has($lire('origine')) ? $lire('origine') : '';
            $choix[] = $this->choix('origine', 'Origine', 'Toutes les origines', $origines);
            if ($filtres['origine'] === 'etudiant') {
                $requete->whereNotNull('etudiant_id');
            } elseif ($filtres['origine'] === 'administration') {
                $requete->whereNull('etudiant_id');
            }
        }

        if ($onglet === 'departs') {
            $presentes = (clone $base)->get(['id_demande_sortie', 'statut', 'decision', 'date_sortie_prevue'])->map(fn ($demande) => self::situationSortie($demande))->unique();
            $situations = collect(self::SITUATIONS_SORTIE)->only($presentes->all());
            $filtres['situation'] = $situations->has($lire('situation')) ? $lire('situation') : '';
            $choix[] = $this->choix('situation', 'Situation', 'Toutes les situations', $situations);
            $this->filtrerSituation($requete, $filtres['situation']);
        }

        // Une valeur enregistrée tantôt par code, tantôt par libellé ne donne qu'un choix : l'identifiant est le libellé.
        foreach ($this->colonnesFiltrees($onglet) as $colonne => [$label, $tous, $libelles]) {
            $valeurs = (clone $base)->distinct()->pluck($colonne)->filter(fn ($valeur) => filled($valeur))
                ->mapWithKeys(fn ($valeur) => [(string) $valeur => $this->libelle($libelles, $valeur)]);
            $options = $valeurs->unique()->sort()->mapWithKeys(fn ($nom) => [$nom => $nom]);
            $filtres[$colonne] = $options->has($lire($colonne)) ? $lire($colonne) : '';
            $choix[] = $this->choix($colonne, $label, $tous, $options);
            if ($filtres[$colonne] !== '') {
                $requete->whereIn($colonne, $valeurs->filter(fn ($nom) => $nom === $filtres[$colonne])->keys()->map(fn ($valeur) => (string) $valeur)->all());
            }
        }

        foreach (preg_split('/\s+/u', $filtres['recherche'], -1, PREG_SPLIT_NO_EMPTY) ?: [] as $mot) {
            $this->rechercher($requete, $onglet, '%'.addcslashes($mot, '%_\\').'%');
        }

        return compact('requete', 'filtres', 'choix');
    }

    private function base(string $onglet, array $period, ?string $cite): Builder
    {
        return match ($onglet) {
            'etats-lieux' => EtatDesLieux::query()->whereBetween('date_etat', $period)
                ->whereIn('type_etat', ['entree', 'sortie'])
                ->when($cite, fn ($q) => $q->where('id_cite', $cite))
                ->with(['etudiant', 'chambre', 'cite'])->orderByDesc('date_etat')->orderBy('etat_des_lieux_id'),
            'maintenance' => OrdreTravail::query()->whereNull('deleted_at')->whereBetween('created_at', $period)
                ->when($cite, fn ($q) => $q->where('cite_id', $cite))
                ->with(['residence', 'chambre', 'equipement'])->orderByDesc('created_at')->orderBy('id_ordres_travail'),
            // Demandes de la période, et toutes celles dont la sortie approuvée reste à faire (en tête de liste).
            'departs' => DepartureRequest::query()
                ->where(fn ($q) => $q->whereBetween('date_demande', $period)->orWhere(fn ($reste) => $this->sortiesAFaire($reste)))
                ->when($cite, fn ($q) => $q->whereIn('chambre_id', Chambre::query()->where('cite_id', $cite)->select('id_chambre')))
                ->with(['etudiant', 'chambre.cite'])
                ->orderByRaw("CASE WHEN statut IN ('cloturee', 'annulee', 'refusee') THEN 1 ELSE 0 END")
                ->orderBy('date_sortie_prevue')->orderBy('id_demande_sortie'),
            'discipline' => DisciplinaryReport::query()->whereBetween('date_incident', $period)
                ->when($cite, fn ($q) => $q->where('cite_id', $cite))
                ->with(['etudiant', 'cite', 'chambre', 'sanction'])->orderByDesc('date_incident')->orderBy('id_rapport'),
        };
    }

    /** Sorties approuvées, ni clôturées ni annulées. */
    public function sortiesAFaire(Builder $requete): Builder
    {
        return $requete->where('decision', 'approuvee')->whereNotIn('statut', ['cloturee', 'annulee', 'refusee'])->whereNotNull('date_sortie_prevue');
    }

    private function filtrerSituation(Builder $requete, string $situation): void
    {
        $jour = today()->toDateString();
        match ($situation) {
            'cloturee' => $requete->where('statut', 'cloturee'),
            'refusee' => $requete->whereIn('statut', ['annulee', 'refusee']),
            'a_traiter' => $requete->whereNotIn('statut', ['cloturee', 'annulee', 'refusee'])
                ->where(fn ($q) => $q->whereNull('decision')->orWhere('decision', '!=', 'approuvee')),
            'en_retard' => $this->sortiesAFaire($requete)->whereDate('date_sortie_prevue', '<', $jour),
            'a_venir' => $requete->where('decision', 'approuvee')->whereNotIn('statut', ['cloturee', 'annulee', 'refusee'])
                ->where(fn ($q) => $q->whereNull('date_sortie_prevue')->orWhereDate('date_sortie_prevue', '>=', $jour)),
            default => null,
        };
    }

    /** Colonne => [libellé, choix « tous », libellés des valeurs]. */
    private function colonnesFiltrees(string $onglet): array
    {
        return match ($onglet) {
            'maintenance' => [
                'statut' => ['Statut', 'Tous les statuts', HousingReportingService::STATUTS_OT],
                'priorite' => ['Priorité', 'Toutes les priorités', self::PRIORITES],
                'categorie' => ['Catégorie', 'Toutes les catégories', self::categories()],
                'type_intervention' => ['Type d’intervention', 'Tous les types', HousingReportingService::TYPES_OT],
            ],
            'etats-lieux' => ['type_etat' => ['Type d’état des lieux', 'Entrées et sorties', ['entree' => 'Entrée', 'sortie' => 'Sortie']]],
            'departs' => ['motif' => ['Motif', 'Tous les motifs', MotifCloture::CODES]],
            'discipline' => [
                'statut' => ['Statut', 'Tous les statuts', HousingReportingService::STATUTS_RAPPORT],
                'gravite' => ['Gravité', 'Toutes les gravités', self::GRAVITES],
                'nature' => ['Type d’incident', 'Tous les types', EtudiantIncidents::NATURES],
            ],
        };
    }

    private function rechercher(Builder $requete, string $onglet, string $motif): void
    {
        $chambre = fn ($q) => $q->where('numero_chambre', 'LIKE', $motif);
        $etudiant = fn ($q) => $q->where(fn ($e) => $e->where('name', 'LIKE', $motif)->orWhere('matricule', 'LIKE', $motif));
        $requete->where(fn ($q) => match ($onglet) {
            'maintenance' => $q->where('numero_ot', 'LIKE', $motif)->orWhere('titre', 'LIKE', $motif)->orWhereHas('chambre', $chambre)
                ->orWhereHas('equipement', fn ($e) => $e->where('name', 'LIKE', $motif)),
            'departs', 'etats-lieux' => $q->whereHas('etudiant', $etudiant)->orWhereHas('chambre', $chambre),
            'discipline' => $q->where('numero_rapport', 'LIKE', $motif)->orWhereHas('etudiant', $etudiant)->orWhereHas('chambre', $chambre),
        });
    }

    /**
     * Colonnes : [en-tête, largeur en % dans le PDF, cellule]. `$acces` null (exports) : aucun lien.
     */
    private function colonnes(string $onglet, ?AdminAccess $acces, User $user): array
    {
        $lien = function (string $route, $id) use ($acces, $user) {
            static $droits = [];
            if ($acces === null || blank($id)) {
                return null;
            }

            return ($droits[$route] ??= $acces->allows($user, $route)) ? route($route, (string) $id) : null;
        };
        $resident = fn ($ligne) => ['texte' => $ligne->etudiant?->name ?: '—', 'sous' => $ligne->etudiant?->matricule,
            'lien' => $ligne->etudiant ? $lien('admin.hebergement.campagnes_admission.show', $ligne->etudiant->getKey()) : null];
        $logement = fn ($chambre, $cite) => ['texte' => $chambre?->numero_chambre ? 'Chambre '.$chambre->numero_chambre : ($cite?->name ?? '—'),
            'sous' => $chambre?->numero_chambre ? $cite?->name : null];
        $statut = fn (array $libelles, array $tons, ?string $valeur) => filled($valeur)
            ? ['texte' => $this->libelle($libelles, $valeur), 'ton' => $tons[$valeur] ?? 'neutral'] : null;

        return match ($onglet) {
            'maintenance' => [
                ['Créé le', 8, fn ($ot) => $ot->created_at?->format('d/m/Y')],
                ['Ordre de travail', 17, fn ($ot) => ['texte' => $ot->titre ?: $ot->numero_ot, 'sous' => $ot->titre ? $ot->numero_ot : null,
                    'lien' => $lien('admin.hebergement.maintenance.show', $ot->getKey())]],
                ['Origine', 10, fn ($ot) => $ot->etudiant_id === null ? 'Administration' : 'Étudiant'],
                ['Logement', 11, fn ($ot) => $logement($ot->chambre, $ot->residence)],
                ['Équipement', 12, fn ($ot) => $ot->equipement?->name],
                ['Catégorie', 11, fn ($ot) => ['texte' => filled($ot->categorie) ? $this->libelle(self::categories(), $ot->categorie) : '—',
                    'sous' => filled($ot->type_intervention) ? $this->libelle(HousingReportingService::TYPES_OT, $ot->type_intervention) : null]],
                ['Priorité', 8, fn ($ot) => $statut(self::PRIORITES, self::TONS, $ot->priorite)],
                ['Statut', 11, fn ($ot) => $statut(HousingReportingService::STATUTS_OT, ['en_attente' => 'warning', 'en_cours' => 'info', 'en_attente_pieces' => 'warning', 'termine' => 'success'], $ot->statut)],
                ['Coût (F CFA)', 8, fn ($ot) => $ot->cout_reel === null ? null : (float) $ot->cout_reel],
            ],
            'etats-lieux' => [
                ['Date du constat', 15, fn ($edl) => $edl->date_etat?->format('d/m/Y')],
                ['Étudiant', 25, $resident],
                ['Logement', 20, fn ($edl) => $logement($edl->chambre, $edl->cite)],
                ['Type', 12, fn ($edl) => $edl->type_etat === 'entree' ? 'Entrée' : 'Sortie'],
                ['Validation administrative', 24, fn ($edl) => $edl->valide_crou
                    ? ['texte' => 'Validé', 'ton' => 'success']
                    : ['texte' => 'En attente de signature', 'ton' => 'warning']],
            ],
            'departs' => [
                ['Demande du', 10, fn ($sortie) => $sortie->date_demande?->format('d/m/Y')],
                ['Résident', 24, $resident],
                ['Logement', 17, fn ($sortie) => $logement($sortie->chambre, $sortie->chambre?->cite)],
                ['Motif', 18, fn ($sortie) => ['texte' => filled($sortie->motif) ? $this->libelle(MotifCloture::CODES, $sortie->motif) : '—', 'sous' => $sortie->sanction_id ? 'Sortie disciplinaire' : null]],
                ['Sortie prévue', 11, fn ($sortie) => $sortie->date_sortie_prevue?->format('d/m/Y')],
                ['Situation', 16, fn ($sortie) => $statut(self::SITUATIONS_SORTIE, self::TONS_SORTIE, self::situationSortie($sortie))],
            ],
            'discipline' => [
                ['Date', 8, fn ($rapport) => $rapport->date_incident?->format('d/m/Y')],
                ['Incident', 22, fn ($rapport) => ['texte' => filled($rapport->nature) ? $this->libelle(EtudiantIncidents::NATURES, $rapport->nature) : '—',
                    'sous' => $rapport->numero_rapport.($rapport->confidentiel ? ' · Confidentiel' : '')]],
                ['Résident', 20, $resident],
                ['Logement', 15, fn ($rapport) => $logement($rapport->chambre, $rapport->cite)],
                ['Gravité', 9, fn ($rapport) => $statut(self::GRAVITES, self::TONS, $rapport->gravite)],
                ['Statut', 11, fn ($rapport) => $statut(HousingReportingService::STATUTS_RAPPORT, ['transmis' => 'warning', 'en_cours' => 'info', 'retourne' => 'warning', 'decision_prise' => 'success'], $rapport->statut)],
                ['Sanction', 11, fn ($rapport) => $rapport->sanction ? app(CatalogueSanctions::class)->libelle($rapport->sanction->type)
                    : (in_array($rapport->statut, ['decision_prise', 'cloture'], true) ? 'Aucune sanction' : null)],
            ],
        };
    }

    private function libelle(array $libelles, string $valeur): string
    {
        return $libelles[$valeur] ?? ucfirst(str_replace('_', ' ', $valeur));
    }

    private function choix(string $cle, string $label, string $tous, Collection $options): array
    {
        return compact('cle', 'label', 'tous') + ['options' => $options->map(fn ($nom, $id) => ['id' => (string) $id, 'name' => (string) $nom])->values()->all()];
    }
}
