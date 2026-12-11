<?php

namespace App\Http\Services;

use App\Models\AssignationChambre;
use App\Models\Chambre;
use App\Models\DepartureRequest;
use App\Models\Etudiant;
use App\Models\Loyer;
use App\Models\Reaffectation;
use App\Models\ReaffectationEtape;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Réaffectation d'un résident dans une nouvelle chambre et permutation de chambre entre deux résidents
 * (docs/notes/reaffectations.md).
 *
 * L'assignation du résident est conservée (contrat, loyers, caution et rendez-vous d'entrée y restent rattachés) :
 * seuls sa chambre et son lit changent, et son type devient « reaffectation ». La chambre de départ, la chambre
 * d'arrivée et chaque étape sont gardées dans `reaffectations` et `reaffectation_etapes`.
 */
class ReaffectationService
{
    public function __construct(private AttributionRules $regles, private LitService $lits) {}

    // -------------------------------------------------------------------------
    // Espace étudiant
    // -------------------------------------------------------------------------

    /**
     * Demande déposée par un résident. Une permutation attend ensuite l'accord du second étudiant,
     * retrouvé par son matricule ; une réaffectation part directement au service Accueil et Logements.
     *
     * @param  array{type: string, motif: string, details: string, matricule_tiers?: ?string}  $donnees
     */
    public function demander(Etudiant $etudiant, array $donnees): Reaffectation
    {
        return DB::transaction(function () use ($etudiant, $donnees) {
            $etudiant = Etudiant::whereKey($etudiant->getKey())->lockForUpdate()->firstOrFail();
            $assignation = $this->assignationActive($etudiant->getKey(), 'reaffectation',
                'Une chambre occupée est nécessaire pour demander une réaffectation ou une permutation.');
            $this->verifierDisponible($etudiant->getKey(), 'reaffectation', 'Vous');

            $tiers = null;
            $assignationTiers = null;
            if ($donnees['type'] === Reaffectation::PERMUTATION) {
                $tiers = $this->residentParMatricule((string) ($donnees['matricule_tiers'] ?? ''));
                if (! $tiers || $tiers->getKey() === $etudiant->getKey()) {
                    throw ValidationException::withMessages(['matricule_tiers' => $tiers
                        ? 'Indiquez le matricule de l’étudiant avec qui vous souhaitez permuter, pas le vôtre.'
                        : 'Aucun étudiant ne correspond à ce matricule.']);
                }
                $tiers = Etudiant::whereKey($tiers->getKey())->lockForUpdate()->firstOrFail();
                $assignationTiers = $this->assignationActive($tiers->getKey(), 'matricule_tiers', 'Cet étudiant n’occupe pas de chambre actuellement.');
                if ((string) $assignationTiers->chambre_id === (string) $assignation->chambre_id) {
                    throw ValidationException::withMessages(['matricule_tiers' => 'Cet étudiant occupe déjà votre chambre.']);
                }
                $this->verifierDisponible($tiers->getKey(), 'matricule_tiers', 'Cet étudiant');
                // Pré-contrôle des règles d'attribution, sans détailler la situation de l'autre étudiant.
                if ($this->erreursPermutation($etudiant, $assignation, $tiers, $assignationTiers)) {
                    throw ValidationException::withMessages(['matricule_tiers' => 'Cette permutation ne respecte pas les règles d’attribution des chambres (sexe, accessibilité PMR, disponibilité ou discipline).']);
                }
            }

            $reaffectation = Reaffectation::create([
                'type' => $donnees['type'],
                'origine' => 'etudiant',
                'motif' => $donnees['motif'],
                'motif_precision' => $this->precision($donnees),
                'details' => trim((string) $donnees['details']),
                'prise_en_charge' => $donnees['prise_en_charge'] ?? 'immediate',
                'date_souhaitee' => ($donnees['prise_en_charge'] ?? null) === 'date' ? ($donnees['date_souhaitee'] ?? null) : null,
                'statut' => $tiers ? Reaffectation::ATTENTE_ACCORD : Reaffectation::EN_ATTENTE,
                ...$this->origine($assignation),
                ...($tiers ? $this->tiers($tiers, $assignationTiers) : []),
            ]);
            $this->etape($reaffectation, 'depot', $tiers ? 'Demande de permutation déposée' : 'Demande de réaffectation déposée', 'etudiant', $etudiant);

            return $reaffectation;
        });
    }

