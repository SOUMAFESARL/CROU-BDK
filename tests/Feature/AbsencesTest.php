<?php

namespace Tests\Feature;

use App\Http\Services\AbsenceService;
use App\Http\Services\LitService;
use App\Models\AbsenceEtudiant;
use App\Models\AssignationChambre;
use App\Models\Chambre;
use App\Models\Etudiant;
use App\Models\User;
use App\Services\AdminAccess;
use App\Services\EtudiantAbsences;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\Support\DossierTestCase;

/** Autorisations d'absence hors de Bondoukou (docs/notes/absences-etudiants.md). */
class AbsencesTest extends DossierTestCase
{
    private const COURTE = 'hebergement.absences.traiter_courte';

    private const LONGUE = 'hebergement.absences.traiter_longue';

    protected function setUp(): void
    {
        parent::setUp();
        Schema::table('etudiants', function (Blueprint $t) {
            $t->string('matricule')->nullable();
            $t->string('telephone1')->nullable();
        });
        Schema::table('demande', fn (Blueprint $t) => $t->string('num_table_bac')->nullable());
        Schema::table('cite', fn (Blueprint $t) => $t->string('responsable_id')->nullable());
        (require database_path('migrations/2026_12_17_000001_create_absences_etudiants_table.php'))->up();
        (require database_path('migrations/2026_12_17_000003_add_motif_suppression_to_absences_etudiants.php'))->up();
        DB::table('cite')->where('id_cite', 'cite')->update(['name' => 'Cité A']);
        DB::table('cite')->insert(['id_cite' => 'cite-b', 'name' => 'Cité B', 'statut' => 'actif', 'type_cite_id' => 'mixte']);
        DB::table('etudiants')->where('id_etudiant', 'student')->update(['name' => 'KOUAME Yao', 'matricule' => 'MAT001']);
        DB::table('chambre')->where('id_chambre', 'room')->update(['numero_chambre' => 'A12']);
        Storage::fake('local');

        DB::transaction(fn () => AssignationChambre::create([
            'etudiant_id' => 'student', 'chambre_id' => 'room', 'campagne_id' => 'campaign',
            'lit_id' => app(LitService::class)->choisir(Chambre::findOrFail('room'))->getKey(),
            'statut' => 'confirmee', 'type_assignation' => 'manuelle', 'date_assignation' => now()->subDay(),
        ]));
    }

    private function etudiant(string $id = 'student'): self
    {
        return $this->actingAs(Etudiant::findOrFail($id), 'etudiant');
    }

    /** Dates au format du formulaire : départ dans `$dans` jours à 8 h, retour `$jours` jours plus tard. */
    private function donnees(int $jours, int $dans = 3, array $autres = []): array
    {
        $depart = today()->addDays($dans)->setTime(8, 0);

        return $autres + [
            'type' => $jours <= 14 ? 'courte' : 'longue',
            'date_depart' => $depart->format('Y-m-d\TH:i'),
            'date_retour' => $depart->copy()->addDays($jours)->format('Y-m-d\TH:i'),
            'motif' => 'Visite familiale à Abidjan.',
        ];
    }

    private function demande(int $jours = 5, int $dans = 3): AbsenceEtudiant
    {
        return app(AbsenceService::class)->demander(Etudiant::findOrFail('student'), $this->donnees($jours, $dans));
    }

    private function agent(array $permissions, string $id = 'agent-abs'): void
    {
        $actor = \Mockery::mock(User::class)->makePartial();
        $actor->fill(['id_user' => $id, 'name' => 'Responsable '.$id]);
        $actor->shouldReceive('hasPermission')->andReturnUsing(fn ($permission) => in_array($permission, $permissions, true));
        $this->actingAs($actor, 'admin');
    }

    private function signature(): string
    {
        ob_start();
        imagepng(imagecreatetruecolor(40, 20));

        return 'data:image/png;base64,'.base64_encode((string) ob_get_clean());
    }

    /** Page Inertia rendue (lue dans `data-page`). */
    private function page(string $url): array
    {
        $this->withoutVite();
        preg_match('/data-page="([^"]+)"/', $this->get($url)->assertOk()->getContent(), $matches);

        return json_decode(html_entity_decode($matches[1] ?? ''), true) ?? [];
    }

