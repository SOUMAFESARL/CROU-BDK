<?php

namespace App\Http\Services;

use App\Models\Caution;
use App\Models\DepartureRequest;
use App\Models\DepartureSettlement;
use App\Models\EtatDesLieux;
use App\Models\Etudiant;
use App\Models\Paiement;
use App\Models\RemboursementCaution;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Circuit du remboursement de la caution d'un étudiant qui quitte la cité (docs/notes/remboursement-caution.md) :
 * état des lieux de sortie et décompte (montant calculé) → signature de l'étudiant, qui ouvre le dossier → validation par
 * le service → validation par l'étudiant → versement.
 *
 * Le dossier s'ouvre seul quand l'étudiant ou l'administration a demandé la sortie (expulsion comprise). Après la clôture
 * d'une campagne, c'est à l'étudiant de demander le remboursement ; sinon sa caution est conservée et reportée sur son
 * prochain séjour (DepartureRequest::remboursementSurDemande).
 *
 * Le montant dû vient toujours du décompte de sortie (`departure_settlements.caution_a_restituer`, CautionResident),
 * jamais d'une saisie. Le versement enregistre un paiement « caution » au statut `rembourse` et met à jour le décompte,
 * comme l'ancienne action « Restituer la caution » des Départs, qui passe désormais par ce service.
 */
class RemboursementCautionService
{
    /** Caution conservée faute de demande de l'étudiant, après la clôture d'une campagne (`conservations`). */
    public const SANS_DEMANDE = 'sans_demande';

    /**
     * Crée les dossiers manquants pour les décomptes dont l'étudiant a signé l'état des lieux de sortie et rattache le
     * décompte aux demandes qui l'attendaient. Idempotent : appelé à l'ouverture de la liste admin et de l'espace étudiant,
     * et avant le décompte d'un nouveau départ. Sans signature, ou sans demande de l'étudiant après la clôture d'une
     * campagne, un dossier n'est créé que pour constater une caution déjà restituée ou reportée (réadmission).
     */
    public function synchroniser(?string $etudiantId = null): void
    {
        $rattaches = $this->perimetre(RemboursementCaution::class, $etudiantId)->whereNotNull('decompte_id')->pluck('decompte_id')->all();
        $decomptes = $this->perimetre(DepartureSettlement::class, $etudiantId)
            ->whereNotNull('demande_sortie_id')
            ->when($rattaches, fn ($q) => $q->whereNotIn('id_decompte', $rattaches))
            ->orderBy('created_at')->get();
        $sorties = $decomptes->isEmpty() ? collect() : $this->perimetre(DepartureRequest::class, $etudiantId)
            ->whereIn('id_demande_sortie', $decomptes->pluck('demande_sortie_id'))->get()->keyBy('id_demande_sortie');
        $decomptes->each(fn (DepartureSettlement $d) => $sorties->get($d->demande_sortie_id)?->setRelation('settlement', $d));
        $sansDemande = array_keys($this->conservations($sorties), self::SANS_DEMANDE, true);
        $nonSignes = $this->enAttenteDeSignature($decomptes);

        $enAttente = $decomptes->filter(fn (DepartureSettlement $d) => in_array($d->getKey(), $nonSignes, true) || in_array($d->demande_sortie_id, $sansDemande, true));
        $cautions = app(CautionResident::class);
        // Étudiant réadmis depuis ce départ : son dossier est créé pour être clos « Caution reportée ».
        $loges = $enAttente->isEmpty() ? [] : $cautions->loges($enAttente->pluck('etudiant_id'));
        $ignores = $enAttente->reject(fn (DepartureSettlement $d) => in_array($d->etudiant_id, $loges, true)
            && $sorties->has($d->demande_sortie_id) && $cautions->nouveauSejour($sorties->get($d->demande_sortie_id)))->map->getKey()->all();

        foreach ($decomptes as $decompte) {
            if (in_array($decompte->getKey(), $ignores, true)) {
                continue;
            }
            DB::transaction(function () use ($decompte) {
                $remboursement = RemboursementCaution::where('demande_sortie_id', $decompte->demande_sortie_id)->lockForUpdate()->first()
                    ?? new RemboursementCaution([
                        'etudiant_id' => $decompte->etudiant_id,
                        'demande_sortie_id' => $decompte->demande_sortie_id,
                        'origine' => 'administration',
                        'statut' => RemboursementCaution::DEMANDE,
                    ]);
                $this->appliquerDecompte($remboursement, $decompte);
                $remboursement->save();
            });
        }

        $this->reporterCautions($etudiantId);
    }

    /**
     * Décomptes dont l'état des lieux de sortie attend encore la signature de l'étudiant : aucune demande de
     * remboursement n'est ouverte avant. Ceux déjà restitués ou rattachés à un dossier ne sont pas concernés.
     *
     * @param  iterable<DepartureSettlement>  $decomptes
     * @return list<string> identifiants des décomptes
     */
    public function enAttenteDeSignature(iterable $decomptes): array
    {
        $ouverts = collect($decomptes)->filter(fn (DepartureSettlement $d) => ! $d->date_restitution);
        if ($ouverts->isEmpty()) {
            return [];
        }
        $signes = EtatDesLieux::whereIn('etat_des_lieux_id', $ouverts->pluck('etat_des_lieux_id')->filter()->unique()->values())
            ->whereNotNull('signature_etudiant')->where('signature_etudiant', '!=', '')
            ->pluck('etat_des_lieux_id')->all();
        $rattaches = RemboursementCaution::whereIn('decompte_id', $ouverts->map->getKey()->values())->pluck('decompte_id')->all();

        return $ouverts->reject(fn (DepartureSettlement $d) => in_array($d->etat_des_lieux_id, $signes, true) || in_array($d->getKey(), $rattaches, true))
            ->map->getKey()->values()->all();
    }

