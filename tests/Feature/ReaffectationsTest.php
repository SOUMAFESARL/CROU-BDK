<?php

namespace Tests\Feature;

use App\Http\Services\LitService;
use App\Http\Services\ReaffectationService;
use App\Models\AssignationChambre;
use App\Models\Chambre;
use App\Models\Etudiant;
use App\Models\Reaffectation;
use App\Services\EtudiantReaffectations;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Tests\Support\DossierTestCase;

/** Réaffectations et permutations de chambre (docs/notes/reaffectations.md). */
class ReaffectationsTest extends DossierTestCase
{
    private ReaffectationService $reaffectations;

    protected function setUp(): void
    {
        parent::setUp();
        Schema::table('etudiants', fn (Blueprint $t) => $t->string('matricule')->nullable());
        Schema::table('cite', fn (Blueprint $t) => $t->string('name')->nullable()->change());
        (require database_path('migrations/2026_08_10_000005_create_departure_requests_and_settlements.php'))->up();
        (require database_path('migrations/2026_08_31_000010_complete_departure_workflow.php'))->up();
        (require database_path('migrations/2026_12_10_000001_create_reaffectations_tables.php'))->up();
        (require database_path('migrations/2026_12_10_000003_add_precisions_to_reaffectations.php'))->up();
        // Onglet « Remboursement de caution » de Mes demandes (EtudiantRemboursementCaution).
        (require database_path('migrations/2026_12_14_000001_create_remboursements_caution_table.php'))->up();
        if (! Schema::hasTable('paiements')) {
            Schema::create('paiements', function (Blueprint $t) {
                $t->string('id_paiement')->primary(); $t->string('resident_id'); $t->string('type_paiement'); $t->string('statut_paiement');
                $t->decimal('montant', 12, 2); $t->softDeletes(); $t->timestamps();
            });
        }
        Schema::create('loyers', function (Blueprint $t) {
            $t->string('id_loyer')->primary();
            foreach (['etudiant_id', 'chambre_id', 'cite_id', 'assignation_id', 'statut'] as $colonne) {
                $t->string($colonne)->nullable();
            }
            $t->decimal('solde_restant', 12, 2)->default(0);
            $t->softDeletes();
            $t->timestamps();
        });

        DB::table('cite')->where('id_cite', 'cite')->update(['name' => 'Cité A']);
        DB::table('cite')->insert(['id_cite' => 'cite-b', 'name' => 'Cité B', 'statut' => 'actif', 'type_cite_id' => 'mixte']);
        DB::table('batiment')->insert(['id_batiment' => 'building-b', 'cite_id' => 'cite-b', 'statut' => 'actif', 'type_occupation_id' => 'mixte']);
        DB::table('chambre')->where('id_chambre', 'room')->update(['capacite_max' => 2]);
        $this->room('room-b', ['cite_id' => 'cite-b', 'batiment_id' => 'building-b']);
        $this->room('room-c', ['capacite_max' => 2]);
        DB::table('etudiants')->where('id_etudiant', 'student')->update(['name' => 'KOUAME Yao', 'matricule' => 'MAT001']);
        DB::table('etudiants')->where('id_etudiant', 'other')->update(['name' => 'KONAN Ama', 'matricule' => 'MAT002']);
        DB::table('etudiants')->insert(['id_etudiant' => 'third', 'genre_id' => 1, 'name' => 'TRAORE Ali', 'matricule' => 'MAT003']);

        $this->reaffectations = app(ReaffectationService::class);
    }

    /** Séjour confirmé et en cours. */
    private function loger(string $etudiant, string $chambre): AssignationChambre
    {
        $assignation = DB::transaction(fn () => AssignationChambre::create([
            'etudiant_id' => $etudiant, 'chambre_id' => $chambre, 'campagne_id' => 'campaign',
            'lit_id' => app(LitService::class)->choisir(Chambre::findOrFail($chambre))->getKey(),
            'statut' => 'confirmee', 'type_assignation' => 'manuelle', 'date_assignation' => now()->subDay(),
        ]));
        Chambre::findOrFail($chambre)->actualiserOccupation();

        return $assignation;
    }