    public function test_le_type_et_le_decideur_dependent_de_la_duree(): void
    {
        $this->etudiant()->post(route('etudiants.absences.store'), $this->donnees(14))
            ->assertRedirect(route('etudiants.dashboard', ['section' => 'absences']))->assertSessionHasNoErrors();
        $courte = AbsenceEtudiant::firstOrFail();
        $this->assertSame(AbsenceEtudiant::COURTE, $courte->type);
        $this->assertSame(['room', 'cite', 'en_attente'], [$courte->chambre_id, $courte->cite_id, $courte->statut]);
        $this->assertSame('14 jours', $courte->duree());

        // Deux semaines et une heure : décision du chef de service.
        $donnees = $this->donnees(14, 40);
        $donnees['date_retour'] = str_replace('T08:00', 'T09:00', $donnees['date_retour']);
        // Le type choisi doit correspondre aux dates, dans les deux sens.
        $this->etudiant()->post(route('etudiants.absences.store'), $donnees)->assertSessionHasErrors(['date_retour']);
        $this->etudiant()->post(route('etudiants.absences.store'), $this->donnees(5, 40, ['type' => 'longue']))->assertSessionHasErrors(['date_retour']);
        $this->assertSame(1, AbsenceEtudiant::count());
        $donnees['type'] = 'longue';
        $this->etudiant()->post(route('etudiants.absences.store'), $donnees)->assertSessionHasNoErrors();
        $longue = AbsenceEtudiant::where('type', AbsenceEtudiant::LONGUE)->firstOrFail();
        $this->assertSame('14 jours et 1 h', $longue->duree());
    }

    public function test_les_champs_les_dates_et_le_logement_sont_controles(): void
    {
        $this->etudiant()->post(route('etudiants.absences.store'), [])->assertSessionHasErrors(['type', 'date_depart', 'date_retour', 'motif']);
        $this->etudiant()->post(route('etudiants.absences.store'), $this->donnees(5, 3, ['type' => 'autre']))->assertSessionHasErrors(['type']);
        $this->etudiant()->post(route('etudiants.absences.store'), $this->donnees(5, -1))->assertSessionHasErrors(['date_depart']);
        $this->etudiant()->post(route('etudiants.absences.store'), $this->donnees(0))->assertSessionHasErrors(['date_retour']);
        // Étudiant non logé en cité.
        $this->etudiant('other')->post(route('etudiants.absences.store'), $this->donnees(5))->assertSessionHasErrors(['absence']);
        $this->assertNull(app(EtudiantAbsences::class)->props(Etudiant::findOrFail('other'))['formulaire']);
        $this->assertSame(0, AbsenceEtudiant::count());

        // Deux absences ne se chevauchent pas, sauf si la première est annulée.
        $premiere = $this->demande(5);
        $this->etudiant()->post(route('etudiants.absences.store'), $this->donnees(5, 6))->assertSessionHasErrors(['date_depart']);
        $this->etudiant()->post(route('etudiants.absences.annuler', $premiere->getKey()))->assertSessionHasNoErrors();
        $this->assertSame(AbsenceEtudiant::ANNULEE, $premiere->fresh()->statut);
        $this->etudiant()->post(route('etudiants.absences.store'), $this->donnees(5, 6))->assertSessionHasNoErrors();
    }

    public function test_chaque_responsable_ne_decide_que_les_absences_de_son_niveau(): void
    {
        $courte = $this->demande(5);
        $longue = $this->demande(30, 20);
        $rejet = ['decision' => 'rejeter', 'commentaire' => 'Examens en cours.'];

        $this->agent([self::COURTE]);
        $this->put(route('admin.hebergement.absences.traiter', $longue->getKey()), $rejet)->assertForbidden();
        $this->agent([self::LONGUE]);
        $this->put(route('admin.hebergement.absences.traiter', $courte->getKey()), $rejet)->assertForbidden();
        $this->agent(['hebergement.absences.view']);
        $this->put(route('admin.hebergement.absences.traiter', $courte->getKey()), $rejet)->assertForbidden();
        $this->assertSame(2, AbsenceEtudiant::where('statut', 'en_attente')->count());

        // Responsable d'une autre cité : il ne signe pas pour celle-ci.
        DB::table('cite')->where('id_cite', 'cite-b')->update(['responsable_id' => 'gest-b']);
        DB::table('cite')->where('id_cite', 'cite')->update(['responsable_id' => 'gest-a']);
        $this->agent([self::COURTE], 'gest-b');
        $this->put(route('admin.hebergement.absences.traiter', $courte->getKey()), $rejet)->assertForbidden();
        $this->agent([self::COURTE], 'gest-a');
        $this->put(route('admin.hebergement.absences.traiter', $courte->getKey()), $rejet)->assertSessionHasNoErrors();
        $this->assertSame(AbsenceEtudiant::REJETEE, $courte->fresh()->statut);
    }