    /**
     * Cautions restant dues mais conservées par le CROU, à ne pas restituer : l'étudiant n'en a pas demandé le
     * remboursement après la clôture de sa campagne, ou elle est reportée sur son nouveau séjour.
     *
     * @param  iterable<DepartureRequest>  $sorties  avec leur décompte (`settlement`)
     * @return array<string, string> raison (`SANS_DEMANDE` ou `RemboursementCaution::REPORTE`) par identifiant de sortie
     */
    public function conservations(iterable $sorties): array
    {
        $dues = collect($sorties)->filter(fn (DepartureRequest $s) => $s->settlement && ! $s->settlement->date_restitution
            && (float) $s->settlement->caution_a_restituer > 0);
        if ($dues->isEmpty()) {
            return [];
        }
        $statuts = RemboursementCaution::toutesCitesAutorisees()->whereIn('demande_sortie_id', $dues->map->getKey()->values())->pluck('statut', 'demande_sortie_id');

        return $dues->mapWithKeys(fn (DepartureRequest $s) => [$s->getKey() => match (true) {
            $statuts->get($s->getKey()) === RemboursementCaution::REPORTE => RemboursementCaution::REPORTE,
            ! $statuts->has($s->getKey()) && $s->remboursementSurDemande() => self::SANS_DEMANDE,
            default => null,
        }])->filter()->all();
    }

    /**
     * Données d'un étudiant : tous ses séjours, sans tenir compte de la cité choisie dans la barre du haut (il a pu en
     * changer entre deux séjours). Sans étudiant : données de la cité affichée.
     *
     * @param  class-string<RemboursementCaution|DepartureSettlement|DepartureRequest>  $modele
     */
    private function perimetre(string $modele, ?string $etudiantId): Builder
    {
        return $etudiantId ? $modele::toutesCitesAutorisees()->where('etudiant_id', $etudiantId) : $modele::query();
    }

    /**
     * Étudiant réadmis sans avoir récupéré sa caution : aucune caution ne lui a été demandée (CautionResident::moisExiges),
     * celle du séjour précédent est reportée sur le nouveau. Son dossier de remboursement est clos « Caution reportée » ;
     * la caution sera comptée au décompte de son prochain départ (CautionResident::disponible).
     */
    private function reporterCautions(?string $etudiantId): void
    {
        $ouverts = $this->perimetre(RemboursementCaution::class, $etudiantId)
            ->with(['demandeSortie' => fn ($q) => $q->toutesCitesAutorisees()])
            ->whereIn('statut', [RemboursementCaution::DEMANDE, RemboursementCaution::REJETE, ...RemboursementCaution::OUVERTS])
            ->get();
        $cautions = app(CautionResident::class);

        foreach ($ouverts as $dossier) {
            if ($dossier->demandeSortie && $cautions->nouveauSejour($dossier->demandeSortie)) {
                $dossier->statut = RemboursementCaution::REPORTE;
                $dossier->journaliser('reporte', 'Service de l’hébergement', 'Étudiant réadmis : caution reportée sur le nouveau séjour.');
                $dossier->save();
            }
        }
    }

    /** Refuse le remboursement d'une caution reportée sur un nouveau séjour. */
    private function exigerSansReport(RemboursementCaution $dossier): void
    {
        $sortie = $dossier->demandeSortie()->first();
        if ($dossier->statut === RemboursementCaution::REPORTE || ($sortie && app(CautionResident::class)->nouveauSejour($sortie))) {
            throw ValidationException::withMessages(['remboursement' => 'L’étudiant a été réadmis sans récupérer sa caution : elle est reportée sur son nouveau séjour et sera remboursée à son prochain départ.']);
        }
    }

    /** Rattache le décompte de sortie au dossier et en déduit l'étape (sans enregistrer). */
    private function appliquerDecompte(RemboursementCaution $remboursement, DepartureSettlement $decompte): void
    {
        $remboursement->decompte_id = $decompte->id_decompte;
        $remboursement->date_calcul = $decompte->created_at ?? now();
        $montant = (float) $decompte->caution_a_restituer;

        if ($decompte->date_restitution) {
            // Caution déjà restituée depuis l'écran des Départs.
            $remboursement->fill([
                'statut' => RemboursementCaution::VERSE,
                'montant_verse' => (float) $decompte->caution_restituee,
                'mode_reglement' => $decompte->mode_restitution,
                'paiement_id' => $decompte->paiement_restitution_id,
                'date_versement' => $decompte->date_restitution,
            ]);
            $remboursement->journaliser('verse', 'Service de l’hébergement', 'Caution restituée lors de la clôture du séjour.');

            return;
        }

        $remboursement->journaliser('calcul', 'Service de l’hébergement', 'État des lieux de sortie réalisé : montant de la caution calculé.');
        if ($montant <= 0) {
            $remboursement->statut = RemboursementCaution::SANS_OBJET;
        } elseif ($remboursement->statut === RemboursementCaution::DEMANDE) {
            $remboursement->statut = RemboursementCaution::A_VERIFIER;
        }
    }