    /**
     * Réponse du second étudiant à une demande de permutation : l'accord la transmet au service Accueil et Logements,
     * le refus la clôt. Le service ne peut traiter une permutation qu'après cet accord.
     */
    public function repondre(Reaffectation $reaffectation, Etudiant $tiers, bool $accepte, ?string $commentaire = null): Reaffectation
    {
        return DB::transaction(function () use ($reaffectation, $tiers, $accepte, $commentaire) {
            $reaffectation = Reaffectation::whereKey($reaffectation->getKey())->lockForUpdate()->firstOrFail();
            if ($reaffectation->etudiant_tiers_id !== $tiers->getKey()) {
                abort(404);
            }
            if ($reaffectation->statut !== Reaffectation::ATTENTE_ACCORD) {
                throw ValidationException::withMessages(['decision' => 'Cette demande de permutation n’attend plus votre réponse.']);
            }
            $commentaire = filled($commentaire) ? trim($commentaire) : null;
            $reaffectation->update([
                'statut' => $accepte ? Reaffectation::EN_ATTENTE : Reaffectation::REFUS_TIERS,
                'reponse_tiers_at' => now(),
            ]);
            $this->etape($reaffectation, $reaffectation->statut, $accepte ? 'Permutation acceptée par l’autre étudiant' : 'Permutation refusée par l’autre étudiant',
                'tiers', $tiers, $commentaire);

            return $reaffectation;
        });
    }

    /** Annulation par le demandeur, tant que la demande n'est pas traitée. */
    public function annuler(Reaffectation $reaffectation, Etudiant $etudiant): Reaffectation
    {
        return DB::transaction(function () use ($reaffectation, $etudiant) {
            $reaffectation = Reaffectation::whereKey($reaffectation->getKey())->lockForUpdate()->firstOrFail();
            if ($reaffectation->etudiant_id !== $etudiant->getKey()) {
                abort(404);
            }
            if (! $reaffectation->estOuverte()) {
                throw ValidationException::withMessages(['reaffectation' => 'Cette demande est déjà traitée : elle ne peut plus être annulée.']);
            }
            $reaffectation->update(['statut' => Reaffectation::ANNULEE]);
            $this->etape($reaffectation, Reaffectation::ANNULEE, 'Demande annulée par l’étudiant', 'etudiant', $etudiant);

            return $reaffectation;
        });
    }

    // -------------------------------------------------------------------------
    // Service Accueil et Logements
    // -------------------------------------------------------------------------

    /**
     * Décision sur une demande d'étudiant : « valider » exécute la réaffectation (dans la chambre et le lit choisis)
     * ou la permutation ; « rejeter » exige un commentaire.
     *
     * @param  array{decision: string, commentaire?: ?string, chambre_id?: ?string, numero_lit?: ?int}  $donnees
     */
    public function traiter(Reaffectation $reaffectation, array $donnees, $admin): Reaffectation
    {
        return DB::transaction(function () use ($reaffectation, $donnees, $admin) {
            $reaffectation = Reaffectation::whereKey($reaffectation->getKey())->lockForUpdate()->firstOrFail();
            if ($reaffectation->statut !== Reaffectation::EN_ATTENTE) {
                throw ValidationException::withMessages(['decision' => $reaffectation->statut === Reaffectation::ATTENTE_ACCORD
                    ? 'L’autre étudiant n’a pas encore accepté la permutation.'
                    : 'Cette demande est déjà traitée.']);
            }
            $commentaire = filled($donnees['commentaire'] ?? null) ? trim((string) $donnees['commentaire']) : null;

            if ($donnees['decision'] === 'rejeter') {
                $reaffectation->update([
                    'statut' => Reaffectation::REJETEE, 'commentaire_decision' => $commentaire,
                    'traite_par' => $this->nomAdmin($admin), 'traite_at' => now(),
                ]);
                $this->etape($reaffectation, Reaffectation::REJETEE, 'Demande rejetée par le service', 'admin', $admin, $commentaire);

                return $reaffectation;
            }

            $this->etape($reaffectation, 'decision', 'Demande validée par le service', 'admin', $admin, $commentaire);

            return $this->executer($reaffectation, $donnees['chambre_id'] ?? null, $donnees['numero_lit'] ?? null, $admin, $commentaire);
        }, 3);
    }

