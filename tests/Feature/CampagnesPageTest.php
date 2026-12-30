<?php

namespace Tests\Feature;

use App\Http\Controllers\admin\immobilier\campagnes_admission\CampagnesAdmissionController;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** Page des campagnes passée en Inertia + React : liste, détail et formulaire de création. */
class CampagnesPageTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');

        Schema::create('campagne', function (Blueprint $t) {
            $t->string('id_campagne')->primary();
            foreach (['libelle', 'description', 'annee_campagne', 'created_by', 'updated_by', 'deleted_by'] as $column) {
                $t->string($column)->nullable();
            }
            $t->string('statut')->default('planifier'); // comme le schéma MySQL
            $t->integer('annee_debut')->nullable(); $t->integer('annee_fin')->nullable();
            foreach (['periode_debut', 'periode_fin', 'date_echeance_demande', 'date_echeance_contrat'] as $column) {
                $t->date($column)->nullable();
            }
            foreach (['admission', 'readmission', 'pmr', 'internationnaux', 'redoublement', 'is_participate', 'is_discipline', 'lien_demande_masque'] as $column) {
                $t->boolean($column)->nullable()->default(false);
            }
            $t->float('moyenne_min')->nullable(); $t->float('distance_min')->nullable(); $t->integer('pourcentage_validate')->nullable();
            $t->dateTime('suspendue_at')->nullable(); $t->text('motif_suspension')->nullable(); $t->string('suspendue_par')->nullable();
            foreach (['L1', 'L2', 'L3', 'M1', 'M2', 'D1', 'D2', 'D3'] as $niveau) {
                $t->integer("age_{$niveau}_max")->nullable();
            }
            $t->timestamps(); $t->softDeletes();
        });
        Schema::create('residence_campagne', function (Blueprint $t) {
            $t->string('id_residence_campagne')->primary(); $t->string('campagne_id'); $t->string('cite_id'); $t->timestamps(); $t->softDeletes();
        });
        Schema::create('document_campagne', function (Blueprint $t) {
            $t->string('id_document_campagne')->primary(); $t->string('id_campagne'); $t->string('document_id'); $t->timestamps(); $t->softDeletes();
        });
        Schema::create('document', function (Blueprint $t) {
            $t->string('id_document')->primary(); $t->string('name'); $t->string('slug')->nullable(); $t->integer('statut')->default(1);
            $t->boolean('champs_requis')->default(false); $t->integer('ordre_affiche')->default(0);
            $t->timestamps(); $t->softDeletes();
        });
        Schema::create('cite', function (Blueprint $t) {
            $t->string('id_cite')->primary(); $t->string('name'); $t->string('statut')->nullable(); $t->timestamps(); $t->softDeletes();
        });
        Schema::create('batiment', function (Blueprint $t) {
            $t->string('id_batiment')->primary(); $t->string('name'); $t->string('cite_id')->nullable(); $t->timestamps(); $t->softDeletes();
        });
        Schema::create('chambre', function (Blueprint $t) {
            $t->string('id_chambre')->primary(); $t->string('numero_chambre')->nullable(); $t->string('batiment_id')->nullable();
            $t->string('etat')->default('disponible'); $t->integer('capacite_max')->default(1); $t->timestamps(); $t->softDeletes();
        });

        // Dossiers rattachés à une campagne : ils empêchent sa suppression.
        Schema::create('demande', function (Blueprint $t) {
            $t->string('id_demande')->primary(); $t->string('etudiant_id')->nullable(); $t->string('campagne_id'); $t->timestamps(); $t->softDeletes();
        });
        Schema::create('assignation_chambres', function (Blueprint $t) {
            $t->string('id_assignation')->primary(); $t->string('etudiant_id')->nullable(); $t->string('chambre_id')->nullable();
            $t->string('campagne_id'); $t->string('statut')->default('confirmee');
            $t->dateTime('date_assignation')->nullable(); $t->dateTime('date_fin')->nullable(); $t->timestamps();
        });
        // Clôture d'une campagne : libérations de chambre (demandes de sortie) et motifs de clôture.
        (require database_path('migrations/2026_08_10_000005_create_departure_requests_and_settlements.php'))->up();
        (require database_path('migrations/2026_08_31_000010_complete_departure_workflow.php'))->up();
        (require database_path('migrations/2026_12_18_000004_create_motifs_cloture_table.php'))->up();
        (require database_path('migrations/2026_12_18_000005_add_suppression_to_motifs_cloture.php'))->up();
        (require database_path('migrations/2026_12_18_000007_add_cloture_to_campagne.php'))->up();
        (require database_path('migrations/2026_12_30_000002_add_campagne_cloturee_to_departure_requests.php'))->up();
        Schema::create('admission_derogations', function (Blueprint $t) {
            $t->id(); $t->string('campagne_id')->nullable(); $t->timestamps();
        });
        // Critères d'admission / de réadmission : état affiché dans la liste.
        (require database_path('migrations/2026_11_11_000001_create_campagne_regles_table.php'))->up();
        (require database_path('migrations/2026_11_11_000002_add_volet_to_campagne_regles.php'))->up();

        DB::table('cite')->insert([
            ['id_cite' => 'cA', 'name' => 'Cité A', 'statut' => 'ouvert'],
            ['id_cite' => 'cF', 'name' => 'Cité fermée', 'statut' => 'ferme'],
        ]);
        DB::table('batiment')->insert(['id_batiment' => 'b1', 'name' => 'Bâtiment 1', 'cite_id' => 'cA']);
        DB::table('chambre')->insert([
            ['id_chambre' => 'r1', 'numero_chambre' => '101', 'batiment_id' => 'b1', 'etat' => 'disponible', 'capacite_max' => 2],
            ['id_chambre' => 'r2', 'numero_chambre' => '102', 'batiment_id' => 'b1', 'etat' => 'disponible', 'capacite_max' => 3],
            ['id_chambre' => 'r3', 'numero_chambre' => '103', 'batiment_id' => 'b1', 'etat' => 'occupee', 'capacite_max' => 2],
        ]);
        DB::table('document')->insert([
            ['id_document' => 'd1', 'name' => 'Certificat de scolarité', 'statut' => 1, 'champs_requis' => true],
            ['id_document' => 'd2', 'name' => 'Ancien document', 'statut' => 0, 'champs_requis' => false],
        ]);
        DB::table('campagne')->insert([
            [
                'id_campagne' => 'k1', 'libelle' => 'Campagne principale 2025', 'annee_campagne' => '2025-2026', 'description' => 'Campagne principale', 'statut' => 'active',
                'periode_debut' => '2025-09-01', 'periode_fin' => '2025-10-31', 'date_echeance_demande' => '2025-11-15', 'date_echeance_contrat' => '2025-11-30',
                'admission' => true, 'readmission' => true, 'moyenne_min' => 10.5, 'age_L1_max' => 22, 'age_L2_max' => 23, 'created_at' => now(),
            ],
            [
                'id_campagne' => 'k2', 'libelle' => null, 'annee_campagne' => '2026-2027', 'description' => null, 'statut' => 'planifier',
                'periode_debut' => '2026-09-01', 'periode_fin' => '2026-10-31', 'date_echeance_demande' => null, 'date_echeance_contrat' => null,
                'admission' => false, 'readmission' => true, 'moyenne_min' => null, 'age_L1_max' => null, 'age_L2_max' => null, 'created_at' => now()->subDay(),
            ],
        ]);
        DB::table('residence_campagne')->insert(['id_residence_campagne' => 'rc1', 'campagne_id' => 'k1', 'cite_id' => 'cA']);
        DB::table('document_campagne')->insert(['id_document_campagne' => 'dc1', 'id_campagne' => 'k1', 'document_id' => 'd1']);

        $this->actingAs(new User(['id_user' => 'actor', 'role_id' => 1, 'name' => 'Admin']), 'admin');
    }

    public function test_liste_des_campagnes_rendue_avec_inertia(): void
    {
        $page = $this->page('campagnes', '/admin/gestion-hebergement/campagnes_admissions/campagnes');

        $this->assertSame('Admin/Hebergement/Campagnes/Index', $page['component']);
        $props = $page['props'];
        $this->assertSame('tous', $props['etat']);
        $this->assertSame(['active' => 1, 'terminer' => 0, 'planifier' => 1, 'total' => 2], $props['stats']);
        $this->assertSame(['k1', 'k2'], array_column($props['campagnes']['data'], 'id'));

        $k1 = $props['campagnes']['data'][0];
        $this->assertSame('2025-09-01', $k1['periode_debut']);
        $this->assertSame('Campagne principale 2025', $k1['libelle']);
        $this->assertNull($props['campagnes']['data'][1]['libelle']);
        $this->assertSame([['name' => 'Cité A', 'places' => 5]], $k1['residences']);
        $this->assertSame(['Certificat de scolarité'], $k1['documents']);
        $this->assertSame(['L1' => 22, 'L2' => 23], $k1['criteres']['ages']);
        $this->assertTrue($k1['conditions']['admission']);
        $this->assertFalse($k1['conditions']['pmr']);
        // État de la campagne : clôturée une fois l'échéance des contrats passée, en cours sans échéance renseignée.
        $this->assertSame('2025-11-30', $k1['date_echeance_contrat']);
        $this->assertTrue($k1['cloturee']);
        $this->assertNull($props['campagnes']['data'][1]['date_echeance_contrat']);
        $this->assertFalse($props['campagnes']['data'][1]['cloturee']);
        $this->assertNotNull($props['urls']['create']);
    }

    public function test_campagnes_filtrees_par_statut(): void
    {
        $props = $this->page('campagnes', '/admin/gestion-hebergement/campagnes_admissions/campagnes/planifier', ['etat' => 'planifier'])['props'];
        $this->assertSame('planifier', $props['etat']);
        $this->assertSame(['k2'], array_column($props['campagnes']['data'], 'id'));

        // Un filtre inconnu affiche toutes les campagnes.
        $inconnu = $this->page('campagnes', '/admin/gestion-hebergement/campagnes_admissions/campagnes/nimporte', ['etat' => 'nimporte'])['props'];
        $this->assertSame('tous', $inconnu['etat']);
        $this->assertCount(2, $inconnu['campagnes']['data']);
    }

    public function test_recherche_et_filtres_annee_et_statut_des_campagnes(): void
    {
        $uri = '/admin/gestion-hebergement/campagnes_admissions/campagnes';

        // Par défaut : aucune recherche ; les années universitaires proposées, la plus récente d'abord.
        $defaut = $this->page('campagnes', $uri)['props'];
        $this->assertSame(['q' => '', 'annee' => '', 'cloture' => ''], $defaut['filters']);
        $this->assertSame(['2026-2027', '2025-2026'], $defaut['annees']);
        $this->assertSame(['k1', 'k2'], array_column($defaut['campagnes']['data'], 'id'));

        // Recherche insensible à la casse sur le libellé, l'année ou la description.
        $this->assertSame(['k1'], array_column($this->page('campagnes', $uri.'?q=PRINCIPALE')['props']['campagnes']['data'], 'id'));
        $this->assertSame([], $this->page('campagnes', $uri.'?q=introuvable')['props']['campagnes']['data']);

        // Filtre par année universitaire ; une année inconnue est ignorée.
        $this->assertSame(['k2'], array_column($this->page('campagnes', $uri.'?annee=2026-2027')['props']['campagnes']['data'], 'id'));
        $inconnue = $this->page('campagnes', $uri.'?annee=1990-1991')['props'];
        $this->assertSame('', $inconnue['filters']['annee']);
        $this->assertCount(2, $inconnue['campagnes']['data']);

        // Année et statut se combinent ; changer de statut conserve la recherche et l'année.
        $combine = $this->page('campagnes', $uri.'/active?annee=2026-2027&q=campagne', ['etat' => 'active'])['props'];
        $this->assertSame([], $combine['campagnes']['data']);
        $this->assertStringContainsString('annee=2026-2027', $combine['urls']['filtres']['planifier']);
        $this->assertStringContainsString('q=campagne', $combine['urls']['filtres']['planifier']);
    }

    public function test_filtre_par_etat_de_la_campagne(): void
    {
        $uri = '/admin/gestion-hebergement/campagnes_admissions/campagnes';

        // k1 : contrats échus le 2025-11-30 (clôturée) ; k2 : échéance non renseignée (en cours).
        $cloturees = $this->page('campagnes', $uri.'?cloture=cloturee')['props'];
        $this->assertSame(['k1'], array_column($cloturees['campagnes']['data'], 'id'));
        $this->assertSame('cloturee', $cloturees['filters']['cloture']);
        $this->assertSame(['k2'], array_column($this->page('campagnes', $uri.'?cloture=en_cours')['props']['campagnes']['data'], 'id'));

        // Valeur inconnue ignorée ; l'état est conservé en changeant de période de dépôt.
        $inconnu = $this->page('campagnes', $uri.'?cloture=autre')['props'];
        $this->assertSame('', $inconnu['filters']['cloture']);
        $this->assertCount(2, $inconnu['campagnes']['data']);
        $this->assertStringContainsString('cloture=cloturee', $cloturees['urls']['filtres']['active']);
    }

    public function test_formulaire_de_creation_propose_les_cites_ouvertes_et_documents_actifs(): void
    {
        $page = $this->page('createCampagne', '/admin/gestion-hebergement/campagnes_admissions/campagnes/nouvelle');

        $this->assertSame('Admin/Hebergement/Campagnes/Create', $page['component']);
        $this->assertSame([['id' => 'cA', 'name' => 'Cité A', 'chambres' => 2]], $page['props']['residences']);
        // Documents actifs seulement, avec leur caractère obligatoire (affiché sur la carte de sélection).
        $this->assertSame([['id' => 'd1', 'name' => 'Certificat de scolarité', 'requis' => true]], $page['props']['documents']);
        $this->assertNotNull($page['props']['urls']['submit']);
        // Ajout d'un document depuis l'assistant, à la suite des documents existants (2 en base).
        $this->assertSame(route('admin.hebergement.parametrage-herb.document.store'), $page['props']['urls']['documentStore']);
        $this->assertSame(3, $page['props']['ordreDocumentSuivant']);
    }

    public function test_creation_d_une_campagne_puis_retour_a_la_liste(): void
    {
        $this->withoutMiddleware();

        $this->post(route('admin.hebergement.campagnes_admission.post_campagnes'), $this->donnees())
            ->assertRedirect(route('admin.hebergement.campagnes_admission.campagnes'))
            ->assertSessionHas('success');

        $campagne = DB::table('campagne')->where('annee_campagne', '2030-2031')->first();
        $this->assertNotNull($campagne);
        $this->assertSame('Campagne de test', $campagne->libelle);
        // Le type choisi renseigne admission / réadmission ; le reste du public et les critères ne sont pas paramétrés.
        $this->assertSame(1, (int) $campagne->admission);
        $this->assertSame(1, (int) $campagne->readmission);
        foreach (['internationnaux', 'pmr', 'redoublement', 'is_discipline', 'moyenne_min', 'age_L1_max', 'date_echeance_demande'] as $champ) {
            $this->assertNull($campagne->{$champ}, $champ);
        }
        $this->assertSame('2031-07-31', substr((string) $campagne->date_echeance_contrat, 0, 10));
        $this->assertSame(['cA'], DB::table('residence_campagne')->where('campagne_id', $campagne->id_campagne)->pluck('cite_id')->all());
        $this->assertSame(['d1'], DB::table('document_campagne')->where('id_campagne', $campagne->id_campagne)->pluck('document_id')->all());
    }

    public function test_le_libelle_est_obligatoire(): void
    {
        $this->withoutMiddleware();

        $this->from(route('admin.hebergement.campagnes_admission.create_campagne'))
            ->post(route('admin.hebergement.campagnes_admission.post_campagnes'), $this->donnees(['libelle' => '']))
            ->assertSessionHasErrors('libelle');
        $this->from(route('admin.hebergement.campagnes_admission.edit_campagne', 'k2'))
            ->put(route('admin.hebergement.campagnes_admission.update_campagne', 'k2'), $this->donnees(['libelle' => str_repeat('a', 151)]))
            ->assertSessionHasErrors('libelle');
        $this->assertSame(0, DB::table('campagne')->where('annee_campagne', '2030-2031')->count());
    }

    public function test_le_type_de_campagne_est_obligatoire_et_renseigne_le_public(): void
    {
        $this->withoutMiddleware();

        $this->from(route('admin.hebergement.campagnes_admission.create_campagne'))
            ->post(route('admin.hebergement.campagnes_admission.post_campagnes'), $this->donnees(['type' => '']))
            ->assertSessionHasErrors('type');
        $this->from(route('admin.hebergement.campagnes_admission.create_campagne'))
            ->post(route('admin.hebergement.campagnes_admission.post_campagnes'), $this->donnees(['type' => 'inconnu']))
            ->assertSessionHasErrors('type');
        $this->assertSame(0, DB::table('campagne')->where('annee_campagne', '2030-2031')->count());
        $this->flushSession();

        $this->post(route('admin.hebergement.campagnes_admission.post_campagnes'), $this->donnees(['type' => 'admission']))
            ->assertSessionHasNoErrors();
        $creee = DB::table('campagne')->where('annee_campagne', '2030-2031')->first();
        $this->assertSame([1, 0], [(int) $creee->admission, (int) $creee->readmission]);

        $this->put(route('admin.hebergement.campagnes_admission.update_campagne', 'k1'), $this->donnees(['type' => 'readmission']))
            ->assertSessionHasNoErrors();
        $modifiee = DB::table('campagne')->where('id_campagne', 'k1')->first();
        $this->assertSame([0, 1], [(int) $modifiee->admission, (int) $modifiee->readmission]);
    }

    public function test_la_description_est_facultative(): void
    {
        $this->withoutMiddleware();

        $this->post(route('admin.hebergement.campagnes_admission.post_campagnes'), $this->donnees(['description' => '']))
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success');
        $this->assertEmpty(DB::table('campagne')->where('annee_campagne', '2030-2031')->value('description'));
    }

    public function test_la_liste_propose_modifier_et_supprimer(): void
    {
        $k1 = $this->page('campagnes', '/admin/gestion-hebergement/campagnes_admissions/campagnes')['props']['campagnes']['data'][0];

        $this->assertSame(route('admin.hebergement.campagnes_admission.edit_campagne', 'k1'), $k1['urls']['edit']);
        $this->assertSame(route('admin.hebergement.campagnes_admission.destroy_campagne', 'k1'), $k1['urls']['destroy']);
    }

    public function test_la_liste_mene_a_la_page_des_criteres(): void
    {
        [$k1, $k2] = $this->page('campagnes', '/admin/gestion-hebergement/campagnes_admissions/campagnes')['props']['campagnes']['data'];
        $aParametrer = ['etat' => 'a_parametrer', 'version' => null, 'brouillon' => false];
        $this->assertSame(['admission' => $aParametrer, 'readmission' => $aParametrer], $k1['criteres_etat']);
        // Un seul bouton par campagne, vers la page des critères (les niveaux dépendent du type de campagne).
        $this->assertSame(route('admin.hebergement.parametrage-herb.criteres-campagne.index', ['campagne_id' => 'k1']), $k1['urls']['criteres']);
        // k2 n'ouvre que la réadmission : pas d'état pour l'admission.
        $this->assertNull($k2['criteres_etat']['admission']);
        $this->assertNotNull($k2['criteres_etat']['readmission']);
        $this->assertSame(route('admin.hebergement.parametrage-herb.criteres-campagne.index', ['campagne_id' => 'k2']), $k2['urls']['criteres']);

        // Critères de réadmission appliqués : seul ce volet passe « en vigueur ».
        DB::table('campagne_regles')->insert(['id' => 'v1', 'campagne_id' => 'k1', 'volet' => 'readmission', 'version' => 1, 'statut' => 'en_vigueur', 'parametres' => '{}']);
        $k1 = $this->page('campagnes', '/admin/gestion-hebergement/campagnes_admissions/campagnes')['props']['campagnes']['data'][0];
        $this->assertSame(['etat' => 'en_vigueur', 'version' => 1, 'brouillon' => false], $k1['criteres_etat']['readmission']);
        $this->assertSame($aParametrer, $k1['criteres_etat']['admission']);
    }

    public function test_formulaire_de_modification_prerempli(): void
    {
        DB::table('cite')->where('id_cite', 'cA')->update(['statut' => 'ferme']);

        $page = $this->page('editCampagne', '/admin/gestion-hebergement/campagnes_admissions/campagnes/k1/modifier', ['id' => 'k1']);

        $this->assertSame('Admin/Hebergement/Campagnes/Edit', $page['component']);
        $campagne = $page['props']['campagne'];
        $this->assertSame('2025-2026', $campagne['annee_campagne']);
        $this->assertSame('Campagne principale 2025', $campagne['libelle']);
        $this->assertSame('2025-09-01', $campagne['periode_debut']);
        $this->assertSame('2025-11-30', $campagne['date_echeance_contrat']);
        $this->assertArrayNotHasKey('date_echeance_demande', $campagne);
        $this->assertArrayNotHasKey('moyenne_min', $campagne);
        $this->assertArrayNotHasKey('admission', $campagne);
        $this->assertSame('admission_readmission', $campagne['type']);
        $this->assertSame(['cA'], $campagne['residences']);
        $this->assertSame(['d1'], $campagne['documents']);
        // La cité liée reste proposée même fermée depuis, pour ne pas la retirer à l'insu de l'utilisateur.
        $this->assertSame(['cA'], array_column($page['props']['residences'], 'id'));
        $this->assertSame(0, $page['props']['dossiers']);
        $this->assertSame(0, $page['props']['demandes']);
        $this->assertSame(route('admin.hebergement.campagnes_admission.update_campagne', 'k1'), $page['props']['urls']['submit']);
    }

    public function test_modification_d_une_campagne_et_de_ses_liens(): void
    {
        $this->withoutMiddleware();
        DB::table('cite')->insert(['id_cite' => 'cB', 'name' => 'Cité B', 'statut' => 'ouvert']);
        DB::table('document')->insert(['id_document' => 'd3', 'name' => 'Extrait de naissance', 'statut' => 1]);

        $this->put(route('admin.hebergement.campagnes_admission.update_campagne', 'k1'), $this->donnees([
            'libelle' => 'Campagne modifiée',
            'description' => 'Campagne principale modifiée',
            'residences' => ['cB'],
            'documents' => ['d1', 'd3'],
        ]))
            ->assertRedirect(route('admin.hebergement.campagnes_admission.campagnes'))
            ->assertSessionHas('success');

        $campagne = DB::table('campagne')->where('id_campagne', 'k1')->first();
        $this->assertSame('Campagne principale modifiée', $campagne->description);
        $this->assertSame('Campagne modifiée', $campagne->libelle);
        $this->assertSame('2030-2031', $campagne->annee_campagne);
        $this->assertSame(2030, (int) $campagne->annee_debut);
        // Type « admission et réadmission » ; critères et échéance des demandes ne passent plus par ce formulaire : valeurs conservées.
        $this->assertSame(1, (int) $campagne->admission);
        $this->assertSame(1, (int) $campagne->readmission);
        $this->assertSame(10.5, (float) $campagne->moyenne_min);
        $this->assertSame('2025-11-15', $campagne->date_echeance_demande);
        $this->assertSame('planifier', $campagne->statut); // dates futures : statut recalculé
        $this->assertSame(['cB'], DB::table('residence_campagne')->where('campagne_id', 'k1')->pluck('cite_id')->all());
        $this->assertEqualsCanonicalizing(['d1', 'd3'], DB::table('document_campagne')->where('id_campagne', 'k1')->pluck('document_id')->all());
        // Le lien conservé n'est pas recréé.
        $this->assertTrue(DB::table('document_campagne')->where('id_document_campagne', 'dc1')->exists());
    }

    public function test_modification_soumise_aux_memes_regles_que_la_creation(): void
    {
        $this->withoutMiddleware();

        $this->from(route('admin.hebergement.campagnes_admission.edit_campagne', 'k1'))
            ->put(route('admin.hebergement.campagnes_admission.update_campagne', 'k1'), $this->donnees(['residences' => [], 'periode_fin' => '2030-08-01']))
            ->assertSessionHasErrors(['residences', 'periode_fin']);
        $this->assertSame('Campagne principale', DB::table('campagne')->where('id_campagne', 'k1')->value('description'));
    }

    public function test_l_echeance_des_contrats_est_obligatoire_et_posterieure_a_la_cloture_des_depots(): void
    {
        $this->withoutMiddleware();

        $this->post(route('admin.hebergement.campagnes_admission.post_campagnes'), $this->donnees(['date_echeance_contrat' => '']))
            ->assertSessionHasErrors(['date_echeance_contrat']);
        $this->post(route('admin.hebergement.campagnes_admission.post_campagnes'), $this->donnees(['date_echeance_contrat' => '2030-09-15']))
            ->assertSessionHasErrors(['date_echeance_contrat']);
        $this->assertFalse(DB::table('campagne')->where('annee_campagne', '2030-2031')->exists());
    }

    public function test_campagne_en_cours_jusqu_au_jour_de_l_echeance_des_contrats(): void
    {
        DB::table('campagne')->where('id_campagne', 'k1')->update(['date_echeance_contrat' => today()->toDateString()]);
        $this->assertFalse(\App\Models\Campagne::find('k1')->estCloturee());

        DB::table('campagne')->where('id_campagne', 'k1')->update(['date_echeance_contrat' => today()->subDay()->toDateString()]);
        $this->assertTrue(\App\Models\Campagne::find('k1')->estCloturee());
    }

    public function test_suppression_d_une_campagne_sans_dossier(): void
    {
        $this->withoutMiddleware();

        $this->delete(route('admin.hebergement.campagnes_admission.destroy_campagne', 'k2'))
            ->assertRedirect(route('admin.hebergement.campagnes_admission.campagnes'))
            ->assertSessionHas('success');

        $this->assertNotNull(DB::table('campagne')->where('id_campagne', 'k2')->value('deleted_at'));
        $props = $this->page('campagnes', '/admin/gestion-hebergement/campagnes_admissions/campagnes')['props'];
        $this->assertSame(['k1'], array_column($props['campagnes']['data'], 'id'));
    }

    public function test_masquer_le_lien_de_demande_sans_changer_les_dates(): void
    {
        $this->withoutMiddleware();
        $dates = DB::table('campagne')->where('id_campagne', 'k1')->first(['periode_debut', 'periode_fin']);

        $this->from(route('admin.hebergement.campagnes_admission.campagnes'))
            ->patch(route('admin.hebergement.campagnes_admission.lien_demande_campagne', 'k1'), ['masque' => true])
            ->assertRedirect(route('admin.hebergement.campagnes_admission.campagnes'))
            ->assertSessionHas('success');

        $campagne = DB::table('campagne')->where('id_campagne', 'k1')->first();
        $this->assertEquals(1, $campagne->lien_demande_masque);
        $this->assertSame([$dates->periode_debut, $dates->periode_fin], [$campagne->periode_debut, $campagne->periode_fin]);

        $props = $this->page('campagnes', '/admin/gestion-hebergement/campagnes_admissions/campagnes')['props'];
        $this->assertTrue(collect($props['campagnes']['data'])->firstWhere('id', 'k1')['lien_demande_masque']);

        $this->patch(route('admin.hebergement.campagnes_admission.lien_demande_campagne', 'k1'), ['masque' => false]);
        $this->assertEquals(0, DB::table('campagne')->where('id_campagne', 'k1')->value('lien_demande_masque'));
    }

    public function test_suspendre_une_campagne_avec_motif_et_date_de_cloture_avancee(): void
    {
        $this->withoutMiddleware();
        DB::table('campagne')->where('id_campagne', 'k1')->update(['periode_debut' => today()->subMonth()->toDateString(), 'periode_fin' => today()->addMonth()->toDateString()]);

        $this->assertNotNull($this->ligne('k1')['urls']['suspendre']);
        $this->assertNull($this->ligne('k1')['urls']['reprendre']);

        $this->from(route('admin.hebergement.campagnes_admission.campagnes'))
            ->patch(route('admin.hebergement.campagnes_admission.suspendre_campagne', 'k1'), ['motif' => 'Révision des critères', 'periode_fin' => today()->toDateString()])
            ->assertRedirect(route('admin.hebergement.campagnes_admission.campagnes'))
            ->assertSessionHas('success');

        $campagne = DB::table('campagne')->where('id_campagne', 'k1')->first();
        $this->assertNotNull($campagne->suspendue_at);
        $this->assertSame('Révision des critères', $campagne->motif_suspension);
        $this->assertSame('actor', $campagne->suspendue_par);
        $this->assertSame(today()->toDateString(), substr((string) $campagne->periode_fin, 0, 10));

        // Liste : suspension affichée, lien de la page de connexion désactivé, reprise proposée.
        $ligne = $this->ligne('k1');
        $this->assertSame('Révision des critères', $ligne['suspension']['motif']);
        $this->assertNull($ligne['urls']['lienDemande']);
        $this->assertNull($ligne['urls']['suspendre']);
        $this->assertNotNull($ligne['urls']['reprendre']);

        // L'interrupteur de la page de connexion est refusé pendant la suspension.
        $this->from(route('admin.hebergement.campagnes_admission.campagnes'))
            ->patch(route('admin.hebergement.campagnes_admission.lien_demande_campagne', 'k1'), ['masque' => false])
            ->assertSessionHas('error');

        $this->patch(route('admin.hebergement.campagnes_admission.reprendre_campagne', 'k1'))->assertSessionHas('success');
        $campagne = DB::table('campagne')->where('id_campagne', 'k1')->first();
        $this->assertNull($campagne->suspendue_at);
        $this->assertSame(today()->toDateString(), substr((string) $campagne->periode_fin, 0, 10));
    }

    public function test_suspension_sans_changer_la_date_de_cloture(): void
    {
        $this->withoutMiddleware();
        $fin = today()->addMonth()->toDateString();
        DB::table('campagne')->where('id_campagne', 'k1')->update(['periode_debut' => today()->subMonth()->toDateString(), 'periode_fin' => $fin]);

        $this->patch(route('admin.hebergement.campagnes_admission.suspendre_campagne', 'k1'), ['motif' => 'Incident technique'])
            ->assertSessionHas('success');

        $campagne = DB::table('campagne')->where('id_campagne', 'k1')->first();
        $this->assertNotNull($campagne->suspendue_at);
        $this->assertSame($fin, substr((string) $campagne->periode_fin, 0, 10));
    }

    public function test_suspension_refusee_sans_motif_ou_avec_une_date_apres_aujourd_hui(): void
    {
        $this->withoutMiddleware();
        DB::table('campagne')->where('id_campagne', 'k1')->update(['periode_debut' => today()->subMonth()->toDateString(), 'periode_fin' => today()->addMonth()->toDateString()]);

        $this->from(route('admin.hebergement.campagnes_admission.campagnes'))
            ->patch(route('admin.hebergement.campagnes_admission.suspendre_campagne', 'k1'), ['motif' => '', 'periode_fin' => today()->addDay()->toDateString()])
            ->assertSessionHasErrors(['motif', 'periode_fin']);

        // Date antérieure à l'ouverture de la campagne : refusée par le service.
        $this->from(route('admin.hebergement.campagnes_admission.campagnes'))
            ->patch(route('admin.hebergement.campagnes_admission.suspendre_campagne', 'k1'), ['motif' => 'Révision des critères', 'periode_fin' => today()->subMonths(2)->toDateString()])
            ->assertSessionHasErrors(['periode_fin']);

        $this->assertNull(DB::table('campagne')->where('id_campagne', 'k1')->value('suspendue_at'));
    }

    public function test_une_campagne_terminee_ne_peut_pas_etre_suspendue(): void
    {
        $this->withoutMiddleware();
        // k1 s'est terminée le 31/10/2025.
        $this->assertNull($this->ligne('k1')['urls']['suspendre']);

        $this->from(route('admin.hebergement.campagnes_admission.campagnes'))
            ->patch(route('admin.hebergement.campagnes_admission.suspendre_campagne', 'k1'), ['motif' => 'Révision des critères'])
            ->assertSessionHas('error');

        $this->assertNull(DB::table('campagne')->where('id_campagne', 'k1')->value('suspendue_at'));
    }

    public function test_cloturer_une_campagne_libere_les_chambres_de_ses_residents(): void
    {
        $this->withoutMiddleware();
        // k1 : dépôts terminés le 31/10/2025. Deux résidents en séjour, un séjour terminé, un résident d'une autre campagne.
        DB::table('assignation_chambres')->insert([
            ['id_assignation' => 'a1', 'etudiant_id' => 'e1', 'chambre_id' => 'r1', 'campagne_id' => 'k1', 'statut' => 'confirmee', 'date_assignation' => now()->subMonth(), 'date_fin' => null],
            ['id_assignation' => 'a2', 'etudiant_id' => 'e2', 'chambre_id' => 'r2', 'campagne_id' => 'k1', 'statut' => 'confirmee', 'date_assignation' => now()->subMonth(), 'date_fin' => null],
            ['id_assignation' => 'a3', 'etudiant_id' => 'e3', 'chambre_id' => 'r2', 'campagne_id' => 'k1', 'statut' => 'annulee', 'date_assignation' => now()->subMonths(2), 'date_fin' => now()->subMonth()],
            ['id_assignation' => 'a4', 'etudiant_id' => 'e4', 'chambre_id' => 'r3', 'campagne_id' => 'k2', 'statut' => 'confirmee', 'date_assignation' => now()->subMonth(), 'date_fin' => null],
        ]);
        // Demande de sortie de l'étudiant en attente : remplacée par la libération.
        DB::table('departure_requests')->insert(['id_demande_sortie' => 'ds1', 'etudiant_id' => 'e1', 'assignation_id' => 'a1', 'chambre_id' => 'r1',
            'date_demande' => today()->subDay(), 'date_sortie_prevue' => today()->addWeek(), 'statut' => 'en_attente', 'decision' => 'en_attente', 'motif' => 'stage']);

        $ligne = $this->ligne('k1');
        $this->assertSame(2, $ligne['sejours_actifs']);
        $this->assertSame(route('admin.hebergement.campagnes_admission.cloturer_campagne', 'k1'), $ligne['urls']['cloturer']);
        $this->assertContains('Fin d’études', $this->page('campagnes', '/admin/gestion-hebergement/campagnes_admissions/campagnes')['props']['motifsCloture']);

        $sortie = today()->addDays(3)->toDateString();
        $this->from(route('admin.hebergement.campagnes_admission.campagnes'))
            ->patch(route('admin.hebergement.campagnes_admission.cloturer_campagne', 'k1'), ['motif' => '  Fin de l’année universitaire ', 'date_sortie_prevue' => $sortie])
            ->assertRedirect(route('admin.hebergement.campagnes_admission.campagnes'))
            ->assertSessionHas('success', fn ($message) => str_contains($message, '2 libérations de chambre'));

        $campagne = DB::table('campagne')->where('id_campagne', 'k1')->first();
        $this->assertNotNull($campagne->cloturee_at);
        $this->assertSame('Fin de l’année universitaire', $campagne->motif_cloture);
        $this->assertSame('actor', $campagne->cloturee_par);
        $this->assertSame(2, (int) $campagne->sejours_clotures);

        // Une libération approuvée d'office par résident en séjour, la demande en attente de e1 remplacée.
        $demandes = DB::table('departure_requests')->orderBy('etudiant_id')->get();
        $this->assertSame(['e1', 'e2'], $demandes->pluck('etudiant_id')->all());
        $this->assertSame('ds1', $demandes[0]->id_demande_sortie);
        foreach ($demandes as $demande) {
            $this->assertSame('en_attente', $demande->statut);
            $this->assertSame('approuvee', $demande->decision);
            $this->assertSame('Fin de l’année universitaire', $demande->motif);
            $this->assertStringStartsWith($sortie, (string) $demande->date_sortie_prevue);
        }
        $this->assertSame(['a1', 'a2'], $demandes->pluck('assignation_id')->all());
        // Remboursement de la caution : automatique pour e1, qui avait demandé sa sortie ; sur demande pour e2.
        $this->assertSame([null, 'k1'], $demandes->pluck('campagne_cloturee_id')->all());
        // Le motif saisi rejoint les motifs de clôture.
        $this->assertTrue(DB::table('motifs_cloture')->where('libelle', 'Fin de l’année universitaire')->exists());
        // Les séjours restent actifs jusqu'à l'état des lieux de sortie.
        $this->assertSame(2, DB::table('assignation_chambres')->where('campagne_id', 'k1')->where('statut', 'confirmee')->count());

        // Liste : campagne clôturée, clôture non reproposée, refusée une seconde fois.
        $ligne = $this->ligne('k1');
        $this->assertTrue($ligne['cloturee']);
        $this->assertSame(['date' => today()->toDateString(), 'motif' => 'Fin de l’année universitaire', 'liberations' => 2], $ligne['cloture']);
        $this->assertNull($ligne['urls']['cloturer']);
        $this->from(route('admin.hebergement.campagnes_admission.campagnes'))
            ->patch(route('admin.hebergement.campagnes_admission.cloturer_campagne', 'k1'), ['motif' => 'Autre', 'date_sortie_prevue' => $sortie])
            ->assertSessionHas('error', 'Cette campagne est déjà clôturée.');
    }

    public function test_cloture_refusee_sans_motif_ou_avant_la_fin_des_depots(): void
    {
        $this->withoutMiddleware();

        $this->from(route('admin.hebergement.campagnes_admission.campagnes'))
            ->patch(route('admin.hebergement.campagnes_admission.cloturer_campagne', 'k1'), ['motif' => '   ', 'date_sortie_prevue' => today()->subDay()->toDateString()])
            ->assertSessionHasErrors(['motif', 'date_sortie_prevue']);

        // Dépôts encore ouverts : clôture ni proposée ni acceptée.
        DB::table('campagne')->where('id_campagne', 'k1')->update(['periode_debut' => today()->subMonth()->toDateString(), 'periode_fin' => today()->addMonth()->toDateString()]);
        $this->assertNull($this->ligne('k1')['urls']['cloturer']);
        $this->from(route('admin.hebergement.campagnes_admission.campagnes'))
            ->patch(route('admin.hebergement.campagnes_admission.cloturer_campagne', 'k1'), ['motif' => 'Fin d’études', 'date_sortie_prevue' => today()->toDateString()])
            ->assertSessionHas('error');

        $this->assertNull(DB::table('campagne')->where('id_campagne', 'k1')->value('cloturee_at'));
        $this->assertSame(0, DB::table('departure_requests')->count());
    }

    private function ligne(string $id): array
    {
        $props = $this->page('campagnes', '/admin/gestion-hebergement/campagnes_admissions/campagnes')['props'];

        return collect($props['campagnes']['data'])->firstWhere('id', $id);
    }

    public function test_une_campagne_avec_des_demandes_ne_peut_pas_etre_supprimee(): void
    {
        $this->withoutMiddleware();
        DB::table('demande')->insert(['id_demande' => 'dm1', 'etudiant_id' => 'e1', 'campagne_id' => 'k1']);

        $this->from(route('admin.hebergement.campagnes_admission.campagnes'))
            ->delete(route('admin.hebergement.campagnes_admission.destroy_campagne', 'k1'))
            ->assertRedirect(route('admin.hebergement.campagnes_admission.campagnes'))
            ->assertSessionHas('error');

        $this->assertNull(DB::table('campagne')->where('id_campagne', 'k1')->value('deleted_at'));
    }

    public function test_la_date_d_ouverture_d_une_campagne_avec_des_demandes_n_est_plus_modifiable(): void
    {
        $this->withoutMiddleware();
        DB::table('demande')->insert(['id_demande' => 'dm1', 'etudiant_id' => 'e1', 'campagne_id' => 'k1']);

        $this->assertSame(1, $this->page('editCampagne', '/admin/gestion-hebergement/campagnes_admissions/campagnes/k1/modifier', ['id' => 'k1'])['props']['demandes']);

        $this->from(route('admin.hebergement.campagnes_admission.edit_campagne', 'k1'))
            ->put(route('admin.hebergement.campagnes_admission.update_campagne', 'k1'), $this->donnees(['libelle' => 'Campagne modifiée']))
            ->assertSessionHasErrors('periode_debut');
        $campagne = DB::table('campagne')->where('id_campagne', 'k1')->first();
        $this->assertStringStartsWith('2025-09-01', $campagne->periode_debut);
        $this->assertSame('Campagne principale 2025', $campagne->libelle);

        // Date d'ouverture inchangée : le reste de la campagne reste modifiable.
        $this->put(route('admin.hebergement.campagnes_admission.update_campagne', 'k1'), $this->donnees([
            'libelle' => 'Campagne modifiée', 'periode_debut' => '2025-09-01', 'periode_fin' => '2030-10-01',
        ]))->assertSessionHas('success');
        $campagne = DB::table('campagne')->where('id_campagne', 'k1')->first();
        $this->assertSame('Campagne modifiée', $campagne->libelle);
        $this->assertStringStartsWith('2030-10-01', $campagne->periode_fin);
        $this->assertStringStartsWith('2025-09-01', $campagne->periode_debut);
    }

    private function donnees(array $surcharge = []): array
    {
        return array_merge([
            'libelle' => 'Campagne de test',
            'annee_campagne' => '2030-2031',
            'type' => 'admission_readmission',
            'description' => 'Campagne de test complète',
            'periode_debut' => '2030-09-01',
            'periode_fin' => '2030-10-01',
            'date_echeance_contrat' => '2031-07-31',
            'residences' => ['cA'],
            'documents' => ['d1'],
        ], $surcharge);
    }

    private function page(string $action, string $uri, array $parametres = []): array
    {
        $request = Request::create($uri, 'GET');
        $request->headers->set('X-Inertia', 'true');
        $request->setUserResolver(fn ($guard = null) => auth('admin')->user());
        $this->app->instance('request', $request);

        return app()->call([app(CampagnesAdmissionController::class), $action], ['request' => $request, ...$parametres])
            ->toResponse($request)->getData(true);
    }
}