    private function demande(string $etudiant, array $donnees): Reaffectation
    {
        return $this->reaffectations->demander(Etudiant::findOrFail($etudiant), $donnees + [
            'type' => 'reaffectation', 'motif' => 'sante', 'details' => 'Allergie sévère à la poussière du bâtiment.', 'prise_en_charge' => 'immediate',
        ]);
    }

    public function test_reaffectation_requested_by_student_is_executed_on_validation_and_keeps_the_stay(): void
    {
        $sejour = $this->loger('student', 'room');
        DB::table('loyers')->insert([
            ['id_loyer' => 'du', 'etudiant_id' => 'student', 'chambre_id' => 'room', 'cite_id' => 'cite', 'assignation_id' => $sejour->getKey(), 'statut' => 'actif', 'solde_restant' => 15000],
            ['id_loyer' => 'paye', 'etudiant_id' => 'student', 'chambre_id' => 'room', 'cite_id' => 'cite', 'assignation_id' => $sejour->getKey(), 'statut' => 'paye', 'solde_restant' => 0],
        ]);

        $demande = $this->demande('student', []);
        $this->assertSame(Reaffectation::EN_ATTENTE, $demande->statut);
        $this->assertSame('room', $demande->chambre_origine_id);
        $this->assertSame('cite', $demande->cite_origine_id);

        $traitee = $this->reaffectations->traiter($demande, ['decision' => 'valider', 'chambre_id' => 'room-b'], auth('admin')->user());

        $this->assertSame(Reaffectation::VALIDEE, $traitee->statut);
        $this->assertSame('room-b', $traitee->chambre_destination_id);
        $sejour->refresh();
        // Même séjour (contrat, loyers, caution), nouvelle chambre et nouveau lit.
        $this->assertSame('room-b', $sejour->chambre_id);
        $this->assertSame('reaffectation', $sejour->type_assignation);
        $this->assertSame($traitee->lit_destination_id, $sejour->lit_id);
        $this->assertSame(1, AssignationChambre::count());
        $this->assertSame('room-b', DB::table('loyers')->where('id_loyer', 'du')->value('chambre_id'));
        $this->assertSame('cite-b', DB::table('loyers')->where('id_loyer', 'du')->value('cite_id'));
        $this->assertSame('room', DB::table('loyers')->where('id_loyer', 'paye')->value('chambre_id'));
        $this->assertSame(0, (int) Chambre::findOrFail('room')->occupants_actuels);
        $this->assertSame('occupee', Chambre::findOrFail('room-b')->etat);
        $this->assertSame(['depot', 'decision', 'validee'], $traitee->etapes()->pluck('statut')->all());
    }

    public function test_reaffectation_into_a_full_or_same_room_is_refused(): void
    {
        $this->loger('student', 'room');
        $this->loger('third', 'room-b');
        $demande = $this->demande('student', []);

        foreach (['room', 'room-b'] as $chambre) {
            try {
                $this->reaffectations->traiter($demande, ['decision' => 'valider', 'chambre_id' => $chambre], auth('admin')->user());
                $this->fail('La chambre '.$chambre.' ne doit pas être acceptée.');
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('chambre_id', $e->errors());
            }
        }
        $this->assertSame(Reaffectation::EN_ATTENTE, $demande->fresh()->statut);
        $this->assertSame('room', AssignationChambre::where('etudiant_id', 'student')->value('chambre_id'));
    }

