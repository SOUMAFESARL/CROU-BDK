<?php

namespace App\Services;

use App\Http\Controllers\admin\immobilier\vie_residentielle\RemboursementCautionController;
use App\Models\Batiment;
use App\Models\Chambre;
use App\Models\Cite;
use App\Models\RemboursementCaution;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Onglet « Détail des remboursements » du rapport « Loyers et paiements » (modèle : « Détail des paiements ») : dossiers
 * de remboursement de caution de la campagne affichée (campagne de l'affectation quittée, `demandeSortie.assignation`),
 * ou de toutes les campagnes, à toutes les étapes du circuit. Lecture seule : les dossiers se traitent sur la page
 * Paiements › « Remboursement de caution » (étapes regroupées comme son onglet « Demandes des étudiants »).
 */
class RemboursementReportingService
{
    /**
     * Préfixe des paramètres de la liste dans l'URL (`rb_recherche`, `rb_residence`…) : la liste des paiements, sur la
     * même page, utilise les mêmes noms sans préfixe.
     */
    public const PREFIXE = 'rb_';

    /** Le rapport n'affiche l'onglet que si la table existe et que l'agent peut consulter les remboursements. */
    public function disponible(?\App\Models\User $user): bool
    {
        return Schema::hasTable((new RemboursementCaution)->getTable())
            && $user !== null && $user->hasPermission('hebergement.paiements.remboursements.view');
    }

    /**
     * Filtres lus dans la requête et leurs choix : seules les cités des dossiers de la campagne sont proposées ; le
     * bâtiment ne se choisit qu'avec la cité (ou d'emblée avec une seule cité). Un choix absent ou inconnu est abandonné.
     */
    public function filtresEtOptions(array $entree, string $campagne): array
    {
        $texte = fn (string $cle) => is_string($entree[self::PREFIXE.$cle] ?? null) ? trim($entree[self::PREFIXE.$cle]) : '';
        $liste = fn ($valeurs) => collect($valeurs)->map(fn ($label, $id) => ['id' => (string) $id, 'name' => (string) $label])->values();
        // Chambres quittées par les dossiers de la campagne.
        $chambres = DB::table('departure_requests')->select('chambre_id')
            ->whereIn('id_demande_sortie', $this->base($campagne)->select('demande_sortie_id'));

        $cites = Cite::query()->whereIn('id_cite', Chambre::query()->select('cite_id')->whereIn('id_chambre', $chambres))->orderBy('name')->pluck('name', 'id_cite');
        $filtres = ['recherche' => mb_substr($texte('recherche'), 0, 50)];
        $filtres['residence'] = $cites->has($texte('residence')) ? $texte('residence') : '';
        $citeBatiments = $filtres['residence'] !== '' ? $filtres['residence'] : ($cites->count() === 1 ? (string) $cites->keys()->first() : null);
        $batiments = $citeBatiments !== null && Schema::hasTable((new Batiment)->getTable())
            ? Batiment::query()->where('cite_id', $citeBatiments)
                ->whereIn('id_batiment', Chambre::query()->select('batiment_id')->whereIn('id_chambre', $chambres))
                ->orderBy('name')->pluck('name', 'id_batiment')
            : collect();
        $filtres['batiment'] = $batiments->has($texte('batiment')) ? $texte('batiment') : '';

        // Étapes regroupées comme sur la page des remboursements ; seules celles des dossiers de la campagne.
        $presents = $this->base($campagne)->distinct()->pluck('statut')->map(fn ($statut) => (string) $statut)->all();
        $etapes = collect(RemboursementCautionController::GROUPES)
            ->filter(fn (array $groupe) => array_intersect($groupe['statuts'], $presents) !== [])
            ->map(fn (array $groupe) => $groupe['label']);
        $filtres['etape'] = $etapes->has($texte('etape')) ? $texte('etape') : '';

        $options = ['cites' => $liste($cites), 'batiments' => $liste($batiments), 'etapes' => $liste($etapes)];

        return compact('filtres', 'options');
    }

    /** Dossiers filtrés, les plus récents d'abord (versement, sinon demande, sinon création). */
    public function requete(string $campagne, array $filtres): Builder
    {
        $mots = preg_split('/\s+/u', (string) ($filtres['recherche'] ?? ''), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $groupe = RemboursementCautionController::GROUPES[$filtres['etape'] ?? ''] ?? null;

        return $this->base($campagne)
            ->when($filtres['residence'] ?? '', fn ($q, $cite) => $q->whereHas('demandeSortie.chambre', fn ($c) => $c->where('cite_id', $cite)))
            ->when($filtres['batiment'] ?? '', fn ($q, $batiment) => $q->whereHas('demandeSortie.chambre', fn ($c) => $c->where('batiment_id', $batiment)))
            ->when($groupe, fn ($q) => $q->whereIn('statut', $groupe['statuts']))
            // Chaque mot saisi : dans la référence du dossier ou du versement, ou dans le nom, le matricule ou le téléphone.
            ->when($mots !== [], fn ($q) => $q->where(function ($recherche) use ($mots) {
                foreach ($mots as $mot) {
                    $recherche->where(fn ($champ) => $champ->where('reference', 'LIKE', "%{$mot}%")
                        ->orWhere('reference_versement', 'LIKE', "%{$mot}%")
                        ->orWhereHas('etudiant', fn ($etudiant) => $etudiant->where(fn ($e) => $e->where('name', 'LIKE', "%{$mot}%")
                            ->orWhere('matricule', 'LIKE', "%{$mot}%")->orWhere('telephone1', 'LIKE', "%{$mot}%"))));
                }
            }))
            ->orderByRaw('COALESCE(date_versement, date_demande, created_at) DESC')->orderByDesc('created_at');
    }

    /** Filtres choisis sous leur nom d'URL (préfixés), pour les liens de pagination et d'export. */
    public function parametres(array $filtres): array
    {
        return collect(array_filter($filtres))->mapWithKeys(fn ($valeur, $cle) => [self::PREFIXE.$cle => $valeur])->all();
    }

    /** Page de la liste (10 dossiers) ; les liens de pagination gardent les filtres et rouvrent l'onglet. */
    public function liste(string $campagne, array $filtres): LengthAwarePaginator
    {
        $parametres = $this->parametres($filtres) + ['campagne' => $campagne, 'onglet' => 'remboursements'];
        $fiche = $this->ficheAccessible();

        return $this->requete($campagne, $filtres)->with($this->relations())->paginate(10, ['*'], self::PREFIXE.'page')->appends($parametres)
            ->through(fn (RemboursementCaution $dossier) => $this->affichage($dossier, $fiche));
    }

    /** Colonnes des exports : celles du tableau. */
    public function export(string $campagne, array $filtres): array
    {
        return [
            'entetes' => ['Date de sortie', 'Référence', 'Résident', 'Matricule', 'Cité', 'Logement quitté', 'Caution (F CFA)', 'Retenues (F CFA)',
                'À rembourser (F CFA)', 'Versé (F CFA)', 'Date du versement', 'Étape'],
            'lignes' => $this->requete($campagne, $filtres)->with($this->relations())->get()->map(function (RemboursementCaution $dossier) {
                $ligne = $this->affichage($dossier, false);

                return [$ligne['date_sortie'], $ligne['reference'], $ligne['resident'], $ligne['matricule'], $ligne['cite'], $ligne['logement'],
                    $ligne['caution'], $ligne['retenues'], $ligne['a_rembourser'], $ligne['verse'], $ligne['date_versement'], $ligne['etape_label']];
            })->all(),
        ];
    }

    /**
     * Cautions remboursées de la campagne (dossiers « Remboursé ») : montant versé et nombre de dossiers ; null sans la
     * table des remboursements. Carte « Cautions remboursées » de la vue générale.
     *
     * @return array{montant: float, nombre: int}|null
     */
    public function rembourses(string $campagne): ?array
    {
        if (! Schema::hasTable((new RemboursementCaution)->getTable())) {
            return null;
        }
        $verses = $this->base($campagne)->where('statut', RemboursementCaution::VERSE);

        return ['montant' => round((float) (clone $verses)->sum('montant_verse'), 2), 'nombre' => $verses->count()];
    }

    /** Dossiers de la campagne de l'affectation quittée, ou de toutes les campagnes. */
    private function base(string $campagne): Builder
    {
        return RemboursementCaution::query()->when(
            $campagne !== HousingReportingService::TOUTES_CAMPAGNES,
            fn ($q) => $q->whereHas('demandeSortie.assignation', fn ($a) => $a->where('campagne_id', $campagne)),
        );
    }

    private function relations(): array
    {
        return ['etudiant', 'decompte', 'demandeSortie.chambre.cite', 'demandeSortie.chambre.batiment'];
    }

    /** Ligne envoyée à la page : libellés prêts à afficher, dates au format français, montants null tant qu'ils sont inconnus. */
    private function affichage(RemboursementCaution $dossier, bool $fiche): array
    {
        $chambre = $dossier->demandeSortie?->chambre;
        $decompte = $dossier->decompte;
        $etape = $this->etape($dossier);

        return [
            'id' => (string) $dossier->getKey(),
            'reference' => (string) $dossier->reference,
            'date_sortie' => $dossier->demandeSortie?->date_sortie_prevue?->format('d/m/Y') ?? '—',
            'resident' => $dossier->etudiant?->name ?: '—',
            'matricule' => $dossier->etudiant?->matricule ?: '—',
            'cite' => $chambre?->cite?->name ?? '—',
            'batiment' => $chambre?->batiment?->name ?? '—',
            'chambre' => $chambre?->numero_chambre ?: null,
            'logement' => $chambre?->numero_chambre ? 'Chambre '.$chambre->numero_chambre : '—',
            // Montants du décompte de sortie (inconnus tant que l'état des lieux n'est pas fait).
            'caution' => $decompte ? (float) $decompte->caution_disponible : null,
            'retenues' => $decompte ? (float) $decompte->total_retenues : null,
            'a_rembourser' => $dossier->montantDu(),
            'verse' => $dossier->montant_verse !== null ? (float) $dossier->montant_verse : null,
            'date_versement' => $dossier->date_versement?->format('d/m/Y') ?? '—',
            'etape' => $etape['code'],
            'etape_label' => $etape['label'],
            'precision' => $etape['precision'],
            'lien' => $fiche && $dossier->etudiant_id ? route('admin.hebergement.campagnes_admission.show', (string) $dossier->etudiant_id) : null,
        ];
    }

    /** Étape regroupée (`RemboursementCautionController::GROUPES`), avec le statut précis quand le groupe en réunit plusieurs. */
    private function etape(RemboursementCaution $dossier): array
    {
        foreach (RemboursementCautionController::GROUPES as $code => $groupe) {
            if (in_array($dossier->statut, $groupe['statuts'], true)) {
                return ['code' => $code, 'label' => $groupe['label'], 'precision' => count($groupe['statuts']) > 1 ? $dossier->statut_label : null];
            }
        }

        return ['code' => (string) $dossier->statut, 'label' => $dossier->statut_label, 'precision' => null];
    }

    /** L'agent peut-il ouvrir le dossier d'un étudiant ? */
    private function ficheAccessible(): bool
    {
        $user = auth('admin')->user();

        return $user !== null && app(AdminAccess::class)->allows($user, 'admin.hebergement.campagnes_admission.show');
    }
}