    /**
     * Sortie de chambre pour laquelle l'étudiant peut demander le remboursement, ou raison du refus.
     *
     * @param  bool  $exigerSignature  refuse la demande tant que l'étudiant n'a pas signé l'état des lieux de sortie
     *                                 (espace étudiant ; l'API mobile ne le demande pas encore)
     * @return array{sortie: ?DepartureRequest, dossier: ?RemboursementCaution, raison: ?string}
     */
    public function eligibilite(Etudiant $etudiant, bool $exigerSignature = false): array
    {
        $sortie = DepartureRequest::with('settlement')
            ->where('etudiant_id', $etudiant->getKey())
            ->where(fn ($q) => $q->where('statut', 'cloturee')
                ->orWhere(fn ($q) => $q->where('statut', 'en_attente')->where(fn ($q) => $q->whereNull('decision')->orWhere('decision', '!=', 'refusee'))))
            ->latest('date_demande')->latest('created_at')->first();

        if (! $sortie) {
            return ['sortie' => null, 'dossier' => null, 'raison' => 'Le remboursement de la caution se demande lors de votre départ : déposez d’abord une demande de sortie de chambre.'];
        }

        if (app(CautionResident::class)->nouveauSejour($sortie)) {
            return ['sortie' => $sortie, 'dossier' => null, 'raison' => 'Votre caution est conservée pour votre nouveau séjour : elle vous sera remboursée à votre prochain départ.'];
        }

        $dossier = RemboursementCaution::where('demande_sortie_id', $sortie->getKey())->first();
        if ($dossier && $dossier->statut !== RemboursementCaution::REJETE) {
            return ['sortie' => $sortie, 'dossier' => $dossier, 'raison' => 'Une demande de remboursement est déjà en cours pour cette sortie.'];
        }

        $decompte = $sortie->settlement;
        // Clôture d'une campagne : aucun dossier ne s'ouvre seul, l'étudiant fait sa demande après avoir signé.
        $surDemande = $sortie->remboursementSurDemande();
        $raison = match (true) {
            $decompte && $decompte->date_restitution !== null => 'Votre caution a déjà été remboursée.',
            $decompte && (float) $decompte->caution_a_restituer <= 0 => 'Votre décompte de sortie ne laisse aucune caution à rembourser : les retenues couvrent la totalité de la caution.',
            ! $decompte && app(CautionResident::class)->disponible((string) $etudiant->getKey()) <= 0 => 'Aucune caution versée n’a été trouvée à votre nom. Rapprochez-vous du service de l’hébergement.',
            $exigerSignature && ! $decompte => $surDemande
                ? 'Après l’état des lieux de sortie, une fois que vous l’aurez signé, vous pourrez demander ici le remboursement de votre caution. Sans demande de votre part, elle est conservée pour votre prochaine réadmission.'
                : 'Votre demande de remboursement sera ouverte après l’état des lieux de sortie, une fois que vous l’aurez signé.',
            $exigerSignature && $this->enAttenteDeSignature([$decompte]) !== [] => 'Signez d’abord votre état des lieux de sortie (rubrique « État des lieux ») : '.($surDemande
                ? 'vous pourrez ensuite demander ici le remboursement de votre caution. Sans demande de votre part, elle est conservée pour votre prochaine réadmission.'
                : 'votre demande de remboursement sera ouverte ensuite.'),
            default => null,
        };

        return ['sortie' => $sortie, 'dossier' => $dossier, 'raison' => $raison];
    }

    /**
     * Demande de remboursement déposée par l'étudiant (première demande ou nouvelle demande après un rejet). Le mode
     * n'est pas choisi par l'étudiant : le versement se fait en espèces (RemboursementCaution::MODE_VERSEMENT).
     *
     * @param  array{observations?: ?string}  $donnees
     * @param  bool  $exigerSignature  voir `eligibilite`
     */
    public function demander(Etudiant $etudiant, array $donnees, bool $exigerSignature = false): RemboursementCaution
    {
        return DB::transaction(function () use ($etudiant, $donnees, $exigerSignature) {
            Etudiant::whereKey($etudiant->getKey())->lockForUpdate()->first();
            ['sortie' => $sortie, 'dossier' => $dossier, 'raison' => $raison] = $this->eligibilite($etudiant, $exigerSignature);
            if ($raison !== null) {
                throw ValidationException::withMessages(['remboursement' => $raison]);
            }

            $dossier ??= new RemboursementCaution(['etudiant_id' => $etudiant->getKey(), 'demande_sortie_id' => $sortie->getKey()]);
            $apresRejet = $dossier->exists;
            $dossier->fill($this->coordonnees($donnees) + [
                'origine' => 'etudiant',
                'statut' => RemboursementCaution::DEMANDE,
                'date_demande' => now(),
                'date_validation' => null,
                'valide_par' => null,
                'commentaire_validation' => null,
                'date_confirmation' => null,
                'date_rejet' => null,
                'rejete_par' => null,
                'motif_rejet' => null,
            ]);
            $dossier->journaliser('demande', $etudiant->name, $apresRejet ? 'Nouvelle demande après rejet.' : null);
            if ($sortie->settlement) {
                $this->appliquerDecompte($dossier, $sortie->settlement);
            }
            $dossier->save();

            return $dossier;
        });
    }

