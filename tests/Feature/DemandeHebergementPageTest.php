<?php

namespace Tests\Feature;

use App\Http\Middleware\EnforceSystemSecurity;
use App\Http\Middleware\LogUserActivity;
use Illuminate\Database\Schema\Blueprint;
use App\Http\Services\DepotAdmission;
use App\Models\Etudiant;
use App\Notifications\EtudiantIdentifiantsNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** Page publique /register (React) : données de la campagne ouverte et référentiels du formulaire. */
class DemandeHebergementPageTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('config_app', fn (Blueprint $t) => $t->string('config_id')->primary());
        Schema::create('campagne', function (Blueprint $t) {
            $t->string('id_campagne')->primary();
            $t->string('annee_campagne')->nullable();
            $t->string('statut')->nullable();
            $t->date('periode_debut')->nullable();
            $t->date('periode_fin')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('document_campagne', function (Blueprint $t) {
            $t->string('id_document_campagne')->primary();
            $t->string('id_campagne');
            $t->string('document_id');
            $t->timestamps();
        });
        Schema::create('document', function (Blueprint $t) {
            $t->string('id_document')->primary();
            $t->string('name');
            $t->string('slug');
            $t->string('format_accepte')->nullable();
            $t->boolean('champs_requis')->default(false);
            $t->integer('ordre_affiche')->default(0);
            $t->timestamps();
        });
        // Comme en base : type_piece sans horodatage, avec un libellé (description).
        Schema::create('type_piece', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->string('description');
        });
        foreach (['genre', 'groupe_sanguins', 'regions'] as $table) {
            Schema::create($table, function (Blueprint $t) {
                $t->id();
                $t->string('name');
                $t->timestamps();
            });
        }
        Schema::create('villes', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->unsignedBigInteger('region_id');
            $t->timestamps();
        });
        Schema::create('niveau_etude', function (Blueprint $t) {
            $t->string('id_niveau_etude')->primary();
            $t->string('name');
            $t->unsignedInteger('ordre')->default(0);
            $t->timestamps();
        });
        Schema::create('filiere', function (Blueprint $t) {
            $t->string('id_filiere')->primary();
            $t->string('name');
            $t->timestamps();
        });

        DB::table('genre')->insert(['id' => 1, 'name' => 'Madame']);
        DB::table('regions')->insert(['id' => 7, 'name' => 'Gontougo']);
        DB::table('villes')->insert(['id' => 3, 'name' => 'Bondoukou', 'region_id' => 7]);
        DB::table('niveau_etude')->insert(['id_niveau_etude' => 'l1', 'name' => 'Licence 1']);
        DB::table('filiere')->insert(['id_filiere' => 'info', 'name' => 'Informatique']);
    }

    private function pageProps(): array
    {
        $this->withoutVite();
        $this->withoutMiddleware([EnforceSystemSecurity::class, LogUserActivity::class]);

        $html = $this->get('/register')->assertOk()->getContent();
        preg_match('/data-page="([^"]+)"/', $html, $matches);
        $page = json_decode(html_entity_decode($matches[1] ?? ''), true);
        $this->assertSame('Etudiant/Auth/Demande', $page['component'] ?? null);

        return $page['props'];
    }

    private function campagneOuverte(): void
    {
        DB::table('campagne')->insert([
            'id_campagne' => 'c1',
            'annee_campagne' => '2026-2027',
            'statut' => 'active',
            'periode_debut' => today()->subDay()->toDateString(),
            'periode_fin' => today()->addMonth()->toDateString(),
            'created_at' => now(),
        ]);
        DB::table('document')->insert([
            ['id_document' => 'd1', 'name' => 'Extrait de naissance', 'slug' => 'extrait-de-naissance', 'format_accepte' => 'pdf', 'champs_requis' => true, 'ordre_affiche' => 2],
            ['id_document' => 'd2', 'name' => 'CMU', 'slug' => 'cmu', 'format_accepte' => 'pdf, jpg', 'champs_requis' => false, 'ordre_affiche' => 1],
        ]);
        DB::table('document_campagne')->insert([
            ['id_document_campagne' => 'dc1', 'id_campagne' => 'c1', 'document_id' => 'd1'],
            ['id_document_campagne' => 'dc2', 'id_campagne' => 'c1', 'document_id' => 'd2'],
        ]);
    }

    public function test_api_mobile_expose_le_formulaire_et_exige_les_pieces_de_la_campagne(): void
    {
        $this->withoutMiddleware([EnforceSystemSecurity::class, LogUserActivity::class]);

        $this->getJson('/api/V1/auth/admission')->assertOk()->assertJsonPath('data.campagne', null)->assertJsonPath('data.depot_ouvert', false);
        $this->campagneOuverte();
        DB::table('document')->insert([
            'id_document' => 'mobile-doc', 'name' => 'Inscription', 'slug' => 'inscription',
            'format_accepte' => 'pdf', 'champs_requis' => true,
        ]);
        DB::table('document_campagne')->insert([
            'id_document_campagne' => 'mobile-link', 'id_campagne' => 'c1', 'document_id' => 'mobile-doc',
        ]);
        $this->getJson('/api/V1/auth/admission')->assertOk()
            ->assertJsonPath('data.campagne.id', 'c1')
            ->assertJsonFragment(['slug' => 'inscription', 'formats' => ['pdf'], 'requis' => true])
            ->assertJsonFragment(['id' => 'technique', 'bareme' => 480]);

        $this->postJson('/api/V1/auth/register', ['id_campagne' => 'c1', 'niveau_precedent' => 'l1', 'niveau' => 'l1'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['nom', 'prenoms', 'matricule', 'inscription']);
    }

    public function test_api_mobile_enregistre_un_bachelier_et_ses_pieces_sur_la_demande(): void
    {
        $this->withoutMiddleware([EnforceSystemSecurity::class, LogUserActivity::class]);
        Notification::fake();
        $this->campagneOuverte();
        DB::table('niveau_etude')->where('id_niveau_etude', 'l1')->update(['ordre' => 2]);
        DB::table('niveau_etude')->insert(['id_niveau_etude' => 'tle', 'name' => 'Terminale']);
        DB::table('document')->insert([
            'id_document' => 'bac', 'name' => 'Relevé du bac', 'slug' => 'releve-notes-bac',
            'format_accepte' => 'pdf',
        ]);
        $disque = \Illuminate\Support\Facades\Storage::fake('admission-test');
        config(['student_documents.upload_root' => $disque->path('')]);

        Schema::create('etudiants', function (Blueprint $t) {
            $t->string('id_etudiant')->primary();
            foreach ([
                'name', 'nom', 'prenoms', 'date_naissance', 'lieu_naissance', 'nationalite', 'genre_id',
                'email1', 'telephone1', 'regions_id', 'ville_id', 'adresse', 'matricule', 'distance',
                'autiste', 'type_piece_id', 'numero_piece', 'date_expiration', 'groupe_sanguin_id',
                'date_inscription', 'statut_inscription', 'is_validation', 'is_rejet', 'created_by', 'updated_by',
                'allergies', 'maladies_chroniques', 'boursier',
            ] as $colonne) {
                $t->string($colonne)->nullable();
            }
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('demande', function (Blueprint $t) {
            $t->string('id_demande')->primary();
            foreach ([
                'etudiant_id', 'niveau_etude_precedent_code', 'annee_academique_precedent', 'annee_academique_actuel',
                'niveau_etude_actuel_code', 'filiere_code', 'commentaires', 'boursier', 'type_hebergement_souhaite',
                'periode', 'statut_demande', 'date_demande', 'credit_valider', 'campagne_id',
                'ville_bac', 'num_table_bac', 'type_bac', 'etat_dossier', 'assignation_id', 'created_by', 'numero_demande',
            ] as $colonne) {
                $t->string($colonne)->nullable();
            }
            $t->decimal('moyenne', 5, 2)->nullable();
            $t->timestamps();
        });
        Schema::create('dossier_transitions', function (Blueprint $t) {
            $t->id();
            foreach (['demande_id', 'ancien_etat', 'nouvel_etat', 'acteur_type', 'acteur_id', 'motif'] as $colonne) {
                $t->string($colonne)->nullable();
            }
            $t->timestamp('created_at');
        });
        Schema::create('document_etudiant', function (Blueprint $t) {
            $t->string('id_document')->primary();
            foreach (['chemin_fichier', 'extension', 'taille_octets', 'type_document', 'statut', 'etudiant_id', 'id_campagne', 'demande_id', 'created_by'] as $colonne) {
                $t->string($colonne)->nullable();
            }
            $t->timestamps();
        });

        $pdf = fn (string $nom) => \Illuminate\Http\UploadedFile::fake()->createWithContent($nom, "%PDF-1.4\n%%EOF\n");
        $reponse = $this->post('/api/V1/auth/register', [
            'id_campagne' => 'c1', 'genre' => '1', 'nom' => 'Kouassi', 'prenoms' => 'Aya',
            'date_naissance' => '2008-01-02', 'lieu_naissance' => 'Bondoukou', 'nationalite' => 'Ivoirienne',
            'telephone' => '0700000000', 'email' => 'aya@example.test', 'type_piece' => 'd1',
            'num_piece' => 'PJ-112', 'date_exp_piece' => '2030-01-01',
            'region' => '7', 'ville' => '3', 'adresse' => 'Bondoukou',
            'niveau_precedent' => 'tle', 'niveau' => 'l1', 'filiere' => 'info',
            'type_bac' => 'technique', 'moyenne' => '300', 'ville_bac' => 'Bondoukou', 'num_table_bac' => ' 26ab123 ',
            'extrait-de-naissance' => $pdf('extrait.pdf'), 'releve-notes-bac' => $pdf('releve.pdf'),
        ], ['Accept' => 'application/json'])->assertOk()->assertJsonPath('etat_dossier', 'soumis');

        $demande = $reponse->json('demande_id');
        $this->assertDatabaseHas('demande', [
            'id_demande' => $demande, 'campagne_id' => 'c1', 'moyenne' => 12.5, 'num_table_bac' => '26AB123',
            'annee_academique_actuel' => '2026-2027', 'annee_academique_precedent' => '2025-2026',
        ]);
        $this->assertDatabaseHas('etudiants', ['nom' => 'Kouassi', 'prenoms' => 'Aya', 'matricule' => null]);
        $this->assertSame(2, DB::table('document_etudiant')->where('demande_id', $demande)->count());
        $this->assertCount(2, $disque->allFiles());
        $this->assertTrue(\Illuminate\Support\Facades\URL::hasValidSignature(
            \Illuminate\Http\Request::create($reponse->json('fiche_url')), false,
        ));
        Notification::assertNothingSent();
    }

    public function test_formulaire_recoit_la_campagne_ouverte_et_ses_documents(): void
    {
        $this->campagneOuverte();

        $props = $this->pageProps();

        $this->assertSame(['id' => 'c1', 'annee' => '2026-2027', 'dateLimite' => today()->addMonth()->format('d/m/Y')], $props['campagne']);
        $this->assertSame(['cmu', 'extrait-de-naissance'], array_column($props['documents'], 'slug'));
        $this->assertSame(['pdf', 'jpg'], $props['documents'][0]['formats']);
        $this->assertTrue($props['documents'][1]['requis']);
        $this->assertSame([['id' => '1', 'libelle' => 'Madame']], $props['genres']);
        $this->assertSame([['id' => '3', 'libelle' => 'Bondoukou', 'region' => '7']], $props['villes']);
        $this->assertSame([['id' => 'l1', 'libelle' => 'Licence 1', 'terminale' => false]], $props['niveaux']);
        $this->assertSame(route('register.post'), $props['liens']['envoyer']);
    }

    public function test_releve_de_notes_du_bac_exige_des_seuls_nouveaux_bacheliers(): void
    {
        $this->campagneOuverte();
        // Document du référentiel créé par la migration ; la campagne ne le retient pas.
        (require database_path('migrations/2026_12_09_000002_add_releve_notes_bac_document.php'))->up();
        DB::table('niveau_etude')->insert(['id_niveau_etude' => 'tle', 'name' => 'Terminale', 'ordre' => 1]);

        // Proposé en dernier, réservé aux nouveaux bacheliers ; pas un type de pièce d'identité.
        $props = $this->pageProps();
        $this->assertSame(['cmu', 'extrait-de-naissance', 'releve-notes-bac'], array_column($props['documents'], 'slug'));
        $this->assertSame([false, false, true], array_column($props['documents'], 'bachelier'));
        $this->assertTrue($props['documents'][2]['requis']);
        $this->assertSame(['pdf', 'jpg', 'png'], $props['documents'][2]['formats']);
        $this->assertSame(['d1'], array_column($props['typesPiece'], 'id'));

        Schema::create('etudiants', function (Blueprint $t) {
            $t->string('nom')->nullable();
            $t->string('prenoms')->nullable();
            $t->string('id_etudiant')->primary();
            $t->string('email1')->nullable();
            $t->string('telephone1')->nullable();
            $t->string('numero_piece')->nullable();
            $t->string('matricule')->nullable();
        });
        $this->withoutMiddleware([EnforceSystemSecurity::class, LogUserActivity::class, \Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class]);
        $fichier = fn (string $nom, string $type) => \Illuminate\Http\UploadedFile::fake()->create($nom, 10, $type);

        // Après la Terminale : obligatoire, au format PDF, JPG ou PNG.
        $this->from('/register')->post('/register', ['id_campagne' => 'c1', 'niveau_precedent' => 'tle', 'niveau' => 'l1'])
            ->assertSessionHasErrors(['releve-notes-bac' => 'Le document Relevé de notes du bac est obligatoire pour un nouveau bachelier.']);
        $this->from('/register')->post('/register', ['id_campagne' => 'c1', 'niveau_precedent' => 'tle', 'niveau' => 'l1', 'releve-notes-bac' => $fichier('releve.txt', 'text/plain')])
            ->assertSessionHasErrors(['releve-notes-bac' => 'Le document Relevé de notes du bac doit être au format pdf, jpg, png.']);
        $this->from('/register')->post('/register', ['id_campagne' => 'c1', 'niveau_precedent' => 'tle', 'niveau' => 'l1', 'releve-notes-bac' => $fichier('releve.pdf', 'application/pdf')])
            ->assertSessionDoesntHaveErrors('releve-notes-bac');

        // Autre niveau précédent : jamais exigé, et un fichier envoyé est écarté (même si la campagne retient le document).
        $releve = DB::table('document')->where('slug', 'releve-notes-bac')->value('id_document');
        DB::table('document_campagne')->insert(['id_document_campagne' => 'dc3', 'id_campagne' => 'c1', 'document_id' => $releve]);
        $this->from('/register')->post('/register', ['id_campagne' => 'c1', 'niveau_precedent' => 'l1', 'niveau' => 'l1'])
            ->assertSessionDoesntHaveErrors('releve-notes-bac');
        $etudiant = \App\Http\Requests\DemandeHebergementRequest::create('/register', 'POST', ['niveau_precedent' => 'l1', 'niveau' => 'l1'], [], ['releve-notes-bac' => $fichier('releve.pdf', 'application/pdf')]);
        $this->assertArrayHasKey('releve-notes-bac', $etudiant->allFiles());
        (new \ReflectionMethod($etudiant, 'prepareForValidation'))->invoke($etudiant);
        $this->assertArrayNotHasKey('releve-notes-bac', $etudiant->allFiles());
    }

    public function test_type_de_piece_propose_les_documents_obligatoires_de_la_campagne(): void
    {
        $this->campagneOuverte();
        DB::table('type_piece')->insert(['id' => 1, 'name' => 'CNI', 'description' => 'Carte Nationale d’Identité']);
        Schema::create('etudiants', function (Blueprint $t) {
            $t->string('nom')->nullable();
            $t->string('prenoms')->nullable();
            $t->string('id_etudiant')->primary();
            $t->string('email1')->nullable();
            $t->string('telephone1')->nullable();
            $t->string('numero_piece')->nullable();
            $t->string('matricule')->nullable();
        });

        // Seuls les documents obligatoires de la campagne sont proposés (la CMU est facultative).
        $this->assertSame([['id' => 'd1', 'libelle' => 'Extrait de naissance']], $this->pageProps()['typesPiece']);

        $this->withoutMiddleware(\Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class);
        $this->from('/register')->post('/register', ['id_campagne' => 'c1', 'type_piece' => '1'])
            ->assertSessionHasErrors(['type_piece' => 'Choisissez un type de pièce parmi ceux proposés.']);
        $this->from('/register')->post('/register', ['id_campagne' => 'c1', 'type_piece' => 'd1'])
            ->assertSessionDoesntHaveErrors('type_piece');

        // Le document choisi est enregistré comme type de pièce (créé une seule fois, puis réutilisé).
        $service = app(\App\Http\Services\PiecesIdentiteDemande::class);
        $campagne = \App\Models\Campagne::find('c1');
        $id = $service->typePieceId($campagne, 'd1');
        $this->assertSame('Extrait de naissance', DB::table('type_piece')->where('id', $id)->value('name'));
        $this->assertSame($id, $service->typePieceId($campagne, 'd1'));
        $this->assertSame(2, DB::table('type_piece')->count());

        // Campagne sans document obligatoire : les types de pièce d'identité du référentiel sont proposés.
        DB::table('document')->update(['champs_requis' => false]);
        $this->assertSame(['CNI', 'Extrait de naissance'], array_column($service->options($campagne->fresh())->all(), 'libelle'));
        $this->assertSame(1, $service->typePieceId($campagne->fresh(), '1'));
    }

    public function test_sans_campagne_ouverte_le_formulaire_n_est_pas_propose(): void
    {
        DB::table('campagne')->insert([
            'id_campagne' => 'c0',
            'annee_campagne' => '2025-2026',
            'statut' => 'terminer',
            'periode_debut' => today()->subYear()->toDateString(),
            'periode_fin' => today()->subMonth()->toDateString(),
        ]);

        $props = $this->pageProps();

        $this->assertNull($props['campagne']);
        $this->assertSame([], $props['documents']);
    }

    public function test_le_serveur_exige_les_pieces_obligatoires_dans_le_bon_format(): void
    {
        $this->campagneOuverte();
        Schema::create('etudiants', function (Blueprint $t) {
            $t->string('nom')->nullable();
            $t->string('prenoms')->nullable();
            $t->string('id_etudiant')->primary();
            $t->string('email1')->nullable();
            $t->string('telephone1')->nullable();
            $t->string('numero_piece')->nullable();
            $t->string('matricule')->nullable();
        });
        $this->withoutMiddleware([EnforceSystemSecurity::class, LogUserActivity::class, \Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class]);

        $this->from('/register')->post('/register', [
            'id_campagne' => 'c1',
            'cmu' => \Illuminate\Http\UploadedFile::fake()->create('cmu.txt', 10, 'text/plain'),
        ])->assertSessionHasErrors([
            'extrait-de-naissance' => 'Le document Extrait de naissance est obligatoire.',
            'cmu' => 'Le document CMU doit être au format pdf, jpg.',
        ]);

        $this->from('/register')->post('/register', [
            'id_campagne' => 'c1',
            'extrait-de-naissance' => \Illuminate\Http\UploadedFile::fake()->create('extrait.pdf', 3000, 'application/pdf'),
        ])->assertSessionHasErrors(['extrait-de-naissance' => 'Le document Extrait de naissance ne doit pas dépasser 2 Mo.'])
            ->assertSessionDoesntHaveErrors('cmu');
    }

    public function test_matricule_ou_numero_de_table_obligatoire_et_terminale_exclue_du_niveau_actuel(): void
    {
        $this->campagneOuverte();
        DB::table('niveau_etude')->insert(['id_niveau_etude' => 'tle', 'name' => 'Terminale', 'ordre' => 1]);
        DB::table('niveau_etude')->where('id_niveau_etude', 'l1')->update(['ordre' => 2]);
        DB::table('niveau_etude')->insert(['id_niveau_etude' => 'l2', 'name' => 'Licence 2', 'ordre' => 3]);
        Schema::create('etudiants', function (Blueprint $t) {
            $t->string('nom')->nullable();
            $t->string('prenoms')->nullable();
            $t->string('id_etudiant')->primary();
            $t->string('email1')->nullable();
            $t->string('telephone1')->nullable();
            $t->string('numero_piece')->nullable();
            $t->string('matricule')->nullable();
        });
        $this->withoutMiddleware([EnforceSystemSecurity::class, LogUserActivity::class, \Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class]);

        $this->assertTrue($this->pageProps()['niveaux'][0]['terminale'] ?? false);

        // Le niveau actuel ne peut pas être inférieur au niveau précédent ; redoubler (même niveau) reste possible.
        $this->from('/register')->post('/register', ['id_campagne' => 'c1', 'niveau_precedent' => 'l2', 'niveau' => 'l1'])
            ->assertSessionHasErrors(['niveau' => 'Le niveau d’étude actuel ne peut pas être inférieur au niveau d’étude précédent.']);
        $this->from('/register')->post('/register', ['id_campagne' => 'c1', 'niveau_precedent' => 'l2', 'niveau' => 'l2'])
            ->assertSessionDoesntHaveErrors('niveau');

        $this->from('/register')->post('/register', ['id_campagne' => 'c1', 'niveau_precedent' => 'tle', 'niveau' => 'tle'])
            ->assertSessionHasErrors([
                'niveau' => 'La Terminale ne peut pas être votre niveau d’étude actuel.',
                'ville_bac' => 'La ville/commune d’obtention du bac est obligatoire.',
                'num_table_bac' => 'Le numéro de table au bac est obligatoire.',
                'type_bac' => 'Choisissez le type de baccalauréat.',
            ])
            ->assertSessionDoesntHaveErrors(['matricule', 'niveau_precedent', 'credit_valider']);

        // Hors Terminale : matricule obligatoire, ville du bac non demandée, moyenne sur 20.
        $this->from('/register')->post('/register', ['id_campagne' => 'c1', 'niveau_precedent' => 'l1', 'niveau' => 'l1', 'moyenne' => '25'])
            ->assertSessionHasErrors(['moyenne' => 'La moyenne doit être comprise entre 1 et 20.', 'matricule' => 'Le matricule universitaire est obligatoire.'])
            ->assertSessionDoesntHaveErrors(['niveau', 'ville_bac', 'num_table_bac', 'type_bac']);
        $this->from('/register')->post('/register', ['id_campagne' => 'c1', 'niveau_precedent' => 'l1', 'niveau' => 'l1', 'matricule' => 'MAT-9'])
            ->assertSessionDoesntHaveErrors(['matricule']);

        // Après la Terminale : note au bac sur 400 (enseignement général) ou 480 (enseignement technique), ramenée sur 20 ;
        // ni crédits ni matricule, informations du bac écartées sinon.
        $this->from('/register')->post('/register', ['id_campagne' => 'c1', 'niveau_precedent' => 'tle', 'niveau' => 'l1', 'type_bac' => 'general', 'moyenne' => '450'])
            ->assertSessionHasErrors(['moyenne' => 'La note au bac doit être comprise entre 1 et 400.']);
        $this->from('/register')->post('/register', ['id_campagne' => 'c1', 'niveau_precedent' => 'tle', 'niveau' => 'l1', 'type_bac' => 'technique', 'moyenne' => '490'])
            ->assertSessionHasErrors(['moyenne' => 'La note au bac doit être comprise entre 1 et 480.']);
        $this->from('/register')->post('/register', ['id_campagne' => 'c1', 'niveau_precedent' => 'tle', 'niveau' => 'l1', 'type_bac' => 'technique', 'moyenne' => '450'])
            ->assertSessionDoesntHaveErrors(['moyenne', 'type_bac']);
        $this->from('/register')->post('/register', ['id_campagne' => 'c1', 'niveau_precedent' => 'tle', 'niveau' => 'l1', 'type_bac' => 'professionnel'])
            ->assertSessionHasErrors(['type_bac' => 'Choisissez le type de baccalauréat : enseignement général ou enseignement technique.']);
        $technique = \App\Http\Requests\DemandeHebergementRequest::create('/register', 'POST', ['niveau_precedent' => 'tle', 'niveau' => 'l1', 'type_bac' => 'technique', 'moyenne' => '300']);
        $this->app->instance(\App\Http\Services\ReferentielLibreService::class, \Mockery::mock(\App\Http\Services\ReferentielLibreService::class)->shouldIgnoreMissing());
        (new \ReflectionMethod($technique, 'prepareForValidation'))->invoke($technique);
        (new \ReflectionMethod($technique, 'passedValidation'))->invoke($technique);
        $this->assertSame(12.5, $technique->input('moyenne'));
        $bachelier = \App\Http\Requests\DemandeHebergementRequest::create('/register', 'POST', [
            'niveau_precedent' => 'tle', 'niveau' => 'l1', 'type_bac' => 'general', 'moyenne' => '250', 'matricule' => 'MAT-1', 'credit_valider' => '30', 'num_table_bac' => ' 25ab123 ',
        ]);
        (new \ReflectionMethod($bachelier, 'prepareForValidation'))->invoke($bachelier);
        $this->assertSame('25AB123', $bachelier->input('num_table_bac'));
        $this->assertNull($bachelier->input('matricule'));
        $this->assertNull($bachelier->input('credit_valider'));
        $this->app->instance(\App\Http\Services\ReferentielLibreService::class, \Mockery::mock(\App\Http\Services\ReferentielLibreService::class)->shouldIgnoreMissing());
        (new \ReflectionMethod($bachelier, 'passedValidation'))->invoke($bachelier);
        $this->assertSame(12.5, $bachelier->input('moyenne'));
        $etudiant = \App\Http\Requests\DemandeHebergementRequest::create('/register', 'POST', ['niveau_precedent' => 'l1', 'niveau' => 'l1', 'ville_bac' => 'Bondoukou', 'num_table_bac' => '25AB123', 'type_bac' => 'technique']);
        (new \ReflectionMethod($etudiant, 'prepareForValidation'))->invoke($etudiant);
        $this->assertNull($etudiant->input('ville_bac'));
        $this->assertNull($etudiant->input('num_table_bac'));
        $this->assertNull($etudiant->input('type_bac'));

        // Redoublement et année précédente déduits par le serveur (plus de saisie).
        $requete = \App\Http\Requests\DemandeHebergementRequest::create('/register', 'POST', [
            'niveau_precedent' => 'l1', 'niveau' => 'l1', 'annee_academique_actuel' => '2026-2027', 'annee_academique_precedent' => '1999-2000',
        ]);
        (new \ReflectionMethod($requete, 'prepareForValidation'))->invoke($requete);
        $this->assertSame(1, $requete->input('redoublement'));
        $this->assertSame('2025-2026', $requete->input('annee_academique_precedent'));
    }

    public function test_seul_un_brouillon_recoit_ses_identifiants(): void
    {
        Notification::fake();
        Schema::create('etudiants', function (Blueprint $t) {
            $t->string('nom')->nullable();
            $t->string('prenoms')->nullable();
            $t->string('id_etudiant')->primary();
            $t->string('email1');
            $t->string('password')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        DB::table('etudiants')->insert(['id_etudiant' => 'e1', 'email1' => 'aya@exemple.com']);
        $etudiant = Etudiant::findOrFail('e1');

        $envoyer = fn (string $etat) => (new \ReflectionMethod(DepotAdmission::class, 'suite'))->invoke(app(DepotAdmission::class), $etudiant, $etat, false);
        // Demande soumise : aucun identifiant, le résultat se consulte après la publication de la liste définitive.
        $this->assertStringContainsString('consulter votre résultat', $envoyer('soumis'));
        Notification::assertNothingSent();
        // Brouillon : identifiants envoyés pour le compléter.
        $message = $envoyer('brouillon');

        $this->assertStringContainsString('aya@exemple.com', $message);
        $motDePasse = null;
        Notification::assertSentOnDemand(EtudiantIdentifiantsNotification::class, function ($notification, $canaux, $destinataire) use (&$motDePasse) {
            $ligne = collect($notification->toMail($destinataire)->introLines)->first(fn ($ligne) => str_starts_with($ligne, 'Mot de passe : '));
            $motDePasse = substr((string) $ligne, strlen('Mot de passe : '));

            return $destinataire->routes['mail'] === 'aya@exemple.com';
        });
        $this->assertNotSame('', $motDePasse);
        $this->assertTrue(Hash::check($motDePasse, $etudiant->fresh()->password));
    }
}