    /**
     * Réaffectation ou permutation décidée directement par le service (conflit, raison de santé…), exécutée aussitôt.
     *
     * @param  array{type: string, motif: string, details?: ?string, etudiant_id: string, etudiant_tiers_id?: ?string, chambre_id?: ?string, numero_lit?: ?int}  $donnees
     */
    public function creerParAdmin(array $donnees, $admin): Reaffectation
    {
        return DB::transaction(function () use ($donnees, $admin) {
            $permutation = $donnees['type'] === Reaffectation::PERMUTATION;
            $ids = array_filter([$donnees['etudiant_id'], $permutation ? ($donnees['etudiant_tiers_id'] ?? null) : null]);
            if ($permutation && count(array_unique($ids)) < 2) {
                throw ValidationException::withMessages(['etudiant_tiers_id' => 'Choisissez un second résident, différent du premier.']);
            }
            $etudiants = $this->verrouillerEtudiants($ids);
            $etudiant = $etudiants[$donnees['etudiant_id']];
            $assignation = $this->assignationActive($etudiant->getKey(), 'etudiant_id', 'Ce résident n’occupe pas de chambre actuellement.');
            $this->verifierDisponible($etudiant->getKey(), 'etudiant_id', 'Ce résident', true);

            $tiers = null;
            $assignationTiers = null;
            if ($permutation) {
                $tiers = $etudiants[$donnees['etudiant_tiers_id']];
                $assignationTiers = $this->assignationActive($tiers->getKey(), 'etudiant_tiers_id', 'Ce résident n’occupe pas de chambre actuellement.');
                $this->verifierDisponible($tiers->getKey(), 'etudiant_tiers_id', 'Ce résident', true);
            }

            $reaffectation = Reaffectation::create([
                'type' => $donnees['type'],
                'origine' => 'admin',
                'motif' => $donnees['motif'],
                'motif_precision' => $this->precision($donnees),
                'details' => filled($donnees['details'] ?? null) ? trim((string) $donnees['details']) : null,
                'statut' => Reaffectation::EN_ATTENTE,
                ...$this->origine($assignation),
                ...($tiers ? $this->tiers($tiers, $assignationTiers) : []),
            ]);
            $this->etape($reaffectation, 'decision', $permutation ? 'Permutation décidée par le service' : 'Réaffectation décidée par le service', 'admin', $admin);

            return $this->executer($reaffectation, $donnees['chambre_id'] ?? null, $donnees['numero_lit'] ?? null, $admin);
        }, 3);
    }