    /** Versement en espèces décidé par l'administration : aucune coordonnée n'est demandée à l'étudiant. */
    private function coordonnees(array $donnees): array
    {
        return [
            'mode_versement' => RemboursementCaution::MODE_VERSEMENT,
            'telephone_versement' => null,
            'titulaire' => null,
            'banque' => null,
            'rib' => null,
            'observations' => $donnees['observations'] ?? null,
        ];
    }

    /**
     * Montant vérifié par le service (« Valider le remboursement ») : l'étudiant doit ensuite valider le remboursement
     * depuis son espace (`confirmer`) avant que le versement puisse être enregistré.
     */
    public function valider(RemboursementCaution $remboursement, ?string $auteur, ?string $auteurId, ?string $commentaire = null): void
    {
        DB::transaction(function () use ($remboursement, $auteur, $auteurId, $commentaire) {
            $dossier = RemboursementCaution::with('decompte')->lockForUpdate()->findOrFail($remboursement->getKey());
            if ($dossier->statut !== RemboursementCaution::A_VERIFIER) {
                throw ValidationException::withMessages(['remboursement' => 'Seul un dossier dont le décompte de sortie est établi et non encore validé peut être validé.']);
            }
            $this->exigerMontant($dossier);
            if ($dossier->refusEtudiant() && blank($commentaire)) {
                throw ValidationException::withMessages(['commentaire' => 'L’étudiant a refusé ce montant : répondez à son motif, votre réponse lui est communiquée.']);
            }
            $this->soumettreALEtudiant($dossier, $auteur, $auteurId, $commentaire);
            $dossier->save();
        });
    }

    /** Montant validé par le service : l'étudiant le valide ou le refuse. Le commentaire répond à son éventuel refus. */
    private function soumettreALEtudiant(RemboursementCaution $dossier, ?string $auteur, ?string $auteurId, ?string $commentaire): void
    {
        $dossier->fill(['statut' => RemboursementCaution::A_CONFIRMER, 'date_validation' => now(), 'valide_par' => $auteurId, 'commentaire_validation' => $commentaire]);
        $dossier->journaliser('valide', $auteur, $commentaire);
    }

    /**
     * Validation du remboursement par l'étudiant, après celle du service : il accepte le montant du décompte, remis en
     * espèces. Le dossier passe « À verser ».
     *
     * @param  array{observations?: ?string}  $donnees
     */
    public function confirmer(Etudiant $etudiant, RemboursementCaution $remboursement, array $donnees): RemboursementCaution
    {
        return DB::transaction(function () use ($etudiant, $remboursement, $donnees) {
            $dossier = RemboursementCaution::with('decompte')->where('etudiant_id', $etudiant->getKey())->lockForUpdate()->findOrFail($remboursement->getKey());
            if ($dossier->statut !== RemboursementCaution::A_CONFIRMER) {
                throw ValidationException::withMessages(['remboursement' => $dossier->statut === RemboursementCaution::VALIDE
                    ? 'Vous avez déjà validé ce remboursement.'
                    : 'Ce remboursement n’est pas en attente de votre validation.']);
            }
            $this->exigerMontant($dossier);
            $this->exigerSansReport($dossier);
            $dossier->fill($this->coordonnees($donnees) + [
                'statut' => RemboursementCaution::VALIDE,
                'date_confirmation' => now(),
                // Dossier ouvert par le service : la validation de l'étudiant vaut demande.
                'date_demande' => $dossier->date_demande ?? now(),
            ]);
            $dossier->journaliser('confirme', $etudiant->name, 'Remboursement validé par l’étudiant.');
            $dossier->save();

            return $dossier;
        });
    }

    /** Retenues corrigeables : décompte établi, montant pas encore validé par le service, ou retenues couvrant toute la caution. */
    public function corrigeable(RemboursementCaution $dossier): bool
    {
        return in_array($dossier->statut, [RemboursementCaution::A_VERIFIER, RemboursementCaution::SANS_OBJET], true)
            && $dossier->decompte && ! $dossier->decompte->date_restitution
            && $this->retenues($dossier->decompte) !== [];
    }

    /**
     * Lignes de retenue du décompte, y compris celles ramenées à zéro. `initial` : montant du décompte d'origine, plafond
     * de toute correction.
     *
     * @return list<array{type: 'degradations'|'loyers', rang: int, libelle: string, montant: float, initial: float}>
     */
    public function retenues(DepartureSettlement $decompte): array
    {
        $lignes = fn (string $type, ?array $retenues, \Closure $libelle) => collect($retenues ?? [])->values()->map(fn ($r, $i) => [
            'type' => $type,
            'rang' => $i,
            'libelle' => $libelle($r),
            'montant' => (float) ($r['amount'] ?? 0),
            'initial' => (float) ($r['montant_initial'] ?? $r['amount'] ?? 0),
        ]);

        return $lignes('degradations', $decompte->retenues_degradations, fn ($r) => $this->libelleDegradation($r))
            ->concat($lignes('loyers', $decompte->retenues_loyers, fn ($r) => $this->libelleLoyer($r)))->values()->all();
    }

