<?php
namespace App\Http\Services;

use App\Models\{AdmissionDerogation,AssignationChambre,Campagne,DemandeEtudiant,Etudiant};
use App\Repositories\Interfaces\EtudiantRepositoryInterface;
use Illuminate\Support\Facades\{Auth,DB};
use Illuminate\Validation\ValidationException;

class DossierWorkflow
{
    public const LABELS = [
        'brouillon'=>'Brouillon','soumis'=>'Soumis','incomplet'=>'Incomplet','en_etude'=>'En étude',
        'eligible'=>'Recevable','confirme'=>'Admis à loger','pre_attribue'=>'Pré-attribué','accepte'=>'Accepté par l’étudiant',
        'attribue_definitif'=>'Résident','refuse'=>'Refusé','annule'=>'Annulé',
        'expire'=>'Expiré','cloture'=>'Ancien résident',
    ];
    // Pas d'étape « En étude » : l'admin statue directement sur un dossier soumis ; un réexamen ou la
    // réouverture d'un refus ramène le dossier en « Soumis » (en_etude : dossiers de l'ancien parcours).
    public const NEXT = [
        'brouillon'=>['soumis','annule'], 'soumis'=>['incomplet','eligible','refuse','annule','expire'],
        'incomplet'=>['soumis','annule','expire'], 'en_etude'=>['incomplet','eligible','refuse','annule','expire'],
        // La publication de la liste définitive admet à loger (`confirme`) les demandes validées, puis un agent celles de la
        // file d'attente publiée (`ResultatsAdmission`) ;
        // l'attribution depuis « Admis à loger » est définitive (pre_attribue/accepte : dossiers de l'ancien parcours).
        'eligible'=>['confirme','soumis','refuse','annule','expire'],
        'confirme'=>['attribue_definitif','soumis','refuse','annule','expire'],
        'pre_attribue'=>['accepte','refuse','eligible','confirme','annule','expire'],
        'accepte'=>['attribue_definitif','eligible','confirme','annule','expire'],
        // Un refus automatique (barème de scoring) peut être levé directement en « Éligible » par l'admin.
        'attribue_definitif'=>['cloture'], 'refuse'=>['soumis','eligible'], 'annule'=>[], 'expire'=>[], 'cloture'=>[],
    ];
    /** Étapes de l'admission à loger d'une réclamation favorable, selon l'état du dossier (état absent : impossible). */
    public const CHEMINS_RECLAMATION = [
        'soumis'=>['eligible','confirme'], 'en_etude'=>['eligible','confirme'], 'eligible'=>['confirme'],
        'incomplet'=>['soumis','eligible','confirme'], 'refuse'=>['soumis','eligible','confirme'],
    ];
    public function current(string $studentId, string $campaignId): DemandeEtudiant
    {
        return DemandeEtudiant::where('etudiant_id',$studentId)->where('campagne_id',$campaignId)
            ->latest('created_at')->orderByDesc('id_demande')->firstOrFail();
    }
    public function eligible(DemandeEtudiant $request): array
    {
        $student = Etudiant::findOrFail($request->etudiant_id);
        app(DisciplinaryImpactService::class)->verifier($student);
        $student = app(EtudiantRepositoryInterface::class)->findWithRelations($student->getKey());
        $student->setRelation('derniereDemande',$request->load('niveauEtudiantActuel'));
        $campaign = Campagne::findOrFail($request->campagne_id);
        $evaluation = app(EtudiantRepositoryInterface::class)->verifierEligibilite($student,[
            'success'=>true,'data'=>['campagnes'=>collect([$campaign])],
        ]);
        // Seule l'absence de sanction bloquante conditionne l'éligibilité : la validation des documents et
        // les autres critères de campagne (âge, distance, moyenne…) restent indicatifs pour la décision de l'admin.
        $regles = collect($evaluation['regles'] ?? []);
        $sanctionBloquante = $regles->contains(fn ($regle) => ($regle['label'] ?? null) === 'Absence de sanction disciplinaire bloquante'
            && ($regle['ok'] ?? false) !== true);
        if ($regles->isEmpty() || $sanctionBloquante) {
            $exception = AdmissionDerogation::where('demande_id',$request->getKey())->where('status','approved')->latest('decided_at')->first();
            // Une dérogation approuvée (constat de recevabilité vérifié à la décision, `AdmissionDerogationService`)
            // couvre une éligibilité non évaluable, jamais une sanction bloquante.
            if (!$exception || $sanctionBloquante) {
                throw ValidationException::withMessages(['etat_dossier'=>$sanctionBloquante
                    ? 'Le dossier n’est pas éligible : l’étudiant fait l’objet d’une sanction disciplinaire bloquante.'
                    : 'Le dossier n’est pas éligible : l’éligibilité de l’étudiant n’a pas pu être évaluée.']);
            }
            $evaluation['derogation_id']=$exception->getKey();
        }
        return $evaluation;
    }
    public function transition(string $id, string $to, string $kind, ?string $actorId, ?string $reason = null, array $details = [], ?array $admissionPermission = null, bool $fileAttente = false, bool $reclamation = false, bool $derogation = false): DemandeEtudiant
    {
        $result = DB::transaction(function() use($id,$to,$kind,$actorId,$reason,$details,$admissionPermission,$fileAttente,$reclamation,$derogation) {
            $initial=DemandeEtudiant::findOrFail($id);
            $student=Etudiant::whereKey($initial->etudiant_id)->lockForUpdate()->firstOrFail();
            $request=DemandeEtudiant::whereKey($id)->lockForUpdate()->firstOrFail();
            $from=$request->etat_dossier;
            if (!in_array($to,self::NEXT[$from] ?? [],true)) {
                $this->invalid('Transition interdite : '.(self::LABELS[$from] ?? $from).' → '.(self::LABELS[$to] ?? $to).'. Actualisez le dossier.');
            }
            // Admission à loger depuis la file d'attente publiée : réservée à `admettreFileAttente()`.
            abort_if($fileAttente && !($kind==='admin' && $from==='eligible' && $to==='confirme'),403);
            // Réclamation favorable : réservée à `admettreReclamation()`.
            abort_if($reclamation && !($kind==='admin' && in_array($to,['soumis','eligible','confirme'],true)),403);
            // Demande par dérogation placée après la liste provisoire : réservée à `integrerParDerogation()`.
            abort_if($derogation && !(in_array($kind,['admin','systeme'],true) && (in_array($to,['eligible','confirme'],true) || ($to==='soumis' && $from==='refuse' && $kind==='admin'))),403);
            if ($kind==='etudiant') {
                abort_unless((string)$actorId===(string)$student->getKey(),403);
                if ($to==='confirme') $this->invalid('Vous n’avez plus à confirmer votre demande : consultez votre résultat après la publication de la liste définitive.');
                if (!in_array($to,['soumis','accepte','refuse','annule'],true)
                    || ($to==='soumis' && !in_array($from,['brouillon','incomplet'],true))
                    || ($to==='refuse' && !in_array($from,['eligible','pre_attribue'],true))
                    || ($to==='annule' && !in_array($from,['brouillon','soumis','incomplet'],true))) abort(403);
            } elseif ($kind==='admin') {
                $actor=Auth::guard('admin')->user();
                abort_unless($actor && (string)$actor->getKey()===(string)$actorId
                    && ($derogation ? ($actor->hasPermission('hebergement.admissions.derogations.demande') || $actor->hasPermission('hebergement.admissions.derogations.lien')
                        || $actor->hasPermission('hebergement.admissions.derogations.deroger')) : ($fileAttente ? $actor->hasPermission('hebergement.resultats.admettre') : ($reclamation
                        ? $actor->hasPermission('hebergement.reclamations.traiter') && $actor->hasPermission('hebergement.resultats.admettre') : ($admissionPermission !== null
                        ? app(\App\Services\AdmissionPermissions::class)->allows($actor, ...$admissionPermission)
                        : ($actor->hasPermission('admissions.manage') || $actor->hasPermission('hebergement.admissions.validate')
                            || $actor->hasPermission(\App\Services\AdmissionPermissions::slug('dossier', 'decision'))
                            || $actor->hasPermission('hebergement.residents.update')
                            || ($to==='eligible' && app(AdmissionDerogationService::class)->canApprove($actor)
                                && AdmissionDerogation::where('demande_id',$id)->where('status','approved')->where('decided_by',$actorId)->exists())))))),403);
                // L'admin ne soumet pas à la place de l'étudiant : « Soumis » n'est qu'un retour en réexamen.
                if ($to==='accepte' || ($to==='soumis' && !in_array($from,['eligible','confirme','refuse',...($reclamation ? ['incomplet'] : [])],true))
                    || ($to==='confirme' && $from==='eligible' && !$fileAttente && !$reclamation && !$derogation)) abort(403);
                if ($to==='eligible' && $from==='refuse') {
                    if (!app(DecisionAutomatiqueDossier::class)->estRefusAutomatique($id)) {
                        $this->invalid('Seul un refus automatique peut être levé directement : réexaminez d’abord le dossier (retour à « Soumis »).');
                    }
                    // Dérogation au barème : le motif est obligatoire et conservé dans l'historique.
                    if (trim((string)$reason)==='') throw ValidationException::withMessages(['motif'=>'Le motif de la dérogation est obligatoire.']);
                    $reason=DecisionAutomatiqueDossier::PREFIXE_LEVEE.trim((string)$reason);
                }
            } elseif ($kind==='systeme') {
                // « Éligible » : décision automatique du barème, uniquement sur un dossier soumis ;
                // « Admis à loger » : publication de la liste définitive (`ResultatsAdmission`).
                if (!in_array($to,['soumis','eligible','confirme','expire','refuse','annule','cloture'],true)
                    || ($to==='soumis' && !in_array($from,['brouillon','incomplet'],true))
                    || ($to==='eligible' && $from!=='soumis' && !($derogation && $from==='en_etude'))
                    || ($to==='confirme' && $from!=='eligible')) abort(403);
            } else abort(403);
            if (in_array($to,['incomplet','refuse','annule','expire'],true) || ($from==='refuse')) {
                if (trim((string)$reason)==='') $this->invalid('Le motif de cette transition est obligatoire.');
            }
            if (in_array($to,['soumis','en_etude','eligible','confirme','pre_attribue','accepte','attribue_definitif'],true)) {
                $campaign=Campagne::findOrFail($request->campagne_id);
                // La liste définitive peut être publiée, un étudiant de sa file d'attente admis à loger, une demande
                // dont la réclamation est favorable, et une chambre attribuée à un étudiant admis à loger, après la clôture de la campagne.
                $horsCampagne=($to==='confirme' && $kind==='systeme') || $fileAttente || $reclamation || $derogation
                    || ($to==='attribue_definitif' && $from==='confirme' && $kind==='admin');
                if ($campaign->statut!=='active' && !$horsCampagne) $this->invalid('La campagne n’est plus active.');
                if ($to==='soumis' && $kind!=='admin' && $campaign->date_echeance_demande
                    && \Carbon\Carbon::parse($campaign->date_echeance_demande)->endOfDay()->isPast()) {
                    $this->invalid('Le délai de dépôt est dépassé.');
                }
                app(DisciplinaryImpactService::class)->verifier($student);
            }
            if (in_array($to,['eligible','pre_attribue','attribue_definitif'],true) && ($to !== 'eligible' || !in_array($from,['pre_attribue','accepte'],true))) {
                $details['eligibilite']=$this->eligible($request);
            }
            if ($kind === 'etudiant' && ($to==='accepte' || ($to==='refuse' && $from==='pre_attribue'))
                && (string)($details['assignation_id'] ?? '') !== (string)$request->assignation_id) {
                $this->invalid('La proposition a changé. Consultez la chambre proposée avant de répondre.');
            }
            $assignmentId=$details['assignation_id'] ?? $request->assignation_id;
            if (in_array($to,['pre_attribue','accepte','attribue_definitif'],true)) {
                $assignment=AssignationChambre::whereKey($assignmentId)->where('etudiant_id',$student->getKey())
                    ->where('campagne_id',$request->campagne_id)->lockForUpdate()->first();
                if (!$assignment || !in_array($assignment->statut,['en_attente','confirmee'],true)
                    || ($assignment->date_fin && $assignment->date_fin->lte(now()))) $this->invalid('La proposition de chambre est absente, annulée ou expirée.');
                if ($to==='attribue_definitif' && $assignment->statut!=='confirmee') $this->invalid('La chambre doit être confirmée par le service Logement.');
                if (in_array($to,['pre_attribue','accepte'],true) && $assignment->statut!=='en_attente') $this->invalid('Cette proposition n’est plus en attente.');
            }
            if ((in_array($to,['refuse','annule','expire'],true) || (in_array($to,['eligible','confirme'],true) && in_array($from,['pre_attribue','accepte'],true))) && $request->assignation_id) {
                $assignment=AssignationChambre::whereKey($request->assignation_id)->first();
                if ($assignment && $assignment->statut==='confirmee') $this->invalid('Un séjour confirmé doit suivre la procédure de sortie.');
                if ($assignment && $assignment->statut==='en_attente') {
                    app(AllocationChambreService::class)->annulerAssignation($assignment->getKey(),$reason ?: 'Retrait de la proposition avant réexamen.',false);
                }
            }
            if ($to === 'cloture') {
                $assignment = AssignationChambre::whereKey($request->assignation_id)
                    ->where('etudiant_id', $student->getKey())->lockForUpdate()->first();
                $departure = \App\Models\DepartureRequest::where('assignation_id', $request->assignation_id)
                    ->where('etudiant_id', $student->getKey())->where('decision', 'approuvee')
                    ->where('statut', 'cloturee')->with('settlement')->first();
                $settlement = $departure?->settlement;
                $exit = $settlement ? \App\Models\EtatDesLieux::whereKey($settlement->etat_des_lieux_id)
                    ->where('id_etudiant', $student->getKey())->where('id_chambre', $assignment?->chambre_id)
                    ->where('type_etat', 'sortie')->first() : null;
                if (!$assignment || !in_array($assignment->statut, ['annulee','expulsion'], true)
                    || !$assignment->date_fin || !$exit) {
                    $this->invalid('La clôture exige une sortie approuvée, un état des lieux de sortie et un décompte établi selon les paramètres de départ.');
                }
                $details['decompte_id'] = $settlement->getKey();
                $details['etat_des_lieux_id'] = $exit->getKey();
            }
            if ($to === 'accepte') {
                $details['echeance_proposition'] = $assignment->date_fin?->toIso8601String();
                // L'accord reçu dans les délais conserve la réservation jusqu'à la validation finale.
                $assignment->update(['date_fin'=>null]);
            }
            $legacy=match($to) {
                'eligible','confirme','pre_attribue','accepte'=>'En_verification',
                'attribue_definitif','cloture'=>'Acceptée',
                'refuse','annule','expire'=>'Refusée', default=>'En_attente',
            };
            $changes=['etat_dossier'=>$to,'statut_demande'=>$legacy,'updated_at'=>now()];
            if (in_array($to,['pre_attribue','attribue_definitif'],true)) $changes['assignation_id']=$assignmentId;
            if (in_array($to,['eligible','confirme'],true)) $changes['assignation_id']=null;
            DB::table($request->getTable())->where('id_demande',$id)->update($changes);
            $details['auteur_nom'] = $kind === 'admin' ? Auth::guard('admin')->user()?->name
                : ($kind === 'etudiant' ? $student->name : 'Traitement automatique');
            DB::table('dossier_transitions')->insert([
                'demande_id'=>$id,'ancien_etat'=>$from,'nouvel_etat'=>$to,'acteur_type'=>$kind,
                'acteur_id'=>$actorId,'motif'=>$reason,'details'=>json_encode($details,JSON_UNESCAPED_UNICODE),'created_at'=>now(),
            ]);
            $latest=DemandeEtudiant::where('etudiant_id',$student->getKey())->latest('created_at')->orderByDesc('id_demande')->value('id_demande');
            if ($latest===$id) {
                $student->update(['statut_inscription'=>match($to) {
                    // Éligible : en attente de la publication ; confirmé : « Admis à loger » (paiement puis attribution).
                    'eligible'=>'en_attente','confirme','pre_attribue','accepte'=>'en_verification',
                    'attribue_definitif'=>'residents','refuse','annule','expire'=>'annuler',
                    'cloture'=>'archivee',default=>'demande',
                }]);
            }
            // Soumission par l'étudiant : éligibilité ou refus automatique selon le barème de la campagne.
            if ($to==='soumis' && $kind==='etudiant') {
                DB::afterCommit(fn () => app(DecisionAutomatiqueDossier::class)->decider($id));
            }
            if ($to === 'attribue_definitif') {
                app(CompteEtudiant::class)->rouvrirApresAttribution($student);
                app(\App\Services\AdmissionResultDiffusion::class)->prepareAfterAssignment($request, $student);
            }
            return $request->fresh();
        },3);
        return $to==='soumis' && DB::transactionLevel()===0 ? $result->fresh() : $result;
    }
    public function admin(string $id,string $to,?string $reason=null,array $details=[],?array $admissionPermission=null): DemandeEtudiant
    {
        return $this->transition($id,$to,'admin',Auth::guard('admin')->id(),$reason,$details,$admissionPermission);
    }
    /** Admission à loger, par un agent, d'une demande de la file d'attente publiée (contrôles : `ResultatsAdmission::admettre`). */
    public function admettreFileAttente(string $id): DemandeEtudiant
    {
        return $this->transition($id,'confirme','admin',Auth::guard('admin')->id(),'Admis à loger depuis la file d’attente.',['file_attente'=>true],null,true);
    }
    /**
     * Place une demande dérogée selon le niveau atteint par son volet (`DemandeParDerogation`) : `commission` (liste
     * approuvée, pas encore publiée) → « Recevable » ; `publiee` (liste définitive publiée) → « Recevable » puis « Admis à
     * loger », même si la campagne est terminée. Chaque étape est tracée avec le motif de la dérogation ; une sanction
     * bloquante l'empêche. Agent connecté : transition « admin » ; lien envoyé à l'étudiant : transition « systeme ».
     */
    public function integrerParDerogation(string $id, string $etape, string $motif): DemandeEtudiant
    {
        return DB::transaction(function () use ($id, $etape, $motif) {
            $request = DemandeEtudiant::whereKey($id)->lockForUpdate()->firstOrFail();
            $etapes = match ($etape) {
                'commission' => ['eligible'],
                'publiee' => ['eligible', 'confirme'],
                default => [],
            };
            // Demande refusée par un agent (bouton « Déroger ») : d'abord rouverte en « Soumis ».
            if ($etapes !== [] && $request->etat_dossier === 'refuse') {
                array_unshift($etapes, 'soumis');
            }
            $agent = Auth::guard('admin')->id();
            foreach ($etapes as $etat) {
                // Étape déjà atteinte (ou dépassée) : rien à faire.
                $atteints = Eligibilite\RecevabiliteDemandes::ETATS_ADMIS;
                if ($etat !== 'soumis' && in_array($request->etat_dossier, $etat === 'eligible' ? ['eligible', ...$atteints] : $atteints, true)) {
                    continue;
                }
                $request = $this->transition($id, $etat, $agent ? 'admin' : 'systeme', $agent ? (string) $agent : null, 'Dérogation : '.$motif,
                    ['derogation' => true], null, false, false, true);
            }
            return $request;
        }, 3);
    }
    /**
     * Admission à loger d'une demande dont la réclamation est favorable (contrôles : `ResultatsAdmission::admettreReclamation`) :
     * chaque étape jusqu'à « Admis à loger » est tracée dans l'historique du dossier, avec la réclamation en motif.
     */
    public function admettreReclamation(string $id, string $motif): DemandeEtudiant
    {
        return DB::transaction(function () use ($id, $motif) {
            $request = DemandeEtudiant::whereKey($id)->lockForUpdate()->firstOrFail();
            $etapes = self::CHEMINS_RECLAMATION[$request->etat_dossier] ?? null;
            if ($etapes === null) {
                $this->invalid('Le dossier est « '.(self::LABELS[$request->etat_dossier] ?? $request->etat_dossier).' » : il ne peut pas être admis à loger.');
            }
            foreach ($etapes as $etape) {
                $request = $this->transition($id, $etape, 'admin', Auth::guard('admin')->id(), $motif, ['reclamation' => true], null, false, true);
            }
            return $request;
        }, 3);
    }
    public function legacy(string $id,string $status,?string $reason): void
    {
        $request=DemandeEtudiant::findOrFail($id);
        $target=match(mb_strtolower($status)) {
            'refusée','refusee','rejetee'=>'refuse', 'annulee','annuler'=>'annule',
            'acceptée','acceptee','validee'=>'attribue_definitif',
            'en_verification'=>'eligible', 'en_cours'=>'soumis',
            'en_attente'=>'soumis', default=>null,
        };
        if (!$target) $this->invalid('Statut inconnu.');
        // L'évaluation automatique ne constitue pas une nouvelle soumission.
        if ($target==='soumis' && $request->etat_dossier==='soumis') return;
        $this->transition($id,$target,Auth::guard('admin')->check()?'admin':'systeme',Auth::guard('admin')->id(),$reason);
    }
    public function admissionDirecte(DemandeEtudiant $dossier, \App\Models\Chambre $room, Campagne $campaign, ?int $bed = null, ?bool $nouveauResident = null, bool $notifierImmediatement = true): string
    {
        return DB::transaction(function () use ($dossier, $room, $campaign, $bed, $nouveauResident, $notifierImmediatement) {
            $student = Etudiant::whereKey($dossier->etudiant_id)->lockForUpdate()->firstOrFail();
            $dossier = DemandeEtudiant::whereKey($dossier->getKey())->lockForUpdate()->firstOrFail();
            if ($dossier->campagne_id !== $campaign->getKey() || $campaign->statut !== 'active') {
                $this->invalid('La campagne doit être active et correspondre au dossier.');
            }
            if (!in_array($dossier->etat_dossier, ['soumis', 'brouillon'], true)
                || AssignationChambre::where('etudiant_id', $student->getKey())->mobilisantPlace()->exists()) {
                $this->invalid('Cet étudiant possède déjà un dossier traité ou une chambre occupée ou réservée.');
            }
            $rules = app(AttributionRules::class);
            $room = $rules->verrouillerChambre($room->getKey());
            // Le contrôle du logement et la réservation du lit restent communs aux admissions directes.
            $rules->verifier($student, $room, $campaign, null, false);
            $assignment = new AssignationChambre([
                'etudiant_id' => $student->getKey(), 'chambre_id' => $room->getKey(),
                'campagne_id' => $campaign->getKey(),
                'lit_id' => app(LitService::class)->choisir($room, $bed)->getKey(),
                'statut' => 'confirmee', 'type_assignation' => 'manuelle',
                'date_assignation' => $dossier->date_demande ?? now(), 'date_fin' => null,
            ]);
            if ($nouveauResident !== null) {
                $conditions = app(Eligibilite\CriteresCampagne::class)
                    ->conditionsFinancieres($campaign, $nouveauResident ? 'admission' : 'readmission');
                if (!$nouveauResident) {
                    // Réadmission : pas de caution si l'étudiant n'a pas récupéré la sienne, sinon celle du volet réadmission.
                    $conditions['caution_mois'] = app(CautionResident::class)
                        ->moisExiges('readmission', $conditions['caution_mois'], (string) $student->getKey());
                }
                $assignment->conditionsAdmissionDirecte = $conditions;
            }
            $assignment->save();
            if ($nouveauResident !== null) {
                $loyer = app(LoyerService::class)->genererLoyerPourAssignation($assignment);
                app(PaiementAdmissionDirecte::class)->enregistrer($assignment, $loyer, $conditions['avance_mois']);
            }
            DB::table($dossier->getTable())->where('id_demande', $dossier->getKey())->update([
                'etat_dossier' => 'attribue_definitif', 'statut_demande' => 'Acceptée',
                'assignation_id' => $assignment->getKey(), 'updated_at' => now(),
            ]);
            $student->update([
                'statut_inscription' => 'residents', 'is_validation' => true,
                'date_validation' => now(), 'users_validation' => Auth::guard('admin')->id(),
            ]);
            app(CompteEtudiant::class)->rouvrirApresAttribution($student);
            $activationCompte = $nouveauResident !== null && blank($student->getRawOriginal('password'));
            $motDePasseTemporaire = $activationCompte ? \Illuminate\Support\Str::password(16, symbols: false) : null;
            if ($motDePasseTemporaire !== null) {
                $student->forceFill([
                    'password' => \Illuminate\Support\Facades\Hash::make($motDePasseTemporaire),
                ])->save();
            }
            DB::table('dossier_transitions')->insert([
                'demande_id' => $dossier->getKey(), 'ancien_etat' => $dossier->etat_dossier,
                'nouvel_etat' => 'attribue_definitif', 'acteur_type' => 'admin',
                'acteur_id' => Auth::guard('admin')->id(),
                'motif' => $nouveauResident
                    ? 'Admission directe d’un nouveau résident.'
                    : 'Régularisation administrative d’un étudiant déjà logé.',
                'details' => json_encode(['admission_directe' => true, 'nouveau_resident' => (bool) $nouveauResident, 'activation_compte' => $activationCompte, 'assignation_id' => $assignment->getKey(),
                    'auteur_nom' => Auth::guard('admin')->user()?->name], JSON_UNESCAPED_UNICODE),
                'created_at' => now(),
            ]);
            $room->actualiserOccupation();

            if ($nouveauResident !== null) {
                $diffusion = app(\App\Services\AdmissionResultDiffusion::class);
                $deliveryId = $diffusion->prepareDirect($dossier, $student, $motDePasseTemporaire);
                if ($notifierImmediatement) {
                    DB::afterCommit(fn () => app()->terminating(fn () => rescue(
                        fn () => $diffusion->sendPending(1, $deliveryId),
                    )));
                }
            }

            return 'attribue_definitif';
        }, 3);
    }
    private function invalid(string $message): never {
        throw ValidationException::withMessages(['etat_dossier'=>$message]);
    }
}