    /** À appeler dans la transaction de la décision : déplace le ou les résidents, puis clôt la demande. */
    private function executer(Reaffectation $reaffectation, ?string $chambreId, ?int $numeroLit, $admin, ?string $commentaire = null): Reaffectation
    {
        $permutation = $reaffectation->type === Reaffectation::PERMUTATION;
        $etudiants = $this->verrouillerEtudiants(array_filter([$reaffectation->etudiant_id, $permutation ? $reaffectation->etudiant_tiers_id : null]));
        $etudiant = $etudiants[$reaffectation->etudiant_id] ?? throw ValidationException::withMessages(['decision' => 'Le résident n’existe plus.']);
        $assignation = $this->assignationActive($etudiant->getKey(), 'decision', 'Le résident n’occupe plus de chambre : la demande ne peut pas être exécutée.', true);
        $this->sansSortieEnCours($etudiant->getKey(), 'decision', $etudiant->name ?: 'Le résident');

        if ($permutation) {
            $tiers = $etudiants[$reaffectation->etudiant_tiers_id] ?? throw ValidationException::withMessages(['decision' => 'Le second résident n’existe plus.']);
            $assignationTiers = $this->assignationActive($tiers->getKey(), 'decision', 'Le second résident n’occupe plus de chambre : la permutation ne peut pas être exécutée.', true);
            $this->sansSortieEnCours($tiers->getKey(), 'decision', $tiers->name ?: 'Le second résident');
            if ((string) $assignation->chambre_id === (string) $assignationTiers->chambre_id) {
                throw ValidationException::withMessages(['decision' => 'Les deux résidents occupent déjà la même chambre.']);
            }
            [$chambreA, $chambreB] = $this->verrouillerChambres($assignation->chambre_id, $assignationTiers->chambre_id);
            $assignation->setRelation('chambre', $chambreA);
            $assignationTiers->setRelation('chambre', $chambreB);
            if ($erreurs = $this->erreursPermutation($etudiant, $assignation, $tiers, $assignationTiers)) {
                throw ValidationException::withMessages(['decision' => $erreurs]);
            }
            $litA = $assignation->lit_id;
            $litB = $assignationTiers->lit_id;
            $this->deplacer($assignation, $chambreB, $litB, $reaffectation);
            $this->deplacer($assignationTiers, $chambreA, $litA, $reaffectation);
            $chambreA->actualiserOccupation();
            $chambreB->actualiserOccupation();
            $destination = ['chambre_destination_id' => $chambreB->getKey(), 'lit_destination_id' => $litB, 'cite_destination_id' => $chambreB->cite_id];
        } else {
            if (blank($chambreId)) {
                throw ValidationException::withMessages(['chambre_id' => 'Choisissez la nouvelle chambre.']);
            }
            if ((string) $chambreId === (string) $assignation->chambre_id) {
                throw ValidationException::withMessages(['chambre_id' => 'Choisissez une chambre différente de la chambre actuelle.']);
            }
            [$depart, $arrivee] = $this->verrouillerChambres($assignation->chambre_id, $chambreId);
            $this->regles->verifier($etudiant, $arrivee);
            $lit = $this->lits->choisir($arrivee, $numeroLit);
            $this->deplacer($assignation, $arrivee, $lit->getKey(), $reaffectation);
            $depart->actualiserOccupation();
            $arrivee->actualiserOccupation();
            $destination = ['chambre_destination_id' => $arrivee->getKey(), 'lit_destination_id' => $lit->getKey(), 'cite_destination_id' => $arrivee->cite_id];
        }

        $reaffectation->update($destination + [
            'statut' => Reaffectation::VALIDEE,
            'commentaire_decision' => $commentaire ?? $reaffectation->commentaire_decision,
            'traite_par' => $this->nomAdmin($admin),
            'traite_at' => now(),
            'execute_at' => now(),
        ]);
        $this->etape($reaffectation, Reaffectation::VALIDEE, $permutation ? 'Permutation exécutée' : 'Réaffectation exécutée', 'admin', $admin,
            'Nouvelle chambre : '.$this->libelleChambre(Chambre::with(['batiment', 'cite'])->find($destination['chambre_destination_id'])));

        return $reaffectation;
    }

    /** Change la chambre et le lit d'une assignation, et suit les loyers non soldés de ce séjour. */
    private function deplacer(AssignationChambre $assignation, Chambre $chambre, ?int $litId, Reaffectation $reaffectation): void
    {
        $ancienne = (string) $assignation->chambre_id;
        $assignation->update([
            'chambre_id' => $chambre->getKey(),
            'lit_id' => $litId,
            'type_assignation' => 'reaffectation',
            'commentaires' => Str::limit(trim(($assignation->commentaires ? $assignation->commentaires."\n" : '')
                ."{$reaffectation->numero} : ".Reaffectation::TYPES[$reaffectation->type].' le '.now()->format('d/m/Y').'.'), 2000, ''),
        ]);

        if (Schema::hasTable('loyers')) {
            $donnees = ['chambre_id' => $chambre->getKey(), 'cite_id' => $chambre->cite_id];
            Loyer::query()->where('solde_restant', '>', 0)
                ->where(fn ($q) => $q->where('assignation_id', $assignation->getKey())
                    ->orWhere(fn ($legacy) => $legacy->whereNull('assignation_id')
                        ->where('etudiant_id', $assignation->etudiant_id)->where('chambre_id', $ancienne)))
                ->update($donnees);
        }
    }