    private function libelleDegradation(array $r): string
    {
        return trim(collect([$r['piece'] ?? null, $r['element'] ?? null])->filter()->join(' · ').(! empty($r['rule']) ? ' ('.$r['rule'].')' : '')) ?: 'Dégradation';
    }

    private function libelleLoyer(array $r): string
    {
        return 'Loyer impayé : '.($r['periode'] ?? '—');
    }

    /**
     * Correction des retenues du décompte par le service, avec justification : chaque montant va de zéro au montant
     * d'origine. Le montant à rembourser est recalculé ; la correction est gardée au journal du dossier. Elle vaut
     * validation du service : l'étudiant peut aussitôt valider ou refuser le nouveau montant, et lit la justification en
     * réponse à son refus. Si les retenues couvrent toute la caution, le dossier reste ou devient « Aucun montant dû ».
     *
     * @param  array{degradations?: array<int, mixed>, loyers?: array<int, mixed>}  $montants  nouveaux montants par type et par rang
     */
    public function corriger(RemboursementCaution $remboursement, array $montants, string $justification, ?string $auteur, ?string $auteurId = null): RemboursementCaution
    {
        return DB::transaction(function () use ($remboursement, $montants, $justification, $auteur, $auteurId) {
            $dossier = RemboursementCaution::lockForUpdate()->findOrFail($remboursement->getKey());
            $decompte = DepartureSettlement::whereKey($dossier->decompte_id)->lockForUpdate()->first();
            $dossier->setRelation('decompte', $decompte);
            if (! $this->corrigeable($dossier)) {
                throw ValidationException::withMessages(['retenues' => 'Les retenues ne peuvent être corrigées que tant que le montant n’est pas validé.']);
            }
            $this->exigerSansReport($dossier);

            $avant = ['degradations' => array_values($decompte->retenues_degradations ?? []), 'loyers' => array_values($decompte->retenues_loyers ?? [])];
            $apres = $avant;
            $changements = [];
            foreach ($this->retenues($decompte) as $ligne) {
                $nouveau = round((float) ($montants[$ligne['type']][$ligne['rang']] ?? $ligne['montant']), 2);
                if ($nouveau < 0 || $nouveau > $ligne['initial']) {
                    throw ValidationException::withMessages(['retenues' => '« '.$ligne['libelle'].' » : le montant doit être compris entre 0 et '.formatSystemAmount($ligne['initial']).'.']);
                }
                if ($nouveau === round($ligne['montant'], 2)) {
                    continue;
                }
                $apres[$ligne['type']][$ligne['rang']]['amount'] = $nouveau;
                $apres[$ligne['type']][$ligne['rang']]['montant_initial'] = $ligne['initial'];
                $changements[] = $ligne['libelle'].' : '.formatSystemAmount($ligne['montant']).' → '.formatSystemAmount($nouveau);
            }
            if ($changements === []) {
                throw ValidationException::withMessages(['retenues' => 'Modifiez au moins une retenue.']);
            }

            $somme = fn (array $lignes) => round(collect($lignes)->sum('amount'), 2);
            $degradations = $somme($apres['degradations']);
            $loyers = $somme($apres['loyers']);
            // Part d'un ancien décompte non détaillée ligne par ligne : conservée.
            $autres = max(0, (float) $decompte->total_retenues - $somme($avant['degradations']) - $somme($avant['loyers']));
            $total = round($degradations + $loyers + $autres, 2);
            $imputeAvant = (float) $decompte->impute_caution;
            $repartition = app(CautionResident::class)->repartir($total, (float) $decompte->caution_disponible);

            if ($avant['loyers'] !== []) {
                app(RetenueLoyersSortie::class)->corriger($avant['loyers'], $imputeAvant, $apres['loyers'], $repartition['impute_caution']);
            }
            $decompte->update([
                'retenues_degradations' => $apres['degradations'],
                'total_degradations' => $degradations,
                // null conservé : décompte antérieur à la retenue des loyers (departs:recalculer-cautions).
                ...($decompte->retenues_loyers === null ? [] : ['retenues_loyers' => $apres['loyers'], 'total_loyers' => $loyers]),
                'total_retenues' => $total,
                ...$repartition,
            ]);
            // Suivi de la caution d'une admission directe, tenu à la clôture du séjour.
            $caution = Caution::where('resident_id', $dossier->etudiant_id)->lockForUpdate()->latest('date_encaissement')->first();
            $caution?->update([
                'montant_retenu' => max(0, round((float) $caution->montant_retenu - $imputeAvant + $repartition['impute_caution'], 2)),
                'statut' => $repartition['solde_debiteur'] > 0 ? 'solde_debiteur' : ($repartition['impute_caution'] > 0 ? 'retenue_partielle' : 'encaissement'),
            ]);

            $dossier->journaliser('correction', $auteur, implode(' ; ', $changements).'. Justification : '.$justification);
            if ($repartition['caution_a_restituer'] > 0) {
                $this->soumettreALEtudiant($dossier, $auteur, $auteurId, $justification);
            } else {
                $dossier->statut = RemboursementCaution::SANS_OBJET;
            }
            $dossier->save();

            return $dossier;
        });
    }

