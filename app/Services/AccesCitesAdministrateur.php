<?php

namespace App\Services;

use App\Models\Cite;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as Query;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AccesCitesAdministrateur
{
    /** Clé de session de la cité choisie dans la barre du haut : ['user' => id_user, 'cite' => id_cite]. */
    public const SESSION = 'admin_cite_active';

    /**
     * Cités dont les données sont affichées ([] = aucune restriction) : la cité choisie
     * dans la barre du haut, sinon toutes les cités autorisées de l'utilisateur.
     */
    public function cites(): array
    {
        $autorisees = $this->citesAutorisees();
        $active = $this->citeActive($autorisees);

        return $active !== null ? [$active] : $autorisees;
    }

    /** Cités autorisées par le compte ([] = toutes), sans tenir compte du choix de la barre du haut. */
    public function citesAutorisees(): array
    {
        if (!$this->routeConcernee()) {
            return [];
        }

        $user = request()->user('admin');

        return $user instanceof User ? ($user->accesCitesConfigure() ?? []) : [];
    }

    /** Cité choisie dans la barre du haut, si elle fait toujours partie des cités autorisées (null = toutes). */
    public function citeActive(?array $autorisees = null): ?string
    {
        $request = request();
        if (!$this->routeConcernee() || !$request->hasSession() || !($user = $request->user('admin')) instanceof User) {
            return null;
        }

        $choix = $request->session()->get(self::SESSION);
        if (!is_array($choix) || ($choix['user'] ?? null) !== $user->getKey() || !is_string($choix['cite'] ?? null)) {
            return null;
        }

        $autorisees ??= $this->citesAutorisees();

        return $autorisees === [] || in_array($choix['cite'], $autorisees, true) ? $choix['cite'] : null;
    }

    /** Enregistre la cité affichée (null = toutes les cités de l'utilisateur). */
    public function choisirCite(User $user, ?string $cite): void
    {
        $cite === null
            ? request()->session()->forget(self::SESSION)
            : request()->session()->put(self::SESSION, ['user' => $user->getKey(), 'cite' => $cite]);
    }

    /**
     * Sélecteur de cité de la barre du haut : proposé seulement à un utilisateur qui voit au moins deux cités.
     *
     * @return array{cites: list<array{id: string, nom: string}>, active: ?string, url: string}|null
     */
    public function selecteur(?User $user): ?array
    {
        if (!$user instanceof User) {
            return null;
        }

        $autorisees = $user->accesCitesConfigure() ?? [];
        $cites = Cite::withoutGlobalScope('acces_cites_administrateur')
            ->when($autorisees !== [], fn ($query) => $query->whereIn('id_cite', $autorisees))
            ->orderBy('name')
            ->get(['id_cite', 'name']);

        if ($cites->count() < 2) {
            return null;
        }

        $active = $this->citeActive();
        if ($active !== null && !$cites->contains('id_cite', $active)) {
            // Cité supprimée depuis le choix : retour à toutes les cités.
            $this->choisirCite($user, null);
            $active = null;
        }

        return [
            'cites' => $cites->map(fn (Cite $cite) => ['id' => (string) $cite->id_cite, 'nom' => (string) $cite->name])->values()->all(),
            'active' => $active,
            'url' => route('admin.cite-active.update'),
        ];
    }

    private function routeConcernee(): bool
    {
        return request()->routeIs('admin.*', 'security.disciplinary-reports.*');
    }

    public function verifierModification(Request $request): void
    {
        // Contrôle de sécurité sur les cités autorisées du compte (pas sur la cité affichée).
        if ($request->isMethodSafe() || !($cites = $this->citesAutorisees())) {
            return;
        }

        if ($request->routeIs('admin.hebergement.parc-immobilier.destroy') && $request->route('type') === 'campus') {
            abort(403, 'La suppression d’un campus requiert un accès global.');
        }

        $references = [
            ['cite', 'id_cite', ['cite_id', 'id_cite', 'cite_origine_id', 'cite_destination_id']],
            ['batiment', 'id_batiment', ['batiment_id', 'id_batiment']],
            ['chambre', 'id_chambre', ['chambre_id', 'id_chambre', 'chambre_origine_id', 'chambre_tiers_id', 'chambre_destination_id']],
            ['assignation_chambres', 'id_assignation', ['assignation_id', 'id_assignation', 'assignment_id']],
            ['paiements', 'id_paiement', ['paiement_id', 'id_paiement']],
            ['demande', 'id_demande', ['demande_id', 'id_demande']],
            ['etudiants', 'id_etudiant', ['etudiant_id', 'id_etudiant', 'student_id', 'resident_id']],
        ];
        $champs = [];
        array_walk_recursive($request->all(), function ($valeur, $cle) use (&$champs) {
            if (is_string($valeur) && $valeur !== '') {
                $champs[$cle][] = $valeur;
            }
        });

        foreach ($references as [$table, $cle, $noms]) {
            $ids = array_unique(array_merge(...array_map(fn ($nom) => $champs[$nom] ?? [], $noms)));
            if ($ids !== []) {
                abort_unless($this->requete($table, $cites)->whereIn($cle, $ids)->count() === count($ids), 403,
                    'Une des données sélectionnées se trouve hors de vos cités.');
            }
        }
    }

    public function filtrer(Builder $query, array $cites): void
    {
        $table = $query->getModel()->getTable();
        $this->restreindre($query, $table, $table, $cites);
    }

    public function table(string $table, ?string $alias = null): Query
    {
        $query = DB::table($alias === null ? $table : $table.' as '.$alias);
        if ($cites = $this->cites()) {
            $this->restreindre($query, $table, $alias ?? $table, $cites);
        }

        return $query;
    }

    public function requete(string $table, array $cites): Query
    {
        $query = DB::table($table);
        $this->restreindre($query, $table, $table, $cites);

        return $query;
    }

    private function restreindre(Builder|Query $query, string $table, string $alias, array $cites): void
    {
        $parParent = fn (string $colonne, string $parent, string $cle) => $query->whereIn(
            $alias.'.'.$colonne,
            $this->requete($parent, $cites)->select($parent.'.'.$cle)
        );
        $parCiteOuChambre = fn (string $cite = 'cite_id', string $chambre = 'chambre_id') => $query
            ->where(fn ($q) => $q->whereNull($alias.'.'.$cite)->orWhereIn($alias.'.'.$cite, $cites))
            ->where(fn ($q) => $q->whereNull($alias.'.'.$chambre)
                ->orWhereIn($alias.'.'.$chambre, $this->requete('chambre', $cites)->select('id_chambre')))
            ->where(fn ($q) => $q->whereNotNull($alias.'.'.$cite)->orWhereNotNull($alias.'.'.$chambre));

        match ($table) {
            'cite' => $query->whereIn($alias.'.id_cite', $cites),
            'batiment', 'chambre', 'maintenanciers', 'residence_campagne' => $query->whereIn($alias.'.cite_id', $cites),
            'equipement_affectations', 'cautions', 'paiements', 'loyers', 'ordres_travail', 'sanctions', 'disciplinary_reports' => $parCiteOuChambre(),
            'etat_des_lieux' => $parCiteOuChambre('id_cite', 'id_chambre'),
            'campus' => $query->whereIn($alias.'.id_campus', $this->requete('cite', $cites)->select('campus_id')),
            'aile_batiment' => $parParent('batiment_id', 'batiment', 'id_batiment'),
            'niveau_aile_batiment' => $parParent('code_aile', 'aile_batiment', 'code_aile'),
            'assignation_chambres', 'departure_requests', 'departure_settlements', 'absences_etudiants', 'lits' => $parParent('chambre_id', 'chambre', 'id_chambre'),
            'etudiants' => $query->where(fn ($q) => $q
                ->whereIn($alias.'.id_etudiant', $this->requete('assignation_chambres', $cites)->select('etudiant_id'))
                ->orWhereIn($alias.'.id_etudiant', $this->requete('demande', $cites)->select('etudiant_id'))),
            'campagne' => $this->campagnesExclusives($query, $alias.'.id_campagne', $cites),
            'demande' => $query->where(fn ($q) => $q
                ->whereIn($alias.'.assignation_id', $this->requete('assignation_chambres', $cites)->select('id_assignation'))
                ->orWhere(fn ($q) => $this->campagnesExclusives($q->whereNull($alias.'.assignation_id'), $alias.'.campagne_id', $cites))),
            'resultats_admission', 'reclamations', 'admission_derogations', 'dossier_transitions' => $parParent('demande_id', 'demande', 'id_demande'),
            'document_etudiant' => $query->where(fn ($q) => $q
                ->whereIn($alias.'.demande_id', $this->requete('demande', $cites)->select('id_demande'))
                ->orWhere(fn ($q) => $q->whereNull($alias.'.demande_id')
                    ->whereIn($alias.'.etudiant_id', $this->requete('etudiants', $cites)->select('id_etudiant')))),
            'campagne_regles', 'campaign_scorings', 'reclamation_periodes' => $parParent('campagne_id', 'campagne', 'id_campagne'),
            'document_campagne' => $parParent('id_campagne', 'campagne', 'id_campagne'),
            'housing_entry_appointments', 'housing_entry_messages', 'student_contract_approvals'
                => $parParent('assignment_id', 'assignation_chambres', 'id_assignation'),
            'annonces' => $this->filtrerAnnonces($query, $alias, $cites),
            'paiement_repartitions', 'online_payments' => $parParent('paiement_id', 'paiements', 'id_paiement'),
            'echeanciers' => $parParent('contrat_id', 'assignation_chambres', 'id_assignation'),
            'echeances' => $parParent('echeancier_id', 'echeanciers', 'id_echeancier'),
            'remboursements_caution' => $parParent('demande_sortie_id', 'departure_requests', 'id_demande_sortie'),
            'interventions' => $parParent('id_ordres_travail', 'ordres_travail', 'id_ordres_travail'),
            'edl_piece' => $parParent('id_etat_des_lieux', 'etat_des_lieux', 'etat_des_lieux_id'),
            'edl_element', 'edl_image' => $parParent('id_edl_piece', 'edl_piece', 'edl_piece_id'),
            'disciplinary_report_histories' => $parParent('rapport_id', 'disciplinary_reports', 'id_rapport'),
            'sanction_histories' => $parParent('sanction_id', 'sanctions', 'id_sanction'),
            'reaffectations' => $query->whereIn($alias.'.cite_origine_id', $cites)
                ->where(fn ($q) => $q->whereNull($alias.'.cite_destination_id')->orWhereIn($alias.'.cite_destination_id', $cites))
                ->where(fn ($q) => $q->whereNull($alias.'.chambre_tiers_id')
                    ->orWhereIn($alias.'.chambre_tiers_id', $this->requete('chambre', $cites)->select('id_chambre'))),
            'reaffectation_etapes' => $parParent('reaffectation_id', 'reaffectations', 'id_reaffectation'),
            default => $query->whereRaw('1 = 0'),
        };
    }

    private function filtrerAnnonces(Builder|Query $query, string $alias, array $cites): void
    {
        $audiences = [
            'cite' => ['cites', $cites],
            'batiment' => ['batiments', $this->requete('batiment', $cites)->pluck('id_batiment')->all()],
            'chambre' => ['chambres', $this->requete('chambre', $cites)->pluck('id_chambre')->all()],
            'specific' => ['etudiants', $this->requete('etudiants', $cites)->pluck('id_etudiant')->all()],
        ];

        $query->where(function ($q) use ($audiences, $alias) {
            foreach ($audiences as $audience => [$champ, $ids]) {
                if ($ids === []) {
                    continue;
                }
                $q->orWhere(fn ($q) => $q->where($alias.'.audience', $audience)
                    ->whereJsonLength($alias.'.audience_cible->'.$champ, '>', 0)
                    ->whereRaw("JSON_CONTAINS(?, JSON_EXTRACT($alias.audience_cible, ?))", [
                        json_encode(array_map('strval', $ids), JSON_THROW_ON_ERROR), '$.'.$champ,
                    ]));
            }
        });
    }

    private function campagnesExclusives(Builder|Query $query, string $colonne, array $cites): Builder|Query
    {
        return $query
            ->whereIn($colonne, $this->requete('residence_campagne', $cites)->select('campagne_id'))
            ->whereNotIn($colonne, DB::table('residence_campagne')->whereNotNull('campagne_id')
                ->where(fn ($q) => $q->whereNull('cite_id')->orWhereNotIn('cite_id', $cites))->select('campagne_id'));
    }
}