    /**
     * Règles d'attribution appliquées à chaque résident dans la chambre de l'autre (la place libérée par l'autre
     * résident est comptée comme libre) : chambre active et en service, PMR, sexe (chambre, bâtiment, cité et
     * occupants restants), discipline.
     */
    public function erreursPermutation(Etudiant $a, AssignationChambre $assignationA, Etudiant $b, AssignationChambre $assignationB): array
    {
        return array_values(array_unique(array_merge(
            $this->erreursArrivee($a, $assignationB->chambre ?? Chambre::findOrFail($assignationB->chambre_id), $assignationB),
            $this->erreursArrivee($b, $assignationA->chambre ?? Chambre::findOrFail($assignationA->chambre_id), $assignationA),
        )));
    }

    private function erreursArrivee(Etudiant $etudiant, Chambre $chambre, AssignationChambre $sortante): array
    {
        return array_values(array_filter(array_column($this->controlesArrivee($etudiant, $chambre, $sortante), 'erreur')));
    }

    /**
     * Contrôles d'entrée d'un résident dans une chambre (erreur nulle = conforme), affichés au service avant sa décision.
     * `$sortante` : séjour qui libère sa place (permutation) ; null pour une réaffectation, qui exige une chambre
     * « disponible » avec une place libre (comme AttributionRules::erreurs).
     *
     * @return list<array{critere: string, detail: string, erreur: ?string}>
     */
    public function controlesArrivee(Etudiant $etudiant, Chambre $chambre, ?AssignationChambre $sortante = null): array
    {
        $nom = $etudiant->name ?: 'Le résident';
        $numero = $chambre->numero_chambre;
        $sexe = $this->regles->sexeEtudiant($etudiant);
        $requis = $this->regles->sexeRequis($chambre);
        $restants = $chambre->assignations()->mobilisantPlace()
            ->when($sortante, fn ($q) => $q->where('id_assignation', '!=', $sortante->getKey()))->get();
        $sexeOccupants = $restants->isEmpty() ? null : $this->regles->sexeOccupants($restants);
        $catalogue = app(CatalogueSanctions::class);
        $sanction = $catalogue->estBloquant(app(DisciplinaryImpactService::class)->statut($etudiant->getKey()));
        $active = $chambre->estActivePourAttribution();
        $enService = in_array($chambre->etat, $sortante ? ['disponible', 'occupee'] : ['disponible'], true);
        $libelleSexe = ['m' => 'homme', 'f' => 'femme', 'mixte' => 'hommes et femmes'];

        $controles = [
            [
                'critere' => 'Genre',
                'detail' => ucfirst($libelleSexe[$sexe] ?? 'genre non renseigné').' · chambre : '.mb_strtolower(self::libellePublic($requis)),
                'erreur' => match (true) {
                    in_array($requis, ['incomplet', 'conflit'], true) => "Chambre {$numero} : le type d'occupation du parc doit être renseigné et cohérent (hommes, femmes ou mixte).",
                    $requis !== 'mixte' && $requis !== $sexe => "Le sexe de {$nom} ne correspond pas aux règles de la chambre {$numero}, de son bâtiment ou de sa cité.",
                    default => null,
                },
            ],
            [
                'critere' => 'Colocataires',
                'detail' => $restants->isEmpty() ? 'Aucun autre occupant'
                    : $restants->count().' autre'.($restants->count() > 1 ? 's' : '').' occupant'.($restants->count() > 1 ? 's' : '')
                        .' ('.($libelleSexe[$sexeOccupants] ?? 'genre non renseigné').')',
                'erreur' => $sexeOccupants !== null && $sexeOccupants !== $sexe
                    ? "Chambre {$numero} : elle est occupée par un étudiant de l’autre sexe que {$nom}." : null,
            ],
            [
                'critere' => 'PMR',
                'detail' => $chambre->pmr ? 'Chambre PMR · statut '.($etudiant->pmr_confirme ? 'confirmé' : 'non confirmé') : 'Chambre sans exigence PMR',
                'erreur' => $chambre->pmr && ! $etudiant->pmr_confirme ? "Chambre {$numero} : elle nécessite un statut PMR confirmé, que {$nom} n’a pas." : null,
            ],
            [
                'critere' => 'État de la chambre',
                'detail' => ! $active ? 'Chambre, bâtiment ou cité hors service' : $chambre->getLabelEtat(),
                'erreur' => match (true) {
                    ! $active => "Chambre {$numero} : la chambre, son bâtiment ou sa cité est désactivé, supprimé ou incohérent.",
                    ! $enService => "Chambre {$numero} indisponible : {$chambre->getLabelEtat()}.",
                    default => null,
                },
            ],
        ];
        if (! $sortante) {
            $libres = max(0, (int) $chambre->capacite_max - $restants->count());
            $controles[] = [
                'critere' => 'Place libre',
                'detail' => $libres.' place'.($libres > 1 ? 's' : '').' libre'.($libres > 1 ? 's' : '').' sur '.(int) $chambre->capacite_max,
                'erreur' => $libres === 0 ? "Chambre {$numero} : toutes les places sont occupées ou réservées." : null,
            ];
        }
        $controles[] = [
            'critere' => 'Discipline',
            'detail' => $sanction ? 'Sanction disciplinaire active' : 'Aucune sanction bloquante',
            'erreur' => $sanction ? "{$nom} : changement de chambre bloqué par une sanction disciplinaire active." : null,
        ];

        return $controles;
    }