    public function test_l_accord_exige_une_signature_et_le_rejet_un_motif(): void
    {
        $absence = $this->demande(30);
        $url = route('admin.hebergement.absences.traiter', $absence->getKey());
        $this->agent([self::LONGUE]);

        $this->put($url, ['decision' => 'accorder'])->assertSessionHasErrors(['signature']);
        $this->put($url, ['decision' => 'accorder', 'signature' => 'data:image/png;base64,'.base64_encode('faux')])->assertSessionHasErrors(['signature']);
        $this->put($url, ['decision' => 'rejeter'])->assertSessionHasErrors(['commentaire']);
        $this->assertSame(AbsenceEtudiant::EN_ATTENTE, $absence->fresh()->statut);

        $this->put($url, ['decision' => 'accorder', 'signature' => $this->signature()])->assertSessionHasNoErrors();
        $absence->refresh();
        $this->assertSame(AbsenceEtudiant::ACCORDEE, $absence->statut);
        $this->assertSame(['agent-abs', 'Responsable agent-abs'], [$absence->decide_par, $absence->decideur_nom]);
        Storage::disk('local')->assertExists($absence->signature);

        // Une décision est définitive : ni seconde décision, ni annulation ; aucune signature orpheline.
        $this->put($url, ['decision' => 'accorder', 'signature' => $this->signature()])->assertSessionHasErrors(['absence']);
        $this->assertCount(1, Storage::disk('local')->allFiles('absences/signatures'));
        $this->etudiant()->post(route('etudiants.absences.annuler', $absence->getKey()))->assertSessionHasErrors(['absence']);
    }

    public function test_l_etudiant_telecharge_sa_fiche_quelle_que_soit_la_decision(): void
    {
        $absence = $this->demande(5);
        $vue = fn () => view('pdf.fiche-absence', ['absence' => $absence->fresh(), 'signature' => 'data:image/png;base64,AAAA'])->render();

        $this->assertStringContainsString('ne vaut pas autorisation', $vue());
        $this->assertStringContainsString('Lit 1', $vue());
        $this->assertStringNotContainsString('alt="Signature"', $vue());
        foreach (['en_attente', 'rejetee', 'annulee', 'accordee'] as $statut) {
            $absence->update(['statut' => $statut, 'decide_at' => now(), 'decideur_nom' => 'Mme KOFFI', 'commentaire_decision' => 'Remarque du service']);
            $reponse = $this->etudiant()->get(route('etudiants.absences.fiche', $absence->getKey()))->assertOk()->assertHeader('Content-Type', 'application/pdf');
            $this->assertStringStartsWith('%PDF', $reponse->getContent());
        }
        $this->assertStringContainsString('Absence autorisée', $vue());
        $this->assertStringContainsString('alt="Signature"', $vue());
        $this->assertStringContainsString('Mme KOFFI', $vue());

        // Jamais la fiche ni l'annulation d'un autre étudiant.
        $this->etudiant('other')->get(route('etudiants.absences.fiche', $absence->getKey()))->assertNotFound();
        $this->etudiant('other')->post(route('etudiants.absences.annuler', $absence->getKey()))->assertNotFound();
    }