    /**
     * Détail d'une correction, relu depuis le commentaire écrit au journal par `corriger`. Null si le texte n'a pas cette
     * forme : il est alors affiché tel quel.
     *
     * @return array{lignes: list<array{libelle: string, avant: string, apres: string}>, justification: string}|null
     */
    public function detailCorrection(?string $commentaire): ?array
    {
        [$changements, $justification] = explode('. Justification : ', (string) $commentaire, 2) + [1 => null];
        if ($justification === null) {
            return null;
        }
        $lignes = [];
        foreach (explode(' ; ', $changements) as $changement) {
            if (! preg_match('/^(.+) : (.+) → (.+)$/u', $changement, $m)) {
                return null;
            }
            $lignes[] = ['libelle' => $m[1], 'avant' => $m[2], 'apres' => $m[3]];
        }

        return ['lignes' => $lignes, 'justification' => $justification];
    }

    /**
     * Refus du montant par l'étudiant, motif obligatoire : le dossier revient au service (« Montant à valider »), qui
     * corrige les retenues, répond en validant de nouveau ou rejette la demande. Aucun versement n'est possible entre-temps.
     */
    public function refuser(Etudiant $etudiant, RemboursementCaution $remboursement, string $motif): RemboursementCaution
    {
        return DB::transaction(function () use ($etudiant, $remboursement, $motif) {
            $dossier = RemboursementCaution::where('etudiant_id', $etudiant->getKey())->lockForUpdate()->findOrFail($remboursement->getKey());
            if ($dossier->statut !== RemboursementCaution::A_CONFIRMER) {
                throw ValidationException::withMessages(['motif_refus' => 'Ce remboursement n’est pas en attente de votre réponse.']);
            }
            $dossier->fill([
                'statut' => RemboursementCaution::A_VERIFIER,
                'date_validation' => null,
                'valide_par' => null,
                'commentaire_validation' => null,
                // Dossier ouvert par le service : il apparaît désormais dans « Demandes des étudiants ».
                'date_demande' => $dossier->date_demande ?? now(),
            ]);
            $dossier->journaliser('refuse', $etudiant->name, $motif);
            $dossier->save();

            return $dossier;
        });
    }

    public function rejeter(RemboursementCaution $remboursement, ?string $auteur, ?string $auteurId, string $motif): void
    {
        DB::transaction(function () use ($remboursement, $auteur, $auteurId, $motif) {
            $dossier = RemboursementCaution::lockForUpdate()->findOrFail($remboursement->getKey());
            if (! in_array($dossier->statut, [RemboursementCaution::DEMANDE, ...RemboursementCaution::OUVERTS], true)) {
                throw ValidationException::withMessages(['remboursement' => 'Ce dossier ne peut plus être rejeté.']);
            }
            $dossier->fill(['statut' => RemboursementCaution::REJETE, 'date_rejet' => now(), 'rejete_par' => $auteurId, 'motif_rejet' => $motif]);
            $dossier->journaliser('rejete', $auteur, $motif);
            $dossier->save();
        });
    }