    /** Public accepté par une chambre (AttributionRules::sexeRequis). */
    public static function libellePublic(string $requis): string
    {
        return ['m' => 'Hommes', 'f' => 'Femmes', 'mixte' => 'Mixte', 'conflit' => 'Incohérent'][$requis] ?? 'Non renseigné';
    }

    // -------------------------------------------------------------------------
    // Bilan (S/DAL)
    // -------------------------------------------------------------------------

    /** Années (d'exécution) qui ont au moins une réaffectation exécutée, la plus récente d'abord. */
    public function annees(): array
    {
        return Reaffectation::query()->where('statut', Reaffectation::VALIDEE)->whereNotNull('execute_at')
            ->pluck('execute_at')->map(fn ($date) => (int) $date->format('Y'))
            ->push((int) now()->format('Y'))->unique()->sortDesc()->values()->all();
    }

    /**
     * Réaffectations exécutées pendant l'année civile : nombre par type, par motif et par cité de départ
     * (une permutation compte pour une opération, rattachée à la cité du demandeur).
     */
    public function bilan(int $annee): array
    {
        $executees = Reaffectation::query()->with('citeOrigine')
            ->where('statut', Reaffectation::VALIDEE)
            ->whereBetween('execute_at', [now()->setDate($annee, 1, 1)->startOfDay(), now()->setDate($annee, 12, 31)->endOfDay()])
            ->get(['id_reaffectation', 'type', 'motif', 'cite_origine_id']);
        $motifs = fn ($lignes) => collect(Reaffectation::MOTIFS)->map(fn ($libelle, $code) => $lignes->where('motif', $code)->count())->all();

        return [
            'annee' => $annee,
            'total' => $executees->count(),
            'types' => collect(Reaffectation::TYPES)->map(fn ($libelle, $code) => $executees->where('type', $code)->count())->all(),
            'motifs' => $motifs($executees),
            'cites' => $executees->groupBy(fn (Reaffectation $r) => (string) $r->cite_origine_id)
                ->map(fn ($lignes, $citeId) => [
                    'id' => $citeId,
                    'cite' => $lignes->first()->citeOrigine?->name ?? 'Cité non renseignée',
                    'total' => $lignes->count(),
                    'motifs' => $motifs($lignes),
                ])->sortBy('cite')->values()->all(),
        ];
    }

