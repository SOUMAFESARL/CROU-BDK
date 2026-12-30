<?php

namespace Tests\Feature;

use App\Http\Services\AllocationChambreService;
use App\Http\Services\AttributionRules;
use App\Models\AssignationChambre;
use App\Models\Campagne;
use App\Models\Chambre;
use App\Models\Etudiant;
use App\Repositories\AssignationChambreRepository;
use App\Repositories\Interfaces\ChambreRepositoryInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Mockery;
use Tests\TestCase;

class DossierWorkflowTest extends \Tests\Support\DossierTestCase
{
    public function test_full_cycle_requires_the_published_list_before_definitive_allocation(): void
    {
        $dossier=$this->dossier('student',true);
        $this->assertSame('brouillon',$dossier->etat_dossier);
        $this->workflow->transition($dossier->getKey(),'soumis','etudiant','student');
        $this->workflow->admin($dossier->getKey(),'incomplet','Certificat à fournir.');
        $this->workflow->transition($dossier->getKey(),'soumis','etudiant','student','Certificat ajouté.');
        $this->workflow->admin($dossier->getKey(),'eligible');
        // Éligible : liste « En attente » tant que la liste définitive n'est pas publiée.
        $this->assertSame('en_attente',Etudiant::findOrFail('student')->statut_inscription);
        try {
            $this->service->allocateChambre(Etudiant::findOrFail('student'),Campagne::findOrFail('campaign'),Chambre::findOrFail('room'));
            $this->fail('Attribution avant la publication');
        } catch (ValidationException $e) { $this->assertArrayHasKey('etat_dossier',$e->errors()); }
        $this->assertDatabaseCount('assignation_chambres',0);
        $this->confirm();
        // Admis à loger : prêt pour l'attribution.
        $this->assertSame('confirme',$dossier->fresh()->etat_dossier);
        $this->assertSame('en_verification',Etudiant::findOrFail('student')->statut_inscription);
        $assignment=$this->allocate();
        $this->assertSame('attribue_definitif',$dossier->fresh()->etat_dossier);
        $this->assertSame($assignment->getKey(),$dossier->fresh()->assignation_id);
        $this->assertSame('confirmee',$assignment->fresh()->statut);
        $this->assertNull($assignment->fresh()->date_fin);
        $this->assertSame('residents',Etudiant::findOrFail('student')->statut_inscription);
        $this->assertSame(['brouillon','soumis','incomplet','soumis','eligible','confirme','attribue_definitif'],
            $dossier->transitions()->pluck('nouvel_etat')->all());
        $this->assertDatabaseHas('dossier_transitions',['demande_id'=>$dossier->getKey(),'nouvel_etat'=>'confirme','acteur_type'=>'systeme']);
    }
    public function test_neither_the_student_nor_an_agent_can_confirm_an_eligible_dossier(): void
    {
        $dossier=$this->eligibleRequest();
        try {$this->workflow->transition($dossier->getKey(),'confirme','etudiant','other');$this->fail('Autre étudiant autorisé');}
        catch(\Symfony\Component\HttpKernel\Exception\HttpException $e) {$this->assertSame(403,$e->getStatusCode());}
        try {$this->workflow->transition($dossier->getKey(),'confirme','etudiant','student');$this->fail('Étudiant autorisé');}
        catch(ValidationException $e) {$this->assertArrayHasKey('etat_dossier',$e->errors());}
        try {$this->workflow->admin($dossier->getKey(),'confirme');$this->fail('Agent autorisé');}
        catch(\Symfony\Component\HttpKernel\Exception\HttpException $e) {$this->assertSame(403,$e->getStatusCode());}
        $this->assertSame('eligible',$dossier->fresh()->etat_dossier);
    }
    public function test_student_refusal_of_an_eligible_dossier_requires_a_reason_and_rejects_it(): void
    {
        $dossier=$this->eligibleRequest();
        try {$this->workflow->transition($dossier->getKey(),'refuse','etudiant','student');$this->fail('Motif omis');}
        catch(ValidationException $e) {$this->assertSame('eligible',$dossier->fresh()->etat_dossier);}
        $this->workflow->transition($dossier->getKey(),'refuse','etudiant','student','Je ne souhaite plus être logé.');
        $this->assertSame('refuse',$dossier->fresh()->etat_dossier);
        // Liste « Demandes rejetées ».
        $this->assertSame('annuler',Etudiant::findOrFail('student')->statut_inscription);
        $this->assertDatabaseCount('assignation_chambres',0);
    }
    public function test_publication_admits_to_housing_even_once_the_campaign_is_closed(): void
    {
        $dossier=$this->eligibleRequest();
        DB::table('campagne')->update(['statut'=>'terminer']);
        $this->confirm();
        $this->assertSame('confirme',$dossier->fresh()->etat_dossier);
    }
    public function test_room_can_be_allocated_once_the_campaign_is_closed(): void
    {
        $dossier=$this->eligibleRequest();$this->confirm();
        DB::table('campagne')->update(['statut'=>'terminer']);
        $assignment=$this->allocate();
        $this->assertSame('confirmee',$assignment->fresh()->statut);
        $this->assertSame('attribue_definitif',$dossier->fresh()->etat_dossier);
        $this->assertSame('residents',Etudiant::findOrFail('student')->statut_inscription);
    }
    public function test_student_space_no_longer_confirms_an_eligible_dossier(): void
    {
        $dossier=$this->eligibleRequest();
        $this->actingAs(Etudiant::findOrFail('student'),'etudiant');
        $service=app(\App\Http\Services\EtudiantService::class);
        $refus=$service->validerDemandeEtudiant('student',['action'=>'refuser'],$dossier->getKey());
        $this->assertFalse($refus['success']);
        $this->assertSame('eligible',$dossier->fresh()->etat_dossier);
        $this->assertFalse($service->validerDemandeEtudiant('student',['action'=>'accepter'],$dossier->getKey())['success']);
        $this->assertSame('eligible',$dossier->fresh()->etat_dossier);
    }
    public function test_student_menu_is_limited_to_the_dashboard_only_until_the_first_room(): void
    {
        // Lue par NouvelleDemandeService::estDejaResident.
        Schema::create('departure_requests',function(Blueprint $t){$t->id();$t->string('etudiant_id');$t->string('statut');});
        $dossier=$this->eligibleRequest();$this->confirm();
        $this->actingAs(Etudiant::findOrFail('student'),'etudiant');
        $libelles=function(){
            $requete=\Illuminate\Http\Request::create('/etudiant/dashboard');
            $requete->setUserResolver(fn($guard=null)=>auth($guard)->user());
            return collect(app(\App\Services\EtudiantMenu::class)->groupes($requete))->flatMap(fn($groupe)=>array_column($groupe['items'],'label'))->all();
        };
        $this->assertSame(['Tableau de bord'],$libelles());
        $assignment=$this->allocate();
        $this->assertContains('Ma chambre',$libelles());

        // État des lieux de sortie : l'ancien résident garde le menu complet pour demander sa réadmission…
        DB::table('assignation_chambres')->where('id_assignation',$assignment->getKey())->update(['statut'=>'annulee','date_fin'=>now()]);
        DB::table('demande')->where('id_demande',$dossier->getKey())->update(['etat_dossier'=>'cloture']);
        DB::table('departure_requests')->insert(['etudiant_id'=>'student','statut'=>'cloturee']);
        DB::table('etudiants')->where('id_etudiant','student')->update(['statut_inscription'=>'archivee']);
        foreach(['Ma chambre','Réadmission','Demandes'] as $entree) $this->assertContains($entree,$libelles());
        // … et le conserve une fois la demande de réadmission déposée.
        DB::table('etudiants')->where('id_etudiant','student')->update(['statut_inscription'=>'demande']);
        $this->assertContains('Réadmission',$libelles());
    }
    public function test_allocation_rechecks_eligibility_atomically(): void
    {
        $dossier=$this->eligibleRequest();$this->confirm();
        $this->evaluation['eligible']=false;$this->evaluation['regles'][1]=['label'=>'Absence de sanction disciplinaire bloquante','ok'=>false];
        try {$this->allocate();$this->fail('Critères ignorés');}
        catch(ValidationException $e) {
            $this->assertSame('confirme',$dossier->fresh()->etat_dossier);
            $this->assertDatabaseCount('assignation_chambres',0);
            $this->assertSame('en_verification',Etudiant::findOrFail('student')->statut_inscription);
        }
    }
    public function test_incomplete_and_refused_decisions_require_reasons(): void
    {
        $dossier=$this->dossier();
        foreach(['incomplet','refuse'] as $state) {
            try { $this->workflow->admin($dossier->getKey(),$state); $this->fail('Motif omis'); }
            catch(ValidationException $e) { $this->assertSame('soumis',$dossier->fresh()->etat_dossier); }
        }
        $this->assertDatabaseCount('dossier_transitions',1);
    }
    public function test_stages_cannot_be_skipped_or_written_directly(): void
    {
        $dossier=$this->dossier();
        try {$this->workflow->admin($dossier->getKey(),'confirme');$this->fail('Confirmation ignorée');}
        catch(ValidationException $e) {$this->assertSame('soumis',$dossier->fresh()->etat_dossier);}
        $this->expectException(ValidationException::class);
        $dossier->update(['statut_demande'=>'Acceptée','etat_dossier'=>'attribue_definitif']);
    }
    public function test_student_cannot_accept_someone_elses_proposal(): void
    {
        $dossier=$this->eligibleRequest();$assignment=$this->reserver();
        try {$this->workflow->transition($dossier->getKey(),'accepte','etudiant','other',null,['assignation_id'=>$assignment->getKey()]);$this->fail('Autre étudiant autorisé');}
        catch(\Symfony\Component\HttpKernel\Exception\HttpException $e) {$this->assertSame(403,$e->getStatusCode());}
        $this->assertSame('pre_attribue',$dossier->fresh()->etat_dossier);
    }
    public function test_admin_cannot_accept_in_place_of_student(): void
    {
        $dossier=$this->eligibleRequest();$assignment=$this->reserver();
        try {$this->workflow->admin($dossier->getKey(),'accepte');$this->fail('Agent accepté');}
        catch(\Symfony\Component\HttpKernel\Exception\HttpException $e) {$this->assertSame(403,$e->getStatusCode());}
        $this->assertSame('pre_attribue',$dossier->fresh()->etat_dossier);
    }
    public function test_failed_eligibility_keeps_the_request_under_review(): void
    {
        $dossier=$this->dossier();
        $this->evaluation['eligible']=false;$this->evaluation['regles'][1]=['label'=>'Absence de sanction disciplinaire bloquante','ok'=>false];
        try {$this->workflow->admin($dossier->getKey(),'eligible');$this->fail('Inéligible admis');}
        catch(ValidationException $e) {$this->assertSame('soumis',$dossier->fresh()->etat_dossier);}
        $this->assertDatabaseCount('assignation_chambres',0);
    }
    public function test_reexamination_returns_to_submitted_without_letting_the_student_resubmit(): void
    {
        $dossier=$this->dossier();
        // L'admin ne resoumet pas un dossier incomplet à la place de l'étudiant.
        $this->workflow->admin($dossier->getKey(),'incomplet','Certificat à fournir.');
        try {$this->workflow->admin($dossier->getKey(),'soumis');$this->fail('Soumission par l’admin');}
        catch(\Symfony\Component\HttpKernel\Exception\HttpException $e) {$this->assertSame(403,$e->getStatusCode());}
        $this->workflow->transition($dossier->getKey(),'soumis','etudiant','student','Certificat ajouté.');
        $this->workflow->admin($dossier->getKey(),'refuse','Pièces falsifiées.');
        try {$this->workflow->transition($dossier->getKey(),'soumis','etudiant','student');$this->fail('Resoumission d’un refus');}
        catch(\Symfony\Component\HttpKernel\Exception\HttpException $e) {$this->assertSame(403,$e->getStatusCode());}
        try {$this->workflow->admin($dossier->getKey(),'soumis');$this->fail('Réouverture sans motif');}
        catch(ValidationException $e) {$this->assertSame('refuse',$dossier->fresh()->etat_dossier);}
        $this->workflow->admin($dossier->getKey(),'soumis','Erreur de saisie.');
        $this->assertSame('soumis',$dossier->fresh()->etat_dossier);
        $this->workflow->admin($dossier->getKey(),'eligible');
        $this->assertSame('eligible',$dossier->fresh()->etat_dossier);
    }
    public function test_refusal_releases_the_proposal_and_is_audited(): void
    {
        $dossier=$this->eligibleRequest();$assignment=$this->reserver();
        $this->workflow->transition($dossier->getKey(),'refuse','etudiant','student','Je refuse cette chambre.',
            ['assignation_id'=>$assignment->getKey()]);
        $this->assertSame('annulee',$assignment->fresh()->statut);
        $this->assertSame('refuse',$dossier->fresh()->etat_dossier);
        $this->assertSame(1,Chambre::findOrFail('room')->getNombrePlacesDisponibles());
    }
    public function test_expired_proposal_cannot_be_accepted(): void
    {
        $dossier=$this->eligibleRequest();$assignment=$this->reserver();
        $assignment->update(['date_fin'=>now()->subMinute()]);
        $this->expectException(ValidationException::class);
        $this->accept($dossier,$assignment);
    }
    public function test_closed_campaign_cannot_receive_a_draft(): void
    {
        $dossier=$this->dossier('student',true);DB::table('campagne')->update(['statut'=>'terminer']);
        $this->expectException(ValidationException::class);
        $this->workflow->transition($dossier->getKey(),'soumis','etudiant','student');
    }
    public function test_expiry_never_changes_a_final_assignment(): void
    {
        $dossier=$this->eligibleRequest();$this->allocate();
        $this->expectException(ValidationException::class);
        $this->workflow->transition($dossier->getKey(),'expire','systeme',null,'Campagne terminée.');
    }
    /** Compte suspendu au remboursement de la caution : rouvert dès qu'une chambre est attribuée ; jamais celui suspendu par un agent. */
    public function test_new_room_reopens_an_account_suspended_after_the_deposit_refund(): void
    {
        (require database_path('migrations/2026_12_30_000001_add_motif_suspension_to_etudiants.php'))->up();
        $compte=fn(string $id)=>(array)DB::table('etudiants')->where('id_etudiant',$id)->first(['statut','motif_suspension']);
        DB::table('etudiants')->where('id_etudiant','student')->update(['statut'=>0,'motif_suspension'=>'caution_remboursee']);
        $this->eligibleRequest();
        $this->confirm();
        $this->assertEquals(['statut'=>0,'motif_suspension'=>'caution_remboursee'],$compte('student'));
        $this->allocate();
        $this->assertEquals(['statut'=>1,'motif_suspension'=>null],$compte('student'));
    }
    public function test_direct_admission_reopens_only_an_automatic_suspension(): void
    {
        (require database_path('migrations/2026_12_30_000001_add_motif_suspension_to_etudiants.php'))->up();
        Schema::table('etudiants', function (Blueprint $t) {
            $t->boolean('is_validation')->default(false);
            $t->timestamp('date_validation')->nullable();
            $t->string('users_validation')->nullable();
        });
        DB::table('chambre')->where('id_chambre','room')->update(['capacite_max'=>2]);
        DB::table('etudiants')->where('id_etudiant','student')->update(['statut'=>0,'motif_suspension'=>'caution_remboursee']);
        DB::table('etudiants')->where('id_etudiant','other')->update(['statut'=>0]);
        foreach (['student'=>1,'other'=>0] as $id=>$statut) {
            $this->workflow->admissionDirecte($this->dossier($id),Chambre::findOrFail('room'),Campagne::findOrFail('campaign'));
            $this->assertEquals($statut,DB::table('etudiants')->where('id_etudiant',$id)->value('statut'));
            $this->assertNull(DB::table('etudiants')->where('id_etudiant',$id)->value('motif_suspension'));
        }
    }
    public function test_direct_admission_confirms_existing_resident_without_academic_eligibility(): void
    {
        \Illuminate\Support\Facades\Schema::table('etudiants', function (\Illuminate\Database\Schema\Blueprint $t) {
            $t->boolean('is_validation')->default(false);
            $t->timestamp('date_validation')->nullable();
            $t->string('users_validation')->nullable();
        });
        $dossier=$this->dossier();$this->evaluation['eligible']=false;
        $dossier->update(['date_demande'=>'2025-10-01']);
        $state=$this->workflow->admissionDirecte($dossier,Chambre::findOrFail('room'),Campagne::findOrFail('campaign'),1);
        $this->assertSame('attribue_definitif',$state);
        $assignment=AssignationChambre::firstOrFail();
        $this->assertSame('confirmee',$assignment->statut);
        $this->assertNull($assignment->date_fin);
        $this->assertSame('2025-10-01',$assignment->date_assignation->format('Y-m-d'));
        $this->assertSame(1,$assignment->lit->numero);
        $this->assertSame('Acceptée',$dossier->fresh()->statut_demande);
        $this->assertSame($assignment->getKey(),$dossier->fresh()->assignation_id);
        $this->assertSame('residents',Etudiant::findOrFail('student')->statut_inscription);
        $this->assertTrue(Etudiant::findOrFail('student')->is_validation);
        $this->assertSame(1,Chambre::findOrFail('room')->occupants_actuels);
        $this->assertDatabaseHas('dossier_transitions',['nouvel_etat'=>'attribue_definitif']);
        $this->assertDatabaseMissing('dossier_transitions',['nouvel_etat'=>'accepte']);
        try {
            $this->workflow->admissionDirecte($this->dossier('other'),Chambre::findOrFail('room'),Campagne::findOrFail('campaign'));
            $this->fail('A full room cannot receive another resident.');
        } catch (ValidationException $e) {
            $this->assertDatabaseCount('assignation_chambres',1);
            $this->assertSame('soumis',\App\Models\DemandeEtudiant::where('etudiant_id','other')->firstOrFail()->etat_dossier);
        }
    }
    public function test_http_transition_checks_actor_permission_and_owner(): void
    {
        $dossier=$this->dossier();
        $this->postJson(route('admin.dossiers.transition',$dossier),['etat'=>'incomplet','motif'=>'Pièce manquante.'])->assertOk()->assertJsonPath('data.etat_dossier','incomplet');
        $student=Etudiant::findOrFail('other');$this->actingAs($student,'etudiant');
        $this->postJson(route('etudiants.dossiers.transition',$dossier),['etat'=>'soumis'])->assertForbidden();
    }
    public function test_student_cannot_cancel_their_own_dossier_from_the_web(): void
    {
        $dossier=$this->dossier();
        $this->actingAs(Etudiant::findOrFail('student'),'etudiant')
            ->postJson(route('etudiants.dossiers.transition',$dossier),['etat'=>'annule','motif'=>'Test'])->assertForbidden();
        $this->assertSame('soumis',$dossier->fresh()->etat_dossier);
    }
    public function test_replaying_a_transition_does_not_duplicate_the_audit(): void
    {
        $dossier=$this->eligibleRequest();$assignment=$this->reserver();$this->accept($dossier,$assignment);
        $count=$dossier->transitions()->count();
        try {$this->accept($dossier,$assignment);$this->fail('Double acceptation');}
        catch(ValidationException $e) {$this->assertSame($count,$dossier->transitions()->count());}
    }

