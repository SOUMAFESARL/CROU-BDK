<?php

namespace App\Http\Services;

use App\Models\Caution;
use App\Models\DepartureRequest;
use App\Models\DepartureSettlement;
use App\Models\Etudiant;
use App\Models\Paiement;
use App\Models\RemboursementCaution;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Circuit du remboursement de la caution d'un étudiant qui quitte la cité (docs/notes/remboursement-caution.md) :
 * demande (étudiant ou administration) → état des lieux de sortie et décompte (montant calculé) → validation par le service
 * → validation par l'étudiant (coordonnées de versement) → versement.
 *
 * Le montant dû vient toujours du décompte de sortie (`departure_settlements.caution_a_restituer`, CautionResident),
 * jamais d'une saisie. Le versement enregistre un paiement « caution » au statut `rembourse` et met à jour le décompte,
 * comme l'ancienne action « Restituer la caution » des Départs, qui passe désormais par ce service.
 */
class RemboursementCautionService
{
    /**
     * Crée les dossiers manquants pour les décomptes de sortie établis et rattache le décompte aux demandes qui
     * l'attendaient. Idempotent : appelé à l'ouverture de la liste admin et de l'espace étudiant.
     */
    public function synchroniser(?string $etudiantId = null): void
    {
        $rattaches = RemboursementCaution::whereNotNull('decompte_id')->pluck('decompte_id')->all();
        $decomptes = DepartureSettlement::query()
            ->whereNotNull('demande_sortie_id')
            ->when($etudiantId, fn ($q) => $q->where('etudiant_id', $etudiantId))
            ->when($rattaches, fn ($q) => $q->whereNotIn('id_decompte', $rattaches))
            ->orderBy('created_at')->get();

        foreach ($decomptes as $decompte) {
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
     * Étudiant réadmis sans avoir récupéré sa caution : aucune caution ne lui a été demandée (CautionResident::moisExiges),
     * celle du séjour précédent est reportée sur le nouveau. Son dossier de remboursement est clos « Caution reportée » ;
     * la caution sera comptée au décompte de son prochain départ (CautionResident::disponible).
     */
    private function reporterCautions(?string $etudiantId): void
    {
        $ouverts = RemboursementCaution::with('demandeSortie')
            ->whereIn('statut', [RemboursementCaution::DEMANDE, RemboursementCaution::REJETE, ...RemboursementCaution::OUVERTS])
            ->when($etudiantId, fn ($q) => $q->where('etudiant_id', $etudiantId))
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
     * @return array{sortie: ?DepartureRequest, dossier: ?RemboursementCaution, raison: ?string}
     */
    public function eligibilite(Etudiant $etudiant): array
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
        $raison = match (true) {
            $decompte && $decompte->date_restitution !== null => 'Votre caution a déjà été remboursée.',
            $decompte && (float) $decompte->caution_a_restituer <= 0 => 'Votre décompte de sortie ne laisse aucune caution à rembourser : les retenues couvrent la totalité de la caution.',
            ! $decompte && app(CautionResident::class)->disponible((string) $etudiant->getKey()) <= 0 => 'Aucune caution versée n’a été trouvée à votre nom. Rapprochez-vous du service de l’hébergement.',
            default => null,
        };

        return ['sortie' => $sortie, 'dossier' => $dossier, 'raison' => $raison];
    }

    /**
     * Demande de remboursement déposée par l'étudiant (première demande ou nouvelle demande après un rejet). Le mode
     * n'est pas choisi par l'étudiant : le versement se fait en espèces (RemboursementCaution::MODE_VERSEMENT).
     *
     * @param  array{observations?: ?string}  $donnees
     */
    public function demander(Etudiant $etudiant, array $donnees): RemboursementCaution
    {
        return DB::transaction(function () use ($etudiant, $donnees) {
            Etudiant::whereKey($etudiant->getKey())->lockForUpdate()->first();
            ['sortie' => $sortie, 'dossier' => $dossier, 'raison' => $raison] = $this->eligibilite($etudiant);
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
            $dossier->fill(['statut' => RemboursementCaution::A_CONFIRMER, 'date_validation' => now(), 'valide_par' => $auteurId, 'commentaire_validation' => $commentaire]);
            $dossier->journaliser('valide', $auteur, $commentaire);
            $dossier->save();
        });
    }

    /**
     * Validation du remboursement par l'étudiant, après celle du service : il accepte le montant du décompte, remis en
     * espèces. Le dossier passe « Validé, à verser ».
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
     * suivi `cautions` mis à jour.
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

            return $dossier;
        });
    }

    /** Restitution directe depuis la liste des Départs (ancienne action `settlement.refund`). */
    public function verserDecompte(DepartureSettlement $decompte, ?string $auteur): RemboursementCaution
    {
        $this->synchroniser((string) $decompte->etudiant_id);
        $dossier = RemboursementCaution::where('decompte_id', $decompte->getKey())->first();
        if (! $dossier) {
            throw ValidationException::withMessages(['caution' => 'Aucun montant de caution ne reste à restituer.']);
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
     * Détail du calcul affiché à l'administration et à l'étudiant. Avant l'état des lieux, seule la caution versée
     * (estimation) est connue.
     *
     * @return array{caution: float, estimation: bool, degradations: list<array{libelle: string, montant: float}>, total_retenues: float, a_rembourser: ?float, solde_debiteur: float}
     */
    public function calcul(RemboursementCaution $remboursement): array
    {
        $decompte = $remboursement->decompte;
        if (! $decompte) {
            return [
                'caution' => app(CautionResident::class)->disponible((string) $remboursement->etudiant_id),
                'estimation' => true,
                'degradations' => [],
                'total_retenues' => 0.0,
                'a_rembourser' => null,
                'solde_debiteur' => 0.0,
            ];
        }

        return [
            'caution' => (float) $decompte->caution_disponible,
            'estimation' => false,
            'degradations' => collect($decompte->retenues_degradations ?? [])->map(fn ($r) => [
                'libelle' => trim(collect([$r['piece'] ?? null, $r['element'] ?? null])->filter()->join(' · ').(! empty($r['rule']) ? ' ('.$r['rule'].')' : '')) ?: 'Dégradation',
                'montant' => (float) ($r['amount'] ?? 0),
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