    // -------------------------------------------------------------------------
    // Présentation
    // -------------------------------------------------------------------------

    /** Libellé et ton du badge d'un statut. */
    public static function statut(string $statut): array
    {
        return [
            'code' => $statut,
            'libelle' => Reaffectation::STATUTS[$statut] ?? $statut,
            'ton' => match ($statut) {
                Reaffectation::VALIDEE => 'success',
                Reaffectation::REJETEE, Reaffectation::REFUS_TIERS => 'danger',
                Reaffectation::ANNULEE => 'neutral',
                Reaffectation::ATTENTE_ACCORD => 'info',
                default => 'warning',
            },
        ];
    }

    /** Libellé du motif, avec la précision saisie pour « Autre motif ». */
    public static function libelleMotif(Reaffectation $reaffectation): string
    {
        $libelle = Reaffectation::MOTIFS[$reaffectation->motif] ?? (string) $reaffectation->motif;

        return $reaffectation->motif === 'autre' && filled($reaffectation->motif_precision) ? $libelle.' : '.$reaffectation->motif_precision : $libelle;
    }

    /** Prise en charge souhaitée par l'étudiant (null pour une décision directe du service). */
    public static function libellePriseEnCharge(Reaffectation $reaffectation): ?string
    {
        return match ($reaffectation->prise_en_charge) {
            'immediate' => 'Dans l’immédiat',
            'date' => $reaffectation->date_souhaitee ? 'À partir du '.$reaffectation->date_souhaitee->format('d/m/Y') : 'À une date précise',
            default => null,
        };
    }

    public function libelleChambre(?Chambre $chambre): ?string
    {
        return $chambre ? collect(['Chambre '.$chambre->numero_chambre, $chambre->batiment?->name, $chambre->cite?->name])->filter()->implode(' · ') : null;
    }

    /** Étapes de l'historique ; `$moi` : identifiant de l'étudiant connecté (ses étapes sont signées « Vous »). */
    public function etapes(Reaffectation $reaffectation, ?string $moi = null): array
    {
        // Les étapes techniques (reprise de données par une migration) ne concernent ni l'étudiant ni le service.
        return $reaffectation->etapes->where('acteur_type', '!=', 'systeme')->map(fn (ReaffectationEtape $etape) => [
            'id' => $etape->getKey(),
            'libelle' => $etape->libelle,
            'date' => $etape->created_at?->format('d/m/Y à H:i'),
            'auteur' => $moi !== null && in_array($etape->acteur_type, ['etudiant', 'tiers'], true) && $etape->acteur_id === $moi
                ? 'Vous'
                : ($etape->acteur_type === 'admin' ? ($moi !== null ? 'Service Accueil et Logements' : ($etape->auteur_nom ?: 'Service Accueil et Logements')) : ($etape->auteur_nom ?: 'Étudiant')),
            'commentaire' => $etape->commentaire,
        ])->values()->all();
    }

    // -------------------------------------------------------------------------
    // Contrôles communs
    // -------------------------------------------------------------------------

    private function assignationActive(string $etudiantId, string $champ, string $message, bool $verrou = false): AssignationChambre
    {
        $query = AssignationChambre::actives()->where('etudiant_id', $etudiantId)->latest('date_assignation');
        $assignation = ($verrou ? $query->lockForUpdate() : $query)->first();

        return $assignation ?? throw ValidationException::withMessages([$champ => $message]);
    }

    /** Pas de demande de sortie en attente ni d'autre réaffectation ouverte ; `$admin` : contrôle d'une décision directe. */
    private function verifierDisponible(string $etudiantId, string $champ, string $sujet, bool $admin = false): void
    {
        $this->sansSortieEnCours($etudiantId, $champ, $sujet);
        $ouverte = Reaffectation::query()->ouvertesPour($etudiantId)->first();
        if ($ouverte) {
            throw ValidationException::withMessages([$champ => $admin
                ? "{$sujet} est concerné par la demande {$ouverte->numero}, encore ouverte : traitez-la d’abord."
                : ($sujet === 'Vous'
                    ? 'Vous avez déjà une demande de réaffectation ou de permutation en cours.'
                    : 'Cet étudiant a déjà une demande de réaffectation ou de permutation en cours.')]);
        }
    }