    public function test_l_etudiant_a_un_menu_et_une_page_dedies(): void
    {
        $absence = $this->demande(5);
        $page = $this->etudiant()->page(route('etudiants.dashboard', ['section' => 'absences']));

        $this->assertSame('Etudiant/Absences', $page['component']);
        $this->assertSame([$absence->numero], array_column($page['props']['demandes'], 'numero'));
        $this->assertSame('A12', $page['props']['formulaire']['chambre']);
        $this->assertSame(['statuts' => AbsenceEtudiant::STATUTS, 'types' => AbsenceEtudiant::TYPES], $page['props']['filtres']);
        $entree = collect($page['props']['menuEtudiant'])->flatMap(fn ($groupe) => $groupe['items'])->firstWhere('page', 'absences');
        $this->assertSame(['Autorisation d’absence', true, true], [$entree['label'], $entree['active'], $entree['react']]);
    }

    public function test_le_numero_de_table_remplace_un_matricule_absent(): void
    {
        $absence = $this->demande(5);
        DB::table('demande')->where('etudiant_id', 'student')->delete();
        DB::table('demande')->insert([
            ['id_demande' => 'd-1', 'etudiant_id' => 'student', 'campagne_id' => 'campaign', 'num_table_bac' => '2501234567', 'created_at' => now()->subYear()],
            ['id_demande' => 'd-2', 'etudiant_id' => 'student', 'campagne_id' => 'campaign', 'num_table_bac' => null, 'created_at' => now()],
        ]);
        $formulaire = fn () => app(EtudiantAbsences::class)->props(Etudiant::findOrFail('student'))['formulaire'];
        $fiche = fn () => view('pdf.fiche-absence', ['absence' => $absence->fresh(), 'signature' => null])->render();
        $this->assertSame(['MAT001', null], [$formulaire()['matricule'], $formulaire()['numero_table']]);
        $this->assertStringNotContainsString('N° de table', $fiche());

        DB::table('etudiants')->where('id_etudiant', 'student')->update(['matricule' => null]);
        $this->assertSame([null, '2501234567'], [$formulaire()['matricule'], $formulaire()['numero_table']]);
        $this->assertStringContainsString('2501234567', $fiche());

        $this->agent(['hebergement.absences.view', 'hebergement.absences.export']);
        $lignes = $this->page(route('admin.hebergement.absences.index', ['q' => '25012345']))['props']['absences']['data'];
        $this->assertSame(['2501234567'], array_column($lignes, 'numero_table'));
        $this->assertStringContainsString('2501234567', $this->get(route('admin.hebergement.absences.export'))->assertOk()->streamedContent());
    }

    public function test_les_droits_admin_ouvrent_chacun_leurs_routes(): void
    {
        $attendus = [
            'hebergement.absences.view' => ['index', 'fiche'],
            self::COURTE => ['traiter'],
            self::LONGUE => ['traiter'],
            'hebergement.absences.delete' => ['destroy'],
            'hebergement.absences.export' => ['export'],
        ];
        foreach ($attendus as $droit => $autorisees) {
            $this->agent([$droit]);
            foreach (['index', 'fiche', 'traiter', 'destroy', 'export'] as $route) {
                $this->assertSame(in_array($route, $autorisees, true), app(AdminAccess::class)->allows(auth('admin')->user(), 'admin.hebergement.absences.'.$route), "$droit / $route");
            }
        }
    }

