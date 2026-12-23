<?php

namespace Tests\Feature;

use App\Models\Etudiant;
use App\Services\EtudiantAnnonces;
use App\Services\EtudiantMenu;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Page React « Annonces » de l'espace étudiant (Etudiant/Annonces, `?section=annonce`). */
class StudentAnnouncementsPageTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');

        Schema::create('annonces', function (Blueprint $t) {
            $t->string('id_annonce')->primary();
            foreach (['titre', 'statut', 'priorite', 'audience', 'created_by', 'updated_by', 'deleted_by'] as $f) {
                $t->string($f)->nullable();
            }
            foreach (['contenu', 'canaux', 'audience_cible', 'pieces_jointes'] as $f) {
                $t->text($f)->nullable();
            }
            foreach (['date_publication', 'date_expiration', 'date_planification'] as $f) {
                $t->timestamp($f)->nullable();
            }
            foreach (['vues', 'clics', 'reactions'] as $f) {
                $t->integer($f)->default(0);
            }
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('users', function (Blueprint $t) {
            $t->string('id_user')->primary();
            $t->string('code')->nullable();
            $t->string('name')->nullable();
            $t->softDeletes();
        });
        Schema::create('etudiants', function (Blueprint $t) {
            $t->string('nom')->nullable();
            $t->string('prenoms')->nullable();
            $t->string('id_etudiant')->primary();
            $t->softDeletes();
        });
        Schema::create('chambre', function (Blueprint $t) {
            $t->string('id_chambre')->primary();
            $t->string('cite_id');
            $t->string('batiment_id');
            $t->softDeletes();
        });
        Schema::create('assignation_chambres', function (Blueprint $t) {
            $t->string('id_assignation')->primary();
            $t->string('etudiant_id');
            $t->string('chambre_id');
            $t->string('statut');
            $t->timestamp('date_assignation');
            $t->timestamp('date_fin')->nullable();
        });

        (require database_path('migrations/2026_10_23_000001_create_annonce_likes.php'))->up();
        (require database_path('migrations/2026_12_16_000002_create_annonce_lectures.php'))->up();
        (require database_path('migrations/2026_12_16_000003_add_date_modification_to_annonces.php'))->up();

        DB::table('users')->insert(['id_user' => 'admin', 'code' => 'ADM1', 'name' => 'Service hébergement']);
        DB::table('etudiants')->insert([['id_etudiant' => 'a'], ['id_etudiant' => 'b']]);
    }

    /** Insertion directe : pas de diffusion (hooks du modèle Annonce). */
    private function annonce(string $id, array $donnees = []): void
    {
        DB::table('annonces')->insert(array_merge([
            'id_annonce' => $id, 'titre' => 'Annonce '.$id, 'contenu' => '<p>Bonjour <strong>résident</strong></p>',
            'canaux' => json_encode(['flux']), 'audience' => 'all', 'statut' => 'publie', 'priorite' => 'normale',
            'date_publication' => now()->subDay(), 'created_by' => 'ADM1',
        ], $donnees));
    }

    private function props(array $query = []): array
    {
        return app(EtudiantAnnonces::class)->props(Etudiant::findOrFail('a'), Request::create('/etudiant/dashboard', 'GET', ['section' => 'annonce'] + $query));
    }

    public function test_api_annonces_utilise_les_liens_mobiles_et_respecte_la_visibilite(): void
    {
        $this->withoutMiddleware([\App\Http\Middleware\AuthenticateStudentApi::class, \App\Http\Middleware\LogUserActivity::class]);
        $this->actingAs(Etudiant::findOrFail('a'), 'etudiant');
        $this->annonce('visible');
        $this->annonce('cachee', ['statut' => 'brouillon']);
        $url = '/api/V1/annonces';
        $this->getJson($url)->assertOk()->assertJsonCount(1, 'data.annonces')
            ->assertJsonPath('data.annonces.0.urlLecture', url($url.'/visible/lecture'));
        $this->postJson($url.'/visible/lecture')->assertOk()->assertJsonPath('data.lue', true);
        $this->postJson($url.'/visible/jaime')->assertOk()->assertJsonPath('data.aime', true);
        $this->getJson($url)->assertJsonPath('data.compteurs.nonLues', 0);
        $this->postJson($url.'/cachee/jaime')->assertUnprocessable();
    }

    public function test_only_visible_announcements_are_listed_with_counters(): void
    {
        $this->annonce('urgent', ['priorite' => 'urgente', 'titre' => 'Coupure d’eau', 'contenu' => '<p>Coupure&nbsp;d’eau <em>demain</em></p><p>de 8h à 12h</p>',
            'pieces_jointes' => json_encode(['https://cdn.test/annonce/planning.pdf', 'https://cdn.test/annonce/def.png'])]);
        $this->annonce('ancienne', ['date_publication' => now()->subDays(10)]);
        $this->annonce('ciblee', ['priorite' => 'haute', 'audience' => 'specific', 'audience_cible' => json_encode(['etudiants' => ['a']])]);
        $this->annonce('autre-etudiant', ['audience' => 'specific', 'audience_cible' => json_encode(['etudiants' => ['b']])]);
        $this->annonce('email', ['canaux' => json_encode(['email'])]);
        $this->annonce('expiree', ['date_expiration' => now()->subHour()]);
        $this->annonce('brouillon', ['statut' => 'brouillon']);

        $props = $this->props();

        $this->assertSame(['toutes' => 3, 'lues' => 0, 'nonLues' => 3], $props['compteurs']);
        $this->assertSame(['urgent', 'ciblee', 'ancienne'], array_column($props['annonces'], 'id'));
        $urgente = $props['annonces'][0];
        $this->assertSame(['cle' => 'urgente', 'libelle' => 'Urgente', 'ton' => 'danger'], $urgente['priorite']);
        $this->assertSame('Coupure d’eau demain de 8h à 12h', str_replace("\u{a0}", ' ', $urgente['extrait']));
        // Canaux de diffusion et auteur ne sont pas communiqués à l'étudiant.
        $this->assertArrayNotHasKey('auteur', $urgente);
        $this->assertArrayNotHasKey('canaux', $urgente);
        $this->assertSame([['url' => route('etudiants.annonce.piece-jointe', ['urgent', 0]), 'nom' => 'planning.pdf', 'image' => false]], $urgente['piecesJointes']);
        $this->assertSame(3, $props['pagination']['total']);
        $this->assertNull($props['selection']);
    }

    public function test_priority_filter_search_and_shared_link(): void
    {
        $this->annonce('urgent', ['priorite' => 'urgente', 'titre' => 'Coupure d’eau', 'canaux' => json_encode(['flux', 'sms'])]);
        $this->annonce('fete', ['priorite' => 'haute', 'titre' => 'Fête de la résidence', 'contenu' => '<p>Rendez-vous au 100% foyer</p>']);
        $this->annonce('autre-etudiant', ['audience' => 'specific', 'audience_cible' => json_encode(['etudiants' => ['b']])]);

        $props = $this->props();
        $this->assertSame(['Normale', 'Haute', 'Urgente'], array_column($props['priorites'], 'libelle'));
        $this->assertSame('Haute', $props['annonces'][1]['priorite']['libelle']);

        $this->assertSame(['urgent'], array_column($this->props(['priorite' => 'urgente'])['annonces'], 'id'));
        $this->assertSame(['priorite' => '', 'search' => ''], $this->props(['priorite' => 'max'])['filtres']);
        // Plus de filtre par canal : un ancien lien `?canal=` affiche toutes les annonces.
        $this->assertCount(2, $this->props(['canal' => 'sms'])['annonces']);

        $recherche = $this->props(['search' => '  fête  ']);
        $this->assertSame('fête', $recherche['filtres']['search']);
        $this->assertSame(['fete'], array_column($recherche['annonces'], 'id'));
        // Les jokers SQL saisis sont recherchés littéralement.
        $this->assertSame(['fete'], array_column($this->props(['search' => '100%'])['annonces'], 'id'));
        $this->assertSame([], $this->props(['search' => '_oupure'])['annonces']);
        // Les compteurs ne dépendent pas de la recherche.
        $this->assertSame(2, $recherche['compteurs']['toutes']);

        $this->assertSame('fete', $this->props(['annonce' => 'fete'])['selection']['id']);
        $this->assertNull($this->props(['annonce' => 'autre-etudiant'])['selection']);
    }

    public function test_like_toggles_once_per_student_and_only_on_visible_announcements(): void
    {
        $this->annonce('info', ['reactions' => 4]);
        $this->annonce('autre-etudiant', ['audience' => 'specific', 'audience_cible' => json_encode(['etudiants' => ['b']])]);
        $service = app(EtudiantAnnonces::class);
        $etudiant = Etudiant::findOrFail('a');

        $this->assertFalse($this->props()['annonces'][0]['aime']);
        $this->assertTrue($service->basculerJaime($etudiant, 'info'));
        $annonce = $this->props()['annonces'][0];
        $this->assertTrue($annonce['aime']);
        $this->assertSame(5, $annonce['jaimes']);
        $this->assertSame(route('etudiants.annonce.jaime', 'info'), $annonce['urlJaime']);
        $this->assertTrue($this->props(['annonce' => 'info'])['selection']['aime']);
        $this->assertDatabaseCount('annonce_likes', 1);

        $this->assertFalse($service->basculerJaime($etudiant, 'info'));
        $this->assertFalse($this->props()['annonces'][0]['aime']);
        $this->assertSame(4, (int) DB::table('annonces')->where('id_annonce', 'info')->value('reactions'));
        $this->assertDatabaseCount('annonce_likes', 0);

        try {
            $service->basculerJaime($etudiant, 'autre-etudiant');
            $this->fail('Une annonce non visible ne doit pas pouvoir être aimée.');
        } catch (\Illuminate\Validation\ValidationException) {
            $this->assertDatabaseCount('annonce_likes', 0);
        }
    }

    public function test_list_dates_are_short_like_a_mailbox(): void
    {
        $this->travelTo('2026-12-16 18:00:00');
        $this->annonce('jour', ['date_publication' => '2026-12-16 14:37:00']);
        $this->annonce('annee', ['date_publication' => '2026-12-05 09:00:00']);
        $this->annonce('passee', ['date_publication' => '2025-11-03 09:00:00']);

        $this->assertSame(['14:37', '5 déc.', '03/11/2025'], array_column($this->props()['annonces'], 'dateCourte'));
    }

    public function test_announcements_modified_after_publication_are_flagged(): void
    {
        $this->annonce('modifiee', ['date_publication' => '2026-12-05 09:00:00', 'date_modification' => '2026-12-06 10:30:00']);
        $this->annonce('inchangee', ['date_publication' => '2026-12-04 09:00:00']);
        $this->annonce('republiee', ['date_publication' => '2026-12-03 09:00:00', 'date_modification' => '2026-12-02 10:30:00']);
        $this->travelTo('2026-12-16 18:00:00');

        $this->assertSame([formatDateFr('2026-12-06').' à 10:30', null, null], array_column($this->props()['annonces'], 'modifieeLe'));
    }

    public function test_attached_images_are_displayed_only_to_the_students_concerned(): void
    {
        Storage::fake('public');
        Storage::disk('public')->put('annonce/affiche.JPG', 'contenu-image');
        $pieces = ['/annonce/affiche.JPG', '/annonce/absent.pdf', 'https://cdn.test/annonce/externe.png'];
        $this->annonce('info', ['pieces_jointes' => json_encode($pieces)]);
        // Anciennes annonces : liste encodée deux fois.
        $this->annonce('ancienne', ['pieces_jointes' => json_encode(json_encode(['/annonce/affiche.JPG'])), 'date_publication' => now()->subDays(3)]);
        $this->annonce('autre-etudiant', ['pieces_jointes' => json_encode($pieces), 'audience' => 'specific', 'audience_cible' => json_encode(['etudiants' => ['b']])]);

        $annonces = $this->props()['annonces'];
        $this->assertSame([true, false, true], array_column($annonces[0]['piecesJointes'], 'image'));
        $this->assertSame(['affiche.JPG'], array_column($annonces[1]['piecesJointes'], 'nom'));

        $this->actingAs(Etudiant::findOrFail('a'), 'etudiant');
        $url = fn (string $annonce, int $index) => route('etudiants.annonce.piece-jointe', [$annonce, $index]);
        $this->assertSame('contenu-image', $this->get($url('info', 0))->assertOk()->streamedContent());
        $this->get($url('info', 1))->assertNotFound();
        $this->get($url('info', 2))->assertRedirect('https://cdn.test/annonce/externe.png');
        $this->get($url('info', 3))->assertNotFound();
        $this->get($url('autre-etudiant', 0))->assertNotFound();
    }

    public function test_unread_count_decreases_when_an_announcement_is_opened(): void
    {
        $this->annonce('info');
        $this->annonce('ciblee', ['audience' => 'specific', 'audience_cible' => json_encode(['etudiants' => ['a']])]);
        $this->annonce('autre-etudiant', ['audience' => 'specific', 'audience_cible' => json_encode(['etudiants' => ['b']])]);
        $this->annonce('expiree', ['date_expiration' => now()->subHour()]);
        $service = app(EtudiantAnnonces::class);
        [$a, $b] = [Etudiant::findOrFail('a'), Etudiant::findOrFail('b')];

        $this->assertSame([2, 2], [$service->nonLues($a), $service->nonLues($b)]);
        $this->assertSame([false, false], array_column($this->props()['annonces'], 'lue'));

        $service->marquerLue($a, 'info');
        $service->marquerLue($a, 'info');
        $this->assertDatabaseCount('annonce_lectures', 1);
        // Vues affichées à l'administration : une par étudiant, même s'il rouvre l'annonce.
        $this->assertSame(['info' => 1], EtudiantAnnonces::vues(['info', 'ciblee'])->all());
        // La lecture est propre à chaque étudiant.
        $this->assertSame([1, 2], [$service->nonLues($a), $service->nonLues($b)]);
        $annonce = collect($this->props()['annonces'])->firstWhere('id', 'info');
        $this->assertTrue($annonce['lue']);
        $this->assertSame(['toutes' => 2, 'lues' => 1, 'nonLues' => 1], $this->props()['compteurs']);
        $this->assertSame(route('etudiants.annonce.lecture', 'info'), $annonce['urlLecture']);

        $this->expectException(\Illuminate\Validation\ValidationException::class);
        $service->marquerLue($a, 'autre-etudiant');
    }

    public function test_menu_badge_shows_unread_announcements(): void
    {
        $this->annonce('info');
        $this->annonce('urgent', ['priorite' => 'urgente']);
        $this->mock(\App\Http\Services\NouvelleDemandeService::class)->shouldReceive('estDejaResident')->andReturn(true);
        $etudiant = Etudiant::findOrFail('a');
        $badges = function () use ($etudiant) {
            $requete = Request::create('/etudiant/dashboard');
            $requete->setUserResolver(fn () => $etudiant);

            return collect(app(EtudiantMenu::class)->groupes($requete))->flatMap(fn ($groupe) => $groupe['items'])->pluck('badge', 'label');
        };

        $this->assertSame(2, $badges()['Annonces']);
        $this->assertSame(2, $badges()->sum());

        // Ouverture d'une annonce depuis la page : appel en arrière-plan, sans rechargement.
        $this->actingAs($etudiant, 'etudiant')->postJson(route('etudiants.annonce.lecture', 'info'))->assertNoContent();
        $this->assertSame(1, $badges()['Annonces']);

        // Table absente (migration pas encore passée) : le menu reste disponible, sans badge.
        Schema::drop('annonce_lectures');
        $this->assertSame(0, $badges()['Annonces']);
    }

    public function test_section_is_served_by_react(): void
    {
        $this->assertContains('annonce', EtudiantMenu::SECTIONS_REACT);
        $this->assertFileDoesNotExist(resource_path('views/etudiant/annonce.blade.php'));
    }
}