    private function sansSortieEnCours(string $etudiantId, string $champ, string $sujet): void
    {
        if (Schema::hasTable('departure_requests') && DepartureRequest::where('etudiant_id', $etudiantId)->where('statut', 'en_attente')->exists()) {
            throw ValidationException::withMessages([$champ => $sujet === 'Vous'
                ? 'Vous avez une demande de sortie de chambre en cours : annulez-la ou attendez sa clôture.'
                : "{$sujet} a une demande de sortie de chambre en cours."]);
        }
    }

    private function residentParMatricule(string $matricule): ?Etudiant
    {
        $matricule = Str::lower(trim($matricule));

        return $matricule === '' ? null : Etudiant::query()->whereRaw('LOWER(TRIM(matricule)) = ?', [$matricule])->first();
    }

    /** Verrouille les étudiants dans un ordre fixe (évite les interblocages entre deux permutations croisées). */
    private function verrouillerEtudiants(array $ids): array
    {
        $ids = array_values(array_unique(array_map('strval', $ids)));
        sort($ids);
        $etudiants = [];
        foreach ($ids as $id) {
            $etudiants[$id] = Etudiant::with('genre')->whereKey($id)->lockForUpdate()->first()
                ?? throw ValidationException::withMessages(['etudiant_id' => 'Ce résident n’existe plus.']);
        }

        return $etudiants;
    }

    /** @return array{0: Chambre, 1: Chambre} les deux chambres, verrouillées dans un ordre fixe, dans l'ordre demandé. */
    private function verrouillerChambres(string $premiere, string $seconde): array
    {
        $ordre = [$premiere, $seconde];
        sort($ordre);
        $chambres = [];
        foreach ($ordre as $id) {
            $chambres[$id] = $this->regles->verrouillerChambre($id);
        }

        return [$chambres[$premiere], $chambres[$seconde]];
    }

    private function origine(AssignationChambre $assignation): array
    {
        return [
            'etudiant_id' => $assignation->etudiant_id,
            'assignation_id' => $assignation->getKey(),
            'chambre_origine_id' => $assignation->chambre_id,
            'lit_origine_id' => $assignation->lit_id,
            'cite_origine_id' => Chambre::whereKey($assignation->chambre_id)->value('cite_id'),
        ];
    }

    private function tiers(Etudiant $tiers, AssignationChambre $assignation): array
    {
        return [
            'etudiant_tiers_id' => $tiers->getKey(),
            'assignation_tiers_id' => $assignation->getKey(),
            'chambre_tiers_id' => $assignation->chambre_id,
            'lit_tiers_id' => $assignation->lit_id,
        ];
    }

    private function etape(Reaffectation $reaffectation, string $statut, string $libelle, string $type, $acteur, ?string $commentaire = null): void
    {
        ReaffectationEtape::create([
            'reaffectation_id' => $reaffectation->getKey(),
            'statut' => $statut,
            'libelle' => $libelle,
            'acteur_type' => $type,
            'acteur_id' => $acteur?->getKey() !== null ? (string) $acteur->getKey() : null,
            'auteur_nom' => $acteur?->name,
            'commentaire' => filled($commentaire) ? trim((string) $commentaire) : null,
            'created_at' => now(),
        ]);
    }

    /** Précision du motif, gardée seulement pour « Autre motif ». */
    private function precision(array $donnees): ?string
    {
        $precision = trim((string) ($donnees['motif_precision'] ?? ''));

        return ($donnees['motif'] ?? null) === 'autre' && $precision !== '' ? $precision : null;
    }

    private function nomAdmin($admin): ?string
    {
        return $admin?->name;
    }
}