    public function test_la_page_admin_liste_filtre_exporte_et_supprime(): void
    {
        $courte = $this->demande(5);
        $longue = $this->demande(30, 20);
        DB::table('etudiants')->where('id_etudiant', 'student')->update(['telephone1' => '0700000000']);
        $longue->update(['commentaire_decision' => 'Remarque du service']);

        $this->agent(['hebergement.absences.view', self::COURTE]);
        $page = $this->page(route('admin.hebergement.absences.index'));
        $this->assertSame('Admin/Hebergement/Absences/Index', $page['component']);
        $this->assertSame(2, $page['props']['compteurs']['en_attente']);
        $this->assertNull($page['props']['urls']['export']);
        $lignes = collect($page['props']['absences']['data'])->keyBy('id');
        // Données du panneau de détails ; le lit n'est donné que s'il est dans la chambre de la demande.
        $this->assertSame(1, $lignes[$longue->getKey()]['lit']);
        $longue->chambre_id = 'ancienne';
        $this->assertNull($longue->numeroLit());
        $this->assertSame(['0700000000', 'Remarque du service'], [$lignes[$longue->getKey()]['telephone'], $lignes[$longue->getKey()]['commentaire']]);
        // Le gestionnaire voit les deux demandes mais ne traite que la courte.
        $this->assertNotNull($lignes[$courte->getKey()]['urls']['traiter']);
        $this->assertNull($lignes[$longue->getKey()]['urls']['traiter']);
        $this->assertNull($lignes[$courte->getKey()]['urls']['supprimer']);
        $filtree = $this->page(route('admin.hebergement.absences.index', ['type' => 'longue', 'q' => 'kouame']));
        $this->assertSame([$longue->numero], array_column($filtree['props']['absences']['data'], 'numero'));
        $this->get(route('admin.hebergement.absences.fiche', $courte->getKey()))->assertOk()->assertHeader('Content-Type', 'application/pdf');

        $this->agent(['hebergement.absences.export']);
        $courte->update(['motif' => '=HYPERLINK("http://exemple")']);
        $csv = $this->get(route('admin.hebergement.absences.export', ['type' => 'courte']))->assertOk()->streamedContent();
        $this->assertStringContainsString($courte->numero, $csv);
        $this->assertStringNotContainsString($longue->numero, $csv);
        $this->assertStringContainsString("'=HYPERLINK", $csv);
        $this->get(route('admin.hebergement.absences.export', ['format' => 'pdf']))->assertOk()->assertHeader('Content-Type', 'application/pdf');

        $this->agent(['hebergement.absences.view', 'hebergement.absences.delete']);
        // Sans motif, rien n'est supprimé.
        $this->delete(route('admin.hebergement.absences.destroy', $courte->getKey()), ['motif' => '  '])->assertSessionHasErrors(['motif']);
        $this->assertNotSoftDeleted('absences_etudiants', ['id_absence' => $courte->getKey()]);
        $this->delete(route('admin.hebergement.absences.destroy', $courte->getKey()), ['motif' => 'Demande en double'])->assertSessionHasNoErrors();
        $this->assertSoftDeleted('absences_etudiants', ['id_absence' => $courte->getKey(), 'supprime_par' => 'agent-abs', 'motif_suppression' => 'Demande en double']);
        $this->assertSame([$longue->numero], array_column($this->page(route('admin.hebergement.absences.index'))['props']['absences']['data'], 'numero'));
        // L'étudiant garde la demande supprimée, avec le motif et sa fiche, sans pouvoir l'annuler.
        $demandes = collect(app(EtudiantAbsences::class)->props(Etudiant::findOrFail('student'))['demandes'])->keyBy('id');
        $this->assertCount(2, $demandes);
        $this->assertSame([now()->format('d/m/Y'), 'Demande en double', null], [
            $demandes[$courte->getKey()]['supprimeeLe'], $demandes[$courte->getKey()]['motifSuppression'], $demandes[$courte->getKey()]['urls']['annuler'],
        ]);
        $this->assertNull($demandes[$longue->getKey()]['supprimeeLe']);
        $this->etudiant()->get(route('etudiants.absences.fiche', $courte->getKey()))->assertOk();
        $this->etudiant()->post(route('etudiants.absences.annuler', $courte->getKey()))->assertNotFound();
    }

    public function test_api_absence_suivi_annulation_et_confidentialite(): void
    {
        $this->withoutMiddleware([\App\Http\Middleware\AuthenticateStudentApi::class, \App\Http\Middleware\LogUserActivity::class]);
        $this->etudiant();
        $url = '/api/V1/absences';
        $id = $this->postJson($url, $this->donnees(3))->assertCreated()->assertJsonPath('data.statut', 'en_attente')->json('data.id');
        $this->getJson($url.'?statut=en_attente')->assertOk()->assertJsonPath('data.demandes.total', 1);
        $this->getJson($url.'/'.$id)->assertOk()->assertJsonMissingPath('data.signature');
        $this->postJson($url.'/'.$id.'/annulation')->assertOk()->assertJsonPath('data.statut', 'annulee');
        AbsenceEtudiant::whereKey($id)->update(['etudiant_id' => 'autre']);
        $this->getJson($url.'/'.$id)->assertNotFound();
    }
}