    /**
     * Versement de la caution, toujours en espèces : paiement « caution » au statut `rembourse`, décompte de sortie et
     * suivi `cautions` mis à jour. Le compte de l'étudiant est ensuite suspendu (CompteEtudiant).
     * `$sansValidation` : restitution directe depuis l'écran des Départs (validation et versement en une fois, sans
     * attendre la validation de l'étudiant).
     *
     * @param  array{reference_versement?: ?string, date_versement?: ?string}  $donnees
     */
    public function verser(RemboursementCaution $remboursement, array $donnees, ?string $auteur, bool $sansValidation = false): RemboursementCaution
    {
        $donnees['mode_reglement'] = RemboursementCaution::MODE_VERSEMENT;

        return DB::transaction(function () use ($remboursement, $donnees, $auteur, $sansValidation) {
            $dossier = RemboursementCaution::lockForUpdate()->findOrFail($remboursement->getKey());
            $etapes = $sansValidation ? RemboursementCaution::OUVERTS : [RemboursementCaution::VALIDE];
            if (! in_array($dossier->statut, $etapes, true)) {
                throw ValidationException::withMessages(['remboursement' => match ($dossier->statut) {
                    RemboursementCaution::VERSE => 'Cette caution a déjà été remboursée.',
                    RemboursementCaution::A_CONFIRMER => 'L’étudiant doit d’abord valider le remboursement depuis son espace.',
                    default => 'Le dossier doit être validé avant le versement.',
                }]);
            }
            $this->exigerSansReport($dossier);
            $decompte = DepartureSettlement::whereKey($dossier->decompte_id)->lockForUpdate()->first();
            if (! $decompte || $decompte->date_restitution) {
                throw ValidationException::withMessages(['remboursement' => 'Le décompte de sortie est introuvable ou déjà soldé.']);
            }
            $montant = round((float) $decompte->caution_a_restituer, 2);
            if ($montant <= 0) {
                throw ValidationException::withMessages(['remboursement' => 'Aucun montant de caution ne reste à rembourser.']);
            }

            $date = ! empty($donnees['date_versement']) ? \Carbon\Carbon::parse($donnees['date_versement'])->setTimeFrom(now()) : now();
            $sortie = DepartureRequest::with('chambre')->find($decompte->demande_sortie_id);
            $paiement = Paiement::create([
                'resident_id' => $dossier->etudiant_id,
                'contrat_id' => $sortie?->assignation_id,
                'chambre_id' => $decompte->chambre_id,
                'cite_id' => $sortie?->chambre?->cite_id,
                'type_paiement' => CautionResident::TYPE,
                'montant' => $montant,
                'montant_du' => $montant,
                'devise' => 'XOF',
                'methode_paiement' => $donnees['mode_reglement'],
                'statut_paiement' => 'rembourse',
                'date_paiement' => $date,
                'notes' => 'Remboursement de caution '.$dossier->reference.' après clôture du séjour',
            ]);
            if (! empty($donnees['reference_versement'])) {
                // La référence générée par le modèle est remplacée par celle de l'opérateur ou de la banque.
                $paiement->forceFill(['reference_transaction' => $donnees['reference_versement']])->saveQuietly();
            }

            // Suivi de la caution d'une admission directe ; `solde` est calculé par MySQL.
            $caution = Caution::where('resident_id', $dossier->etudiant_id)->lockForUpdate()->latest('date_encaissement')->first();
            $caution?->update([
                'montant_restitue' => (float) $caution->montant_restitue + $montant, 'statut' => 'restitue',
                'date_restitution' => $date->toDateString(), 'paiement_restitution_id' => $paiement->id_paiement,
            ]);
            $decompte->update([
                'caution_restituee' => $montant, 'mode_restitution' => $donnees['mode_reglement'],
                'paiement_restitution_id' => $paiement->id_paiement, 'date_restitution' => $date,
            ]);

            if ($dossier->statut === RemboursementCaution::A_VERIFIER) {
                $dossier->fill(['date_validation' => now()]);
                $dossier->journaliser('valide', $auteur);
            }
            $dossier->fill([
                'statut' => RemboursementCaution::VERSE,
                'montant_verse' => $montant,
                'mode_reglement' => $donnees['mode_reglement'],
                'reference_versement' => $donnees['reference_versement'] ?? null,
                'date_versement' => $date,
                'paiement_id' => $paiement->id_paiement,
            ]);
            $dossier->journaliser('verse', $auteur, (RemboursementCaution::MODES[$donnees['mode_reglement']] ?? $donnees['mode_reglement']).' · '.formatSystemAmount($montant));
            $dossier->save();
            // Caution remboursée : l'étudiant n'a plus accès à son espace.
            app(CompteEtudiant::class)->suspendreApresRemboursement((string) $dossier->etudiant_id);

            return $dossier;
        });
    }

    /** Restitution directe depuis la liste des Départs (ancienne action `settlement.refund`). */
    public function verserDecompte(DepartureSettlement $decompte, ?string $auteur): RemboursementCaution
    {
        $this->synchroniser((string) $decompte->etudiant_id);
        $dossier = RemboursementCaution::where('decompte_id', $decompte->getKey())->first();
        if (! $dossier) {
            $sortie = DepartureRequest::with('settlement')->find($decompte->demande_sortie_id);
            throw ValidationException::withMessages(['caution' => match (true) {
                $sortie && $this->conservations([$sortie]) !== [] => 'L’étudiant n’a pas demandé le remboursement de sa caution : elle est conservée pour sa prochaine réadmission. Il peut le demander depuis son espace.',
                $this->enAttenteDeSignature([$decompte]) !== [] => 'L’étudiant doit d’abord signer l’état des lieux de sortie : la caution ne peut pas être restituée avant.',
                default => 'Aucun montant de caution ne reste à restituer.',
            }]);
        }

        return $this->verser($dossier, [], $auteur, true);
    }

    private function exigerMontant(RemboursementCaution $dossier): void
    {
        $decompte = $dossier->decompte;
        if (! $decompte || $decompte->date_restitution || (float) $decompte->caution_a_restituer <= 0) {
            throw ValidationException::withMessages(['remboursement' => 'Aucun montant de caution ne reste à rembourser pour ce dossier.']);
        }
    }

    /**
     * Détail du calcul affiché à l'administration et à l'étudiant. Tant que l'état des lieux n'est pas fait et signé, seule
     * la caution versée (estimation) est connue.
     *
     * @return array{caution: float, estimation: bool, degradations: list<array{libelle: string, montant: float}>, loyers: list<array{libelle: string, montant: float}>, total_retenues: float, a_rembourser: ?float, solde_debiteur: float}
     */
    public function calcul(RemboursementCaution $remboursement): array
    {
        $decompte = $remboursement->decompte;
        if (! $decompte) {
            return [
                // Décompte de cette sortie établi mais pas encore signé : il ne diminue pas la caution versée.
                'caution' => app(CautionResident::class)->disponible((string) $remboursement->etudiant_id, $remboursement->demandeSortie?->settlement),
                'estimation' => true,
                'degradations' => [],
                'loyers' => [],
                'total_retenues' => 0.0,
                'a_rembourser' => null,
                'solde_debiteur' => 0.0,
            ];
        }

        return [
            'caution' => (float) $decompte->caution_disponible,
            'estimation' => false,
            // Une retenue ramenée à zéro par une correction n'est plus affichée.
            'degradations' => collect($decompte->retenues_degradations ?? [])->filter(fn ($r) => (float) ($r['amount'] ?? 0) > 0)->map(fn ($r) => [
                'libelle' => $this->libelleDegradation($r),
                'montant' => (float) $r['amount'],
            ])->values()->all(),
            // Loyers impayés à la sortie : connus au décompte seulement, jamais annoncés tant que l'étudiant est en cité.
            'loyers' => collect($decompte->retenues_loyers ?? [])->filter(fn ($r) => (float) ($r['amount'] ?? 0) > 0)->map(fn ($r) => [
                'libelle' => $this->libelleLoyer($r),
                'montant' => (float) $r['amount'],
            ])->values()->all(),
            'total_retenues' => (float) $decompte->total_retenues,
            'a_rembourser' => (float) $decompte->caution_a_restituer,
            'solde_debiteur' => (float) $decompte->solde_debiteur,
        ];
    }