    public function test_returning_to_eligibility_releases_the_previous_proposal(): void
    {
        $dossier=$this->eligibleRequest();$assignment=$this->reserver();
        $this->workflow->admin($dossier->getKey(),'eligible','Reprendre la recherche de chambre.');
        $this->assertNull($dossier->fresh()->assignation_id);
        $this->assertSame('annulee',$assignment->fresh()->statut);
        $this->assertSame(1,Chambre::findOrFail('room')->getNombrePlacesDisponibles());
    }
    public function test_final_confirmation_rechecks_eligibility_atomically(): void
    {
        $dossier=$this->eligibleRequest();$assignment=$this->reserver();$this->accept($dossier,$assignment);
        $this->evaluation['eligible']=false;$this->evaluation['regles'][1]=['label'=>'Absence de sanction disciplinaire bloquante','ok'=>false];
        try {$this->service->confirmerAssignation($assignment->getKey());$this->fail('Critères ignorés');}
        catch(ValidationException $e) {
            $this->assertSame('accepte',$dossier->fresh()->etat_dossier);
            $this->assertSame('en_attente',$assignment->fresh()->statut);
            $this->assertSame('en_verification',Etudiant::findOrFail('student')->statut_inscription);
        }
    }
    public function test_confirmed_stay_cannot_be_cancelled_outside_departure_process(): void
    {
        $dossier=$this->eligibleRequest();$assignment=$this->allocate();
        try {$this->service->annulerAssignation($assignment->getKey());$this->fail('Séjour annulé');}
        catch(ValidationException $e) {
            $this->assertSame('attribue_definitif',$dossier->fresh()->etat_dossier);
            $this->assertSame('confirmee',$assignment->fresh()->statut);
        }
    }
    public function test_migration_preserves_existing_assignments_without_fabricating_acceptance(): void
    {
        $migration=require database_path('migrations/2026_09_23_000006_create_dossier_workflow.php');
        $migration->down();
        foreach(['student'=>'confirmee','other'=>'en_attente'] as $student=>$status) {
            DB::table('demande')->insert(['id_demande'=>$student,'etudiant_id'=>$student,'campagne_id'=>'campaign',
                'statut_demande'=>'Acceptée','created_at'=>now()]);
            DB::table('assignation_chambres')->insert(['id_assignation'=>$student,'etudiant_id'=>$student,
                'chambre_id'=>'room','campagne_id'=>'campaign','statut'=>$status,'date_assignation'=>now()]);
        }
        $migration->up();
        $this->assertDatabaseHas('demande',['id_demande'=>'student','etat_dossier'=>'attribue_definitif','assignation_id'=>'student']);
        $this->assertDatabaseHas('demande',['id_demande'=>'other','etat_dossier'=>'pre_attribue','assignation_id'=>'other']);
        $this->assertSame(2,DB::table('dossier_transitions')->where('acteur_type','reprise')->count());
        $this->assertDatabaseMissing('dossier_transitions',['nouvel_etat'=>'accepte']);
    }
    public function test_api_acceptance_uses_authenticated_owner_and_current_proposal(): void
    {
        (require database_path('migrations/2026_08_27_100000_create_student_api_tokens_table.php'))->up();
        DB::table('etudiants')->update(['statut'=>1]);
        $token=\App\Models\StudentApiToken::create(['etudiant_id'=>'student','token_hash'=>hash('sha256','owner-token'),'expires_at'=>now()->addHour()]);
        $dossier=$this->eligibleRequest();$assignment=$this->reserver();
        $url='/api/V1/dossiers/'.$dossier->getKey();
        $this->getJson($url)->assertUnauthorized();
        $this->withToken('owner-token')->getJson($url)->assertOk()->assertJsonPath('data.etat_dossier','pre_attribue');
        $this->withToken('owner-token')->postJson($url.'/transition',['etat'=>'accepte'])->assertUnprocessable();
        $this->withToken('owner-token')->postJson($url.'/transition',['etat'=>'accepte','assignation_id'=>$assignment->getKey()])
            ->assertOk()->assertJsonPath('data.etat_dossier','accepte');
        $this->assertSame('en_attente',$assignment->fresh()->statut);
        $other=$this->dossier('other');
        $this->withToken('owner-token')->getJson('/api/V1/dossiers/'.$other->getKey())->assertForbidden();
    }
    public function test_tracking_panel_displays_proposal_and_history(): void
    {
        $dossier=$this->eligibleRequest();$assignment=$this->reserver();
        $this->view('dossier-cycle',['dossier'=>$dossier->fresh(),'mode'=>'student'])
            ->assertSee('Pré-attribué')->assertSee('room')->assertSee('Historique du dossier')
            ->assertSee($assignment->getKey());
    }
    public function test_admin_without_admission_permission_cannot_advance_dossier(): void
    {
        $dossier=$this->dossier();
        $actor=Mockery::mock(\App\Models\User::class)->makePartial();
        $actor->fill(['id_user'=>'observer']);
        $actor->shouldReceive('hasPermission')->andReturn(false);
        $this->actingAs($actor,'admin');
        $this->postJson(route('admin.dossiers.transition',$dossier),['etat'=>'incomplet','motif'=>'Pièce manquante.'])->assertForbidden();
        $this->assertSame('soumis',$dossier->fresh()->etat_dossier);
    }
    public function test_no_credentials_are_sent_when_the_request_becomes_eligible_or_admitted(): void
    {
        Schema::table('etudiants', function (Blueprint $t) { $t->string('email1')->nullable(); $t->string('password')->nullable(); });
        DB::table('etudiants')->where('id_etudiant','student')->update(['email1'=>'etudiant@example.com']);
        \Illuminate\Support\Facades\Notification::fake();
        \Illuminate\Support\Facades\Queue::fake();
        $this->eligibleRequest();
        $this->confirm();
        \Illuminate\Support\Facades\Notification::assertNothingSent();
        \Illuminate\Support\Facades\Queue::assertNothingPushed();
        $this->assertNull(DB::table('etudiants')->where('id_etudiant','student')->value('password'));
    }
}