    public function test_permutation_needs_the_other_student_agreement_then_swaps_rooms_and_beds(): void
    {
        $a = $this->loger('student', 'room');
        $b = $this->loger('third', 'room-b');
        [$litA, $litB] = [$a->lit_id, $b->lit_id];

        $demande = $this->demande('student', ['type' => 'permutation', 'motif' => 'conflit', 'matricule_tiers' => ' mat003 ']);
        $this->assertSame(Reaffectation::ATTENTE_ACCORD, $demande->statut);
        $this->assertSame('third', $demande->etudiant_tiers_id);

        try {
            $this->reaffectations->traiter($demande, ['decision' => 'valider'], auth('admin')->user());
            $this->fail('Le service ne traite pas une permutation sans l’accord de l’autre étudiant.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('pas encore accepté', $e->getMessage());
        }

        $this->reaffectations->repondre($demande, Etudiant::findOrFail('third'), true);
        $this->assertSame(Reaffectation::EN_ATTENTE, $demande->fresh()->statut);
        $this->assertNotNull($demande->fresh()->reponse_tiers_at);

        $traitee = $this->reaffectations->traiter($demande->fresh(), ['decision' => 'valider', 'commentaire' => 'Médiation sans succès.'], auth('admin')->user());

        $this->assertSame(Reaffectation::VALIDEE, $traitee->statut);
        $this->assertSame(['room-b', $litB], [$a->fresh()->chambre_id, $a->fresh()->lit_id]);
        $this->assertSame(['room', $litA], [$b->fresh()->chambre_id, $b->fresh()->lit_id]);
        $this->assertSame(['depot', 'en_attente', 'decision', 'validee'], $traitee->etapes()->pluck('statut')->all());
    }

    public function test_permutation_refused_by_the_other_student_is_closed(): void
    {
        $this->loger('student', 'room');
        $this->loger('third', 'room-b');
        $demande = $this->demande('student', ['type' => 'permutation', 'matricule_tiers' => 'MAT003']);

        $this->reaffectations->repondre($demande, Etudiant::findOrFail('third'), false, 'Je préfère rester.');

        $this->assertSame(Reaffectation::REFUS_TIERS, $demande->fresh()->statut);
        $this->assertSame('Je préfère rester.', $demande->etapes()->get()->last()->commentaire);
        $this->assertSame('room', AssignationChambre::where('etudiant_id', 'student')->value('chambre_id'));

        // La réponse n'est possible qu'une fois ; une nouvelle demande est de nouveau possible.
        try {
            $this->reaffectations->repondre($demande, Etudiant::findOrFail('third'), true);
            $this->fail('La permutation n’attend plus de réponse.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('n’attend plus votre réponse', $e->getMessage());
        }
        $this->assertSame(Reaffectation::EN_ATTENTE, $this->demande('student', [])->statut);
    }

    public function test_permutation_breaking_gender_rules_is_refused_at_request(): void
    {
        DB::table('etudiants')->where('id_etudiant', 'other')->update(['genre_id' => 2]);
        $this->loger('student', 'room');
        $this->loger('third', 'room');
        $this->loger('other', 'room-b');

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('règles d’attribution');
        $this->demande('student', ['type' => 'permutation', 'matricule_tiers' => 'MAT002']);
    }

    public function test_request_is_refused_without_room_with_pending_departure_or_open_request(): void
    {
        try {
            $this->demande('student', []);
            $this->fail('Une chambre occupée est nécessaire.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('reaffectation', $e->errors());
        }

        $sejour = $this->loger('student', 'room');
        DB::table('departure_requests')->insert(['id_demande_sortie' => 'sortie', 'etudiant_id' => 'student', 'assignation_id' => $sejour->getKey(),
            'chambre_id' => 'room', 'date_demande' => today(), 'date_sortie_prevue' => today()->addMonth(), 'motif' => 'stage', 'statut' => 'en_attente']);
        try {
            $this->demande('student', []);
            $this->fail('Une sortie en cours bloque la demande.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('sortie', $e->getMessage());
        }

        DB::table('departure_requests')->update(['statut' => 'annulee']);
        $this->demande('student', []);
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('déjà une demande');
        $this->demande('student', []);
    }

    public function test_student_can_cancel_and_admin_rejection_is_kept_with_its_reason(): void
    {
        $this->loger('student', 'room');
        $premiere = $this->demande('student', []);
        $this->reaffectations->annuler($premiere, Etudiant::findOrFail('student'));
        $this->assertSame(Reaffectation::ANNULEE, $premiere->fresh()->statut);

        $seconde = $this->demande('student', ['motif' => 'conflit']);
        $rejetee = $this->reaffectations->traiter($seconde, ['decision' => 'rejeter', 'commentaire' => 'Médiation en cours.'], auth('admin')->user());
        $this->assertSame(Reaffectation::REJETEE, $rejetee->statut);
        $this->assertSame('Médiation en cours.', $rejetee->commentaire_decision);

        $this->expectException(ValidationException::class);
        $this->reaffectations->annuler($rejetee, Etudiant::findOrFail('student'));
    }

    public function test_admin_can_permute_directly_and_annual_report_counts_by_reason_and_residence(): void
    {
        $this->loger('student', 'room');
        $this->loger('third', 'room-b');
        $this->loger('other', 'room-c');

        $this->reaffectations->creerParAdmin(['type' => 'permutation', 'motif' => 'conflit', 'details' => 'Rixe signalée par le gardien.',
            'etudiant_id' => 'student', 'etudiant_tiers_id' => 'third'], auth('admin')->user());
        $this->reaffectations->creerParAdmin(['type' => 'reaffectation', 'motif' => 'sante', 'details' => 'Chambre au rez-de-chaussée.',
            'etudiant_id' => 'other', 'chambre_id' => 'room'], auth('admin')->user());

        $this->assertSame('room-b', AssignationChambre::where('etudiant_id', 'student')->value('chambre_id'));
        $this->assertSame('room', AssignationChambre::where('etudiant_id', 'other')->value('chambre_id'));
        $this->assertSame(2, Reaffectation::where('origine', 'admin')->where('statut', Reaffectation::VALIDEE)->count());

        $bilan = $this->reaffectations->bilan((int) now()->format('Y'));
        $this->assertSame(2, $bilan['total']);
        $this->assertSame(['reaffectation' => 1, 'permutation' => 1], $bilan['types']);
        $this->assertSame(['sante' => 1, 'conflit' => 1, 'autre' => 0], $bilan['motifs']);
        $this->assertSame([['id' => 'cite', 'cite' => 'Cité A', 'total' => 2, 'motifs' => ['sante' => 1, 'conflit' => 1, 'autre' => 0]]], $bilan['cites']);
        $this->assertSame(0, $this->reaffectations->bilan((int) now()->format('Y') - 1)['total']);
    }

    public function test_student_tab_shows_form_received_permutation_and_history(): void
    {
        $this->loger('student', 'room');
        $this->loger('third', 'room-b');
        $props = app(EtudiantReaffectations::class);

        $vide = $props->props(Etudiant::findOrFail('student'));
        $this->assertNotNull($vide['formulaire']);
        $this->assertSame('MAT001', $vide['formulaire']['matricule']);
        $this->assertSame(['sante', 'conflit', 'autre'], array_column($vide['formulaire']['motifs'], 'code'));

        $this->demande('student', ['type' => 'permutation', 'matricule_tiers' => 'MAT003']);

        $demandeur = $props->props(Etudiant::findOrFail('student'));
        $this->assertNull($demandeur['formulaire']);
        $this->assertCount(1, $demandeur['demandes']);
        $this->assertSame(['code' => 'attente_accord', 'libelle' => 'En attente', 'ton' => 'warning', 'detail' => 'Accord de l’autre étudiant attendu.'], $demandeur['demandes'][0]['statut']);
        $this->assertNotNull($demandeur['demandes'][0]['urls']['annuler']);
        $this->assertStringContainsString('déjà une demande en attente', $demandeur['blocage']);

        // Le second étudiant reçoit la permutation à accepter ou refuser (sans les précisions du demandeur).
        $tiers = $props->props(Etudiant::findOrFail('third'));
        $this->assertNull($tiers['formulaire']);
        $this->assertStringContainsString('Répondez d’abord', $tiers['blocage']);
        $this->assertCount(1, $tiers['recues']);
        $this->assertNull($tiers['recues'][0]['details']);
        $this->assertSame('KOUAME Yao', $tiers['recues'][0]['autreEtudiant']['nom']);
        $this->assertNotNull($tiers['recues'][0]['urls']['repondre']);
        $this->assertNull($tiers['recues'][0]['urls']['annuler']);
        $this->assertSame([], $tiers['demandes']);
        $this->assertNull($demandeur['demandes'][0]['urls']['repondre']);

        // Accord donné : la permutation passe dans l'historique du second étudiant, en attente du service.
        $this->reaffectations->repondre(Reaffectation::firstOrFail(), Etudiant::findOrFail('third'), true);
        $tiers = $props->props(Etudiant::findOrFail('third'));
        $this->assertSame([], $tiers['recues']);
        $this->assertCount(1, $tiers['demandes']);
        $this->assertSame('en_attente', $tiers['demandes'][0]['statut']['code']);
        $this->assertNull($tiers['demandes'][0]['urls']['repondre']);

        // Rejetée par le service : rejetée dans l'historique des deux étudiants, nouvelle demande possible.
        $this->reaffectations->traiter(Reaffectation::firstOrFail(), ['decision' => 'rejeter', 'commentaire' => 'Pas de motif suffisant.'], auth('admin')->user());
        $apres = $props->props(Etudiant::findOrFail('student'));
        $this->assertSame('Rejetée', $apres['demandes'][0]['statut']['libelle']);
        $this->assertNotNull($apres['formulaire']);
        $this->assertSame('Rejetée', $props->props(Etudiant::findOrFail('third'))['demandes'][0]['statut']['libelle']);
    }

    public function test_student_routes_validate_and_redirect_to_the_tab(): void
    {
        $this->loger('student', 'room');
        $etudiant = Etudiant::findOrFail('student');

        $this->actingAs($etudiant, 'etudiant')
            ->from('/etudiant/dashboard?section=demandes&onglet=reaffectation')
            ->post(route('etudiants.reaffectations.store'), ['type' => 'permutation', 'motif' => 'autre', 'details' => '', 'prise_en_charge' => 'date', 'date_souhaitee' => today()->toDateString()])
            ->assertSessionHasErrors(['details', 'matricule_tiers', 'engagement', 'motif_precision', 'date_souhaitee']);

        $this->actingAs($etudiant, 'etudiant')
            ->post(route('etudiants.reaffectations.store'), ['type' => 'reaffectation', 'motif' => 'sante', 'details' => 'Allergie sévère à la poussière.', 'engagement' => 1])
            ->assertSessionHasErrors(['prise_en_charge']);

        $this->actingAs($etudiant, 'etudiant')
            ->post(route('etudiants.reaffectations.store'), ['type' => 'reaffectation', 'motif' => 'autre', 'motif_precision' => ' Stage à Bouna ',
                'details' => 'Je dois me rapprocher de mon lieu de stage.', 'prise_en_charge' => 'date', 'date_souhaitee' => today()->addWeek()->toDateString(), 'engagement' => 1])
            ->assertRedirect(route('etudiants.dashboard', ['section' => 'demandes', 'onglet' => 'reaffectation']));
        $demande = Reaffectation::firstOrFail();
        $this->assertSame('Stage à Bouna', $demande->motif_precision);
        $this->assertSame('date', $demande->prise_en_charge);
        $this->assertSame(today()->addWeek()->toDateString(), $demande->date_souhaitee->toDateString());
        $this->assertSame('Autre motif : Stage à Bouna', ReaffectationService::libelleMotif($demande));
        $this->assertSame('À partir du '.today()->addWeek()->format('d/m/Y'), ReaffectationService::libellePriseEnCharge($demande));

        // Un autre étudiant ne peut pas annuler la demande.
        $this->actingAs(Etudiant::findOrFail('third'), 'etudiant')
            ->post(route('etudiants.reaffectations.annuler', $demande->getKey()))->assertNotFound();

        $this->actingAs($etudiant, 'etudiant')->post(route('etudiants.reaffectations.annuler', $demande->getKey()))->assertRedirect();
        $this->assertSame(Reaffectation::ANNULEE, $demande->fresh()->statut);
    }

    public function test_only_the_other_student_can_answer_a_permutation_from_his_space(): void
    {
        $this->loger('student', 'room');
        $this->loger('third', 'room-b');
        $demande = $this->demande('student', ['type' => 'permutation', 'matricule_tiers' => 'MAT003']);

        // Le demandeur ne répond pas à sa propre demande.
        $this->actingAs(Etudiant::findOrFail('student'), 'etudiant')
            ->post(route('etudiants.reaffectations.repondre', $demande->getKey()), ['decision' => 'accepter'])->assertNotFound();

        $this->actingAs(Etudiant::findOrFail('third'), 'etudiant')
            ->post(route('etudiants.reaffectations.repondre', $demande->getKey()), ['decision' => 'peut-etre'])
            ->assertSessionHasErrors(['decision']);

        $this->actingAs(Etudiant::findOrFail('third'), 'etudiant')
            ->post(route('etudiants.reaffectations.repondre', $demande->getKey()), ['decision' => 'accepter', 'commentaire' => 'D’accord.'])
            ->assertRedirect(route('etudiants.dashboard', ['section' => 'demandes', 'onglet' => 'reaffectation']))
            ->assertSessionHas('success');
        $this->assertSame(Reaffectation::EN_ATTENTE, $demande->fresh()->statut);
    }

    private function agent(array $permissions): void
    {
        $actor = \Mockery::mock(\App\Models\User::class)->makePartial();
        $actor->fill(['id_user' => 'agent-rea', 'name' => 'Chef Accueil']);
        $actor->shouldReceive('hasPermission')->andReturnUsing(fn ($permission) => in_array($permission, $permissions, true));
        $this->actingAs($actor, 'admin');
    }

    /** Page Inertia rendue (lue dans `data-page` : un middleware global reconstruit la réponse). */
    private function page(string $url): array
    {
        $this->withoutVite();
        $html = $this->get($url)->assertOk()->getContent();
        preg_match('/data-page="([^"]+)"/', $html, $matches);

        return json_decode(html_entity_decode($matches[1] ?? ''), true) ?? [];
    }

    public function test_admin_page_lists_requests_and_respects_permissions(): void
    {
        $this->loger('student', 'room');
        $demande = $this->demande('student', []);

        $access = app(\App\Services\AdminAccess::class);
        $attendus = [
            'hebergement.reaffectations.view' => ['index'],
            'hebergement.reaffectations.traiter' => ['traiter'],
            'hebergement.reaffectations.create' => ['store'],
            'hebergement.reaffectations.export' => ['export'],
        ];
        foreach ($attendus as $droit => $autorisees) {
            $this->agent([$droit]);
            foreach (['index', 'traiter', 'store', 'export'] as $route) {
                $this->assertSame(in_array($route, $autorisees, true), $access->allows(auth('admin')->user(), 'admin.hebergement.reaffectations.'.$route), "$droit / $route");
            }
        }

        $this->agent(['hebergement.reaffectations.view']);
        $page = $this->page(route('admin.hebergement.reaffectations.index'));
        $this->assertSame('Admin/Hebergement/Reaffectations/Index', $page['component']);
        $this->assertSame($demande->numero, $page['props']['reaffectations']['data'][0]['numero']);
        $this->assertNull($page['props']['reaffectations']['data'][0]['url_traiter']);
        $this->assertSame(1, $page['props']['compteurs']['a_traiter']);
        $this->assertNull($page['props']['urls']['store']);
        $this->assertSame([], $page['props']['chambres']);

        $this->agent(['hebergement.reaffectations.view', 'hebergement.reaffectations.traiter', 'hebergement.reaffectations.create']);
        $page = $this->page(route('admin.hebergement.reaffectations.index', ['onglet' => 'a_traiter', 'q' => 'kouame']));
        $ligne = $page['props']['reaffectations']['data'][0];
        $this->assertNotNull($ligne['url_traiter']);
        // Chambres compatibles avec un lit libre (la chambre actuelle garde un lit libre sur deux).
        $this->assertEqualsCanonicalizing(['room', 'room-b', 'room-c'], array_column($page['props']['chambres'], 'id'));
        $this->assertSame(['student'], array_column($page['props']['residents'], 'id'));

        $this->put($ligne['url_traiter'], ['decision' => 'rejeter'])->assertSessionHasErrors('commentaire');
        $this->put($ligne['url_traiter'], ['decision' => 'valider', 'chambre_id' => 'room-c', 'numero_lit' => 2])->assertSessionHasNoErrors();
        $this->assertSame(Reaffectation::VALIDEE, $demande->fresh()->statut);
        $this->assertSame(2, (int) \App\Models\Lit::find($demande->fresh()->lit_destination_id)->numero);
        // Indicateurs : à traiter, acceptées, refusées.
        $compteurs = $this->page(route('admin.hebergement.reaffectations.index'))['props']['compteurs'];
        $this->assertSame([1, 0, 1, 0], [$compteurs[''], $compteurs['a_traiter'], $compteurs['acceptees'], $compteurs['refusees']]);
        // Clic sur un indicateur : le tableau ne montre que ses demandes.
        $this->assertCount(1, $this->page(route('admin.hebergement.reaffectations.index', ['onglet' => 'acceptees']))['props']['reaffectations']['data']);
        $this->assertCount(0, $this->page(route('admin.hebergement.reaffectations.index', ['onglet' => 'refusees']))['props']['reaffectations']['data']);
        // Filtre par statut détaillé (liste déroulante « Statut ») ; un statut inconnu est ignoré.
        $page = $this->page(route('admin.hebergement.reaffectations.index', ['statut' => Reaffectation::VALIDEE]));
        $this->assertSame(Reaffectation::VALIDEE, $page['props']['filters']['statut']);
        $this->assertArrayHasKey(Reaffectation::ATTENTE_ACCORD, $page['props']['statuts']);
        $this->assertCount(1, $page['props']['reaffectations']['data']);
        $this->assertCount(0, $this->page(route('admin.hebergement.reaffectations.index', ['statut' => Reaffectation::EN_ATTENTE]))['props']['reaffectations']['data']);
        $this->assertSame('', $this->page(route('admin.hebergement.reaffectations.index', ['statut' => 'inconnu']))['props']['filters']['statut']);

        $this->agent(['hebergement.reaffectations.export']);
        $csv = $this->get(route('admin.hebergement.reaffectations.export'))->assertOk()->streamedContent();
        $this->assertStringContainsString($demande->numero, $csv);
        $this->assertStringContainsString('Raison de santé', $csv);
        // Liste imprimable : même historique, en PDF ouvert dans le navigateur.
        $this->get(route('admin.hebergement.reaffectations.export', ['format' => 'pdf']))
            ->assertOk()->assertHeader('Content-Type', 'application/pdf');

        $this->agent([]);
        $this->get(route('admin.hebergement.reaffectations.index'))->assertForbidden();
    }

    public function test_admin_sees_the_conformity_of_both_rooms_before_deciding(): void
    {
        Schema::table('chambre', function (Blueprint $t) {
            $t->integer('prix')->nullable();
            $t->text('equipements')->nullable();
        });
        DB::table('chambre')->where('id_chambre', 'room')->update(['prix' => 8000, 'equipements' => '[{"name":"Table","quantity":1}]']);
        DB::table('chambre')->where('id_chambre', 'room-b')->update(['prix' => 10000, 'equipements' => '{"Table":"Table","Climatiseur":"Climatiseur"}']);
        $this->loger('student', 'room');
        $this->loger('third', 'room-b');
        $demande = $this->demande('student', ['type' => 'permutation', 'matricule_tiers' => 'MAT003']);
        $url = route('admin.hebergement.reaffectations.comparaison', $demande->getKey());

        $this->agent(['hebergement.reaffectations.view']);
        $this->getJson($url)->assertForbidden();

        // Pas de comparaison tant que l'autre étudiant n'a pas donné son accord.
        $this->agent(['hebergement.reaffectations.traiter']);
        $this->getJson($url)->assertStatus(422);
        $demande->update(['statut' => Reaffectation::EN_ATTENTE]);

        // Différences (loyer, capacité, cité, équipements) signalées, sans blocage.
        $json = $this->getJson($url)->assertOk()->assertJson(['conforme' => true, 'blocages' => []])->json();
        $criteres = array_column($json['criteres'], null, 'libelle');
        $this->assertFalse($criteres['Loyer mensuel']['identique']);
        $this->assertFalse($criteres['Cité']['identique']);
        $this->assertTrue($criteres['Public accepté']['identique']);
        $this->assertSame(['1 équipement', '2 équipements · en plus : Climatiseur'], $criteres['Équipements']['valeurs']);
        $this->assertSame([['KOUAME Yao', true], ['TRAORE Ali', false]], array_map(fn ($l) => [$l['resident'], $l['hausse']], $json['loyers']));
        $this->assertSame([['KOUAME Yao', 'room-b'], ['TRAORE Ali', 'room']], array_map(fn ($c) => [$c['resident'], $c['chambre']], $json['controles']));

        // Chambre devenue réservée aux femmes : non conforme, et la validation est refusée pour la même raison.
        DB::table('chambre')->where('id_chambre', 'room-b')->update(['type_occupation_id' => 'femmes']);
        $json = $this->getJson($url)->assertOk()->assertJson(['conforme' => false])->json();
        $this->assertNotNull($json['controles'][0]['lignes'][0]['erreur']);
        $this->assertNull($json['controles'][1]['lignes'][0]['erreur']);
        try {
            $this->reaffectations->traiter($demande->fresh(), ['decision' => 'valider'], auth('admin')->user());
            $this->fail('La permutation ne doit pas être validée.');
        } catch (ValidationException $e) {
            $this->assertSame($json['blocages'], $e->errors()['decision']);
        }
    }

    public function test_conformity_of_a_reaffectation_uses_the_chosen_room(): void
    {
        $this->loger('student', 'room');
        $this->loger('third', 'room-b');
        $demande = $this->demande('student', []);
        $this->agent(['hebergement.reaffectations.traiter']);
        $url = fn (array $query = []) => route('admin.hebergement.reaffectations.comparaison', [$demande->getKey()] + $query);

        $this->getJson($url())->assertStatus(422);
        $json = $this->getJson($url(['chambre_id' => 'room-c']))->assertOk()->assertJson(['conforme' => true])->json();
        $this->assertCount(1, $json['controles']);
        $this->assertSame([], $json['loyers']);
        // Chambre pleine.
        $this->getJson($url(['chambre_id' => 'room-b']))->assertOk()->assertJson(['conforme' => false]);
    }

    public function test_permutations_sent_without_agreement_wait_again_for_it(): void
    {
        $this->loger('student', 'room');
        $this->loger('third', 'room-b');
        $demande = $this->demande('student', ['type' => 'permutation', 'matricule_tiers' => 'MAT003']);
        $demande->update(['statut' => Reaffectation::EN_ATTENTE]);

        (require database_path('migrations/2026_12_11_000001_retablir_accord_permutation_reaffectations.php'))->up();

        $this->assertSame(Reaffectation::ATTENTE_ACCORD, $demande->fresh()->statut);
        $this->assertSame(['depot', 'attente_accord'], $demande->etapes()->pluck('statut')->all());
        $recue = app(EtudiantReaffectations::class)->props(Etudiant::findOrFail('third'))['recues'][0];
        $this->assertNotNull($recue['urls']['repondre']);
        // L'étape technique de la migration n'est pas montrée.
        $this->assertSame(['Demande de permutation déposée'], array_column($recue['etapes'], 'libelle'));
    }

    public function test_permissions_migration_is_idempotent(): void
    {
        foreach (['role_permission', 'permissions', 'modules', 'roles'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::create('roles', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->timestamps();
        });
        DB::table('roles')->insert([['id' => 1, 'name' => 'Administrateur']]);
        foreach (['2026_08_11_000001_create_role_permissions_tables.php', '2026_08_11_000002_create_modules_table.php'] as $migration) {
            (require database_path('migrations/'.$migration))->up();
        }
        for ($i = 0; $i < 2; $i++) {
            (require database_path('migrations/2026_12_10_000002_add_reaffectations_permissions.php'))->up();
        }

        $droits = ['hebergement.reaffectations.view', 'hebergement.reaffectations.create', 'hebergement.reaffectations.traiter', 'hebergement.reaffectations.export'];
        $this->assertSame($droits, DB::table('permissions')->where('slug', 'like', 'hebergement.reaffectations.%')->orderBy('id')->pluck('slug')->all());
        $this->assertSame(4, DB::table('role_permission')->where('role_id', 1)->count());
        $this->assertSame(['view', 'create', 'traiter', 'export'], json_decode(DB::table('modules')->where('slug', 'hebergement.reaffectations')->value('actions'), true));
    }
}