    /**
     * Étapes du suivi (frise) : demande, état des lieux et calcul, validation par le service, validation par l'étudiant, versement.
     *
     * @return list<array{cle: string, titre: string, date: ?string, etat: 'fait'|'en_cours'|'a_venir'|'rejete'}>
     */
    public function etapes(RemboursementCaution $remboursement): array
    {
        $s = $remboursement->statut;
        $rang = [
            RemboursementCaution::DEMANDE => 1, RemboursementCaution::A_VERIFIER => 2, RemboursementCaution::A_CONFIRMER => 3,
            RemboursementCaution::VALIDE => 4, RemboursementCaution::VERSE => 5, RemboursementCaution::SANS_OBJET => 5,
        ][$s] ?? 1;
        $etat = function (int $position) use ($rang, $s) {
            if ($s === RemboursementCaution::REJETE) {
                return $position === 1 ? 'fait' : 'a_venir';
            }

            return $position < $rang || ($position === $rang && in_array($s, [RemboursementCaution::VERSE, RemboursementCaution::SANS_OBJET], true)) ? 'fait' : ($position === $rang ? 'en_cours' : 'a_venir');
        };
        $date = fn (?CarbonInterface $d) => $d?->format('d/m/Y à H:i');

        $etapes = [
            ['cle' => 'demande', 'titre' => $remboursement->origine === 'etudiant' ? 'Demande déposée' : 'Dossier ouvert par le service', 'date' => $date($remboursement->date_demande ?? $remboursement->created_at), 'etat' => 'fait'],
            ['cle' => 'calcul', 'titre' => 'État des lieux de sortie et calcul', 'date' => $date($remboursement->date_calcul), 'etat' => $etat(2)],
            ['cle' => 'validation', 'titre' => 'Vérification et validation', 'date' => $date($remboursement->date_validation), 'etat' => $etat(3)],
            ['cle' => 'confirmation', 'titre' => 'Validation par l’étudiant', 'date' => $date($remboursement->date_confirmation), 'etat' => $etat(4)],
            ['cle' => 'versement', 'titre' => $s === RemboursementCaution::SANS_OBJET ? 'Aucun versement (montant nul)' : 'Versement de la caution', 'date' => $date($remboursement->date_versement), 'etat' => $etat(5)],
        ];
        if ($s === RemboursementCaution::REJETE) {
            $etapes[] = ['cle' => 'rejet', 'titre' => 'Demande rejetée', 'date' => $date($remboursement->date_rejet), 'etat' => 'rejete'];
        }
        if ($s === RemboursementCaution::SANS_OBJET) {
            $etapes[2]['etat'] = 'fait';
            $etapes[3]['etat'] = 'fait';
        }

        return $etapes;
    }

    /** Reçu de remboursement (PDF), disponible une fois la caution versée. */
    public function recu(RemboursementCaution $remboursement, bool $telecharger = true): \Illuminate\Http\Response
    {
        abort_unless($remboursement->statut === RemboursementCaution::VERSE, 404);
        $remboursement->loadMissing(['etudiant', 'decompte', 'demandeSortie.chambre.cite', 'demandeSortie.chambre.batiment', 'paiement']);
        $chambre = $remboursement->demandeSortie?->chambre;
        $pdf = Pdf::loadView('pdf.recu-remboursement-caution', [
            'remboursement' => $remboursement,
            'etudiant' => $remboursement->etudiant,
            'civilite' => $remboursement->etudiant ? app(\App\Services\ParcoursEtudiant::class)->civilite($remboursement->etudiant) : null,
            'logement' => collect([$chambre?->numero_chambre ? 'Chambre '.$chambre->numero_chambre : null, $chambre?->batiment?->name, $chambre?->cite?->name])->filter()->join(' · '),
            'calcul' => $this->calcul($remboursement),
            'mode' => RemboursementCaution::MODES[$remboursement->mode_reglement] ?? ($remboursement->paiement?->methode_label ?? $remboursement->mode_reglement),
            'numeroPaiement' => $remboursement->paiement?->numero_paiement,
        ])->setPaper('a4');
        $fichier = 'recu-remboursement-caution-'.$remboursement->reference.'.pdf';

        return ($telecharger ? $pdf->download($fichier) : $pdf->stream($fichier))->header('Cache-Control', 'private, no-store');
    }
}
