<?php

namespace Tests\Feature;

use App\Http\Controllers\admin\immobilier\parc_immobilier\ParcImmobilierController;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** Formulaires en plusieurs étapes du parc (cité, bâtiment, chambres) et règles serveur associées. */
class ParcImmobilierFormTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');

        Schema::create('users', function (Blueprint $t) {
            $t->string('id_user')->primary(); $t->string('name');
            foreach (['matricule', 'telephone_principal', 'telephone_secondaire', 'email', 'email_secondaire', 'campus_id'] as $column) {
                $t->string($column)->nullable();
            }
            $t->integer('role_id')->nullable(); $t->timestamps(); $t->softDeletes();
        });
        Schema::create('type_cite', function (Blueprint $t) { $t->string('id_type_cite')->primary(); $t->string('name'); $t->timestamps(); $t->softDeletes(); });
        Schema::create('type_chambre', function (Blueprint $t) {
            $t->string('id_type_chambre')->primary(); $t->string('name'); $t->double('montant')->default(0); $t->text('equipement')->nullable(); $t->timestamps();
        });
        Schema::create('reglement_interieur', function (Blueprint $t) { $t->string('id_reglement')->primary(); $t->string('titre'); $t->timestamps(); });
        Schema::create('cite', function (Blueprint $t) {
            $t->string('id_cite')->primary(); $t->string('code_cite')->nullable(); $t->string('name');
            foreach (['type_cite_id', 'campus_id', 'adresse', 'responsable_id', 'statut', 'telephone1', 'telephone2', 'telephone3',
                'email1', 'email2', 'reglement_interieur_id', 'plan', 'created_by', 'updated_by', 'deleted_by'] as $column) {
                $t->string($column)->nullable();
            }
            foreach (['capacite_max', 'nombre_batiments', 'annee_construction'] as $column) {
                $t->integer($column)->nullable();
            }
            foreach (['wifi_gratuit', 'salle_etude', 'infirmerie', 'restaurant'] as $column) {
                $t->boolean($column)->default(false);
            }
            $t->decimal('superficie')->nullable(); $t->float('latitude')->nullable(); $t->float('longitude')->nullable();
            $t->timestamps(); $t->softDeletes();
        });
        Schema::create('batiment', function (Blueprint $t) {
            $t->string('id_batiment')->primary(); $t->string('name');
            foreach (['cite_id', 'campus_id', 'responsable_id', 'type_occupation_id', 'type_architecture', 'etat_initial', 'description', 'plan_file', 'created_by', 'updated_by'] as $column) {
                $t->string($column)->nullable();
            }
            foreach (['total_chambres', 'total_etages', 'total_ailes'] as $column) {
                $t->integer($column)->default(0);
            }
            foreach (['services_acces_handicape', 'services_ascenseur', 'services_gardiennage'] as $column) {
                $t->boolean($column)->default(false);
            }
            $t->string('statut')->default('actif'); $t->float('latitude')->nullable(); $t->float('longitude')->nullable();
            $t->timestamps(); $t->softDeletes();
        });

        Schema::create('aile_batiment', function (Blueprint $t) {
            $t->increments('id_aile_batiment'); $t->string('code_aile'); $t->string('batiment_id'); $t->integer('numero')->default(1);
            $t->string('name')->nullable(); $t->integer('nombre_niveaux')->default(0); $t->integer('total_chambres')->default(0);
            $t->integer('ordre_display')->default(1); $t->string('created_by')->nullable(); $t->timestamps();
        });
        Schema::create('niveau_aile_batiment', function (Blueprint $t) {
            $t->increments('id_niveau_aile'); $t->string('code_aile'); $t->string('niveau_aile_code'); $t->integer('niveau_numero')->default(0);
            $t->string('type_occupation')->nullable(); $t->integer('total_chambres')->default(0); $t->string('created_by')->nullable(); $t->timestamps();
        });
        Schema::create('chambre', function (Blueprint $t) {
            $t->string('id_chambre')->primary();
            foreach (['numero_chambre', 'niveau_aile_code', 'code_aile', 'batiment_id', 'cite_id', 'campus_id', 'type_occupation_id', 'type_chambre_id', 'created_by'] as $column) {
                $t->string($column)->nullable();
            }
            $t->string('etat')->default('disponible'); $t->integer('capacite_max')->default(1); $t->integer('occupants_actuels')->default(0);
            $t->timestamps(); $t->softDeletes();
        });

        Schema::create('assignation_chambres', function (Blueprint $t) {
            $t->string('id_assignation')->primary(); $t->string('chambre_id'); $t->string('statut'); $t->dateTime('date_fin')->nullable(); $t->timestamps();
        });

        DB::table('users')->insert(['id_user' => 'resp', 'name' => 'Kouassi Responsable', 'telephone_principal' => '0700000000', 'email' => 'resp@crou.ci']);
        DB::table('type_cite')->insert([
            ['id_type_cite' => 'tm', 'name' => 'Mixte'],
            ['id_type_cite' => 'th', 'name' => 'Uniquement Homme'],
            ['id_type_cite' => 'tf', 'name' => 'Uniquement Femme'],
        ]);
        DB::table('type_chambre')->insert([
            ['id_type_chambre' => 'ind', 'name' => 'Individuelle', 'montant' => 12000, 'equipement' => '{"Chaise":"Chaise","Table":"Table"}'],
            ['id_type_chambre' => 'dbl', 'name' => 'Double', 'montant' => 6000, 'equipement' => null],
        ]);
        DB::table('reglement_interieur')->insert(['id_reglement' => 'reg1', 'titre' => 'Règlement 2026']);
        DB::table('cite')->insert([
            ['id_cite' => 'cH', 'code_cite' => 'CH', 'name' => 'Cité Hommes', 'type_cite_id' => 'th', 'campus_id' => 'k1', 'statut' => 'ouvert', 'latitude' => 8.04, 'longitude' => -2.8],
            ['id_cite' => 'cM', 'code_cite' => 'CM', 'name' => 'Cité Mixte', 'type_cite_id' => 'tm', 'campus_id' => 'k1', 'statut' => 'ouvert', 'latitude' => null, 'longitude' => null],
        ]);
        DB::table('batiment')->insert([
            'id_batiment' => 'b1', 'name' => 'BAT A', 'cite_id' => 'cH', 'type_occupation_id' => 'th', 'type_architecture' => 'simple',
            'etat_initial' => 'operationnel', 'total_chambres' => 12, 'total_etages' => 3, 'total_ailes' => 1, 'services_ascenseur' => true,
        ]);

        $this->actingAs(new User(['id_user' => 'actor', 'role_id' => 1, 'name' => 'Admin', 'campus_id' => 'k1']), 'admin');
    }

    public function test_formulaire_cite_rendu_avec_inertia(): void
    {
        $page = $this->formPage(['type' => 'cite']);

        $this->assertSame('Admin/Hebergement/ParcImmobilier/Form', $page['component']);
        $props = $page['props'];
        $this->assertSame('cite', $props['type']);
        $this->assertSame('create', $props['mode']);
        $this->assertNull($props['item']);
        $this->assertSame('k1', $props['campusId']);
        $this->assertSame([['id' => 'reg1', 'name' => 'Règlement 2026']], $props['reglements']);
        $this->assertSame('resp@crou.ci', collect($props['users'])->firstWhere('id', 'resp')['email']);
        $this->assertSame(route('admin.hebergement.parc-immobilier.storeCite'), $props['urls']['submit']);
        $this->assertArrayNotHasKey('batiments', $props);
    }

    public function test_modification_d_un_batiment_prerempli(): void
    {
        $props = $this->formPage(['type' => 'batiment', 'edit' => 1, 'id' => 'b1'])['props'];

        $this->assertSame('edit', $props['mode']);
        $this->assertSame(route('admin.hebergement.parc-immobilier.updateBatiment'), $props['urls']['submit']);
        $this->assertSame('cH', $props['item']['code_cite']);
        $this->assertSame('th', $props['item']['type_occupation']);
        $this->assertTrue($props['item']['ascenseur']);
        $this->assertSame(12, $props['item']['total_chambres']);
        // La cité porte son type : le formulaire limite le type d'occupation du bâtiment.
        $this->assertSame('th', collect($props['cites'])->firstWhere('id', 'cH')['type_cite_id']);
    }

    public function test_formulaire_chambres_avec_batiments_et_types(): void
    {
        $props = $this->formPage(['type' => 'chambre', 'batiment' => 'b1'])['props'];

        $this->assertSame('chambre', $props['type']);
        $this->assertSame('b1', $props['selection']['batiment']);
        $this->assertSame([['id' => 'b1', 'name' => 'BAT A', 'cite_id' => 'cH', 'type_occupation_id' => 'th', 'type_architecture' => 'simple', 'actif' => true]], $props['batiments']);
        $types = collect($props['typesChambre'])->keyBy('id');
        $this->assertSame(['Chaise', 'Table'], $types['ind']['equipements']);
        $this->assertSame(1, $types['ind']['capacite']);
        $this->assertSame(2, $types['dbl']['capacite']);
        $this->assertSame([], $types['dbl']['equipements']);
        $this->assertNotNull($props['urls']['massCreate']);
    }

    public function test_nombre_de_lits_vient_du_type_de_chambre(): void
    {
        DB::table('type_chambre')->insert([
            ['id_type_chambre' => 'cd', 'name' => 'Chambre double', 'montant' => 6000],
            ['id_type_chambre' => 'std', 'name' => 'Standard', 'montant' => 6000],
        ]);
        (require database_path('migrations/2026_12_29_000002_add_nb_lits_to_type_chambre.php'))->up();
        $this->assertEquals(['ind' => 1, 'dbl' => 2, 'cd' => 2, 'std' => 1], DB::table('type_chambre')->pluck('nb_lits', 'id_type_chambre')->all());
        DB::table('type_chambre')->where('id_type_chambre', 'std')->update(['nb_lits' => 2]);
        Schema::table('type_chambre', function (Blueprint $t) {
            $t->integer('caution')->default(0); $t->integer('avance')->default(0); $t->integer('superficie')->default(0);
        });
        Schema::table('chambre', function (Blueprint $t) {
            foreach (['niveau_confort', 'equipements', 'updated_by'] as $colonne) {
                $t->string($colonne)->nullable();
            }
            foreach (['superficie', 'pmr', 'prix', 'nb_lits', 'avance', 'caution'] as $colonne) {
                $t->integer($colonne)->default(0);
            }
        });
        if (! Schema::hasTable('lits')) {
            Schema::create('lits', function (Blueprint $t) {
                $t->id(); $t->string('chambre_id'); $t->integer('numero'); $t->timestamps(); $t->unique(['chambre_id', 'numero']);
            });
        }
        foreach (['date_assignation', 'lit_id'] as $colonne) {
            if (! Schema::hasColumn('assignation_chambres', $colonne)) {
                Schema::table('assignation_chambres', fn (Blueprint $t) => $t->string($colonne)->nullable());
            }
        }
        DB::table('chambre')->insert(['id_chambre' => 'n1', 'batiment_id' => 'b1', 'cite_id' => 'cH', 'niveau_aile_code' => 'N1']);
        $controleur = app(ParcImmobilierController::class);

        // La valeur envoyée par un ancien formulaire est ignorée.
        $reponse = $controleur->massCreateChambres($this->requete('PUT', [
            'niveau_code' => 'N1', 'batiment_code' => 'b1',
            'configurations' => [['type_chambre_code' => 'std', 'quantity' => 1, 'typeOccupation' => 'th', 'nb_lits' => 1]],
        ]));
        $this->assertSame(200, $reponse->getStatusCode(), $reponse->getContent());
        $chambre = DB::table('chambre')->where('id_chambre', 'n1')->first();
        $this->assertEquals([2, 2], [$chambre->nb_lits, $chambre->capacite_max]);
        $this->assertSame(2, DB::table('lits')->where('chambre_id', 'n1')->count());

        // Changer le type d'une chambre change son nombre de lits.
        $reponse = $controleur->updateChambre($this->requete('PUT', ['code' => 'n1', 'numero_chambre' => '1', 'type_chambre_code' => 'ind']));
        $this->assertSame(200, $reponse->getStatusCode(), $reponse->getContent());
        $chambre = DB::table('chambre')->where('id_chambre', 'n1')->first();
        $this->assertEquals([1, 1], [$chambre->nb_lits, $chambre->capacite_max]);
    }

    public function test_cite_refusee_sans_les_champs_obligatoires(): void
    {
        try {
            app(ParcImmobilierController::class)->storeCite($this->requete('POST', ['campus_id' => 'k1', 'code_cite' => 'CH', 'latitude' => '120']));
            $this->fail('La validation aurait dû échouer.');
        } catch (ValidationException $e) {
            $erreurs = $e->errors();
            foreach (['name', 'type_cite', 'capacite_max', 'adresse', 'longitude'] as $champ) {
                $this->assertArrayHasKey($champ, $erreurs, $champ);
            }
            // Code déjà utilisé par une autre cité, latitude hors limites.
            $this->assertArrayHasKey('code_cite', $erreurs);
            $this->assertArrayHasKey('latitude', $erreurs);
        }
        $this->assertSame(2, DB::table('cite')->count());
    }

    public function test_une_cite_occupee_ne_peut_pas_passer_a_un_statut_non_ouvert(): void
    {
        $this->structureB1();
        DB::table('assignation_chambres')->insert([
            'id_assignation' => 'resident-1', 'chambre_id' => 'c1', 'statut' => 'confirmee',
        ]);

        foreach (['ferme', 'en_renovation', 'en_construction'] as $statut) {
            try {
                app(\App\Http\Services\CiteService::class)->updateCite('cH', ['statut' => $statut]);
                $this->fail('Le changement de statut aurait du etre refuse.');
            } catch (ValidationException $e) {
                $this->assertStringContainsString('mise en sortie', $e->errors()['statut'][0]);
            }
            $this->assertSame('ouvert', DB::table('cite')->where('id_cite', 'cH')->value('statut'));
        }
    }

    public function test_cite_enregistree_sans_plan_et_telephones_normalises(): void
    {
        $reponse = app(ParcImmobilierController::class)->storeCite($this->requete('POST', [
            'campus_id' => 'k1', 'name' => 'Cité Nouvelle', 'code_cite' => 'CN', 'type_cite' => 'tf', 'statut' => 'ouvert',
            'capacite_max' => '300', 'nombre_batiments' => '', 'superficie' => '', 'annee_construction' => '2020',
            'responsable_id' => 'resp', 'telephone1' => '07 01 02 03 04', 'telephone2' => '', 'telephone3' => '',
            'email1' => 'cite@crou.ci', 'email2' => '', 'reglement_id' => 'reg1', 'adresse' => 'Bondoukou',
            'latitude' => '8.04', 'longitude' => '-2.8', 'wifi_gratuit' => '1',
        ]));

        $cite = DB::table('cite')->where('code_cite', 'CN')->first();
        $this->assertNotNull($cite);
        $this->assertSame('0701020304', $cite->telephone1);
        $this->assertNull($cite->plan);
        $this->assertEquals(1, $cite->wifi_gratuit);
        $this->assertEquals(0, $cite->restaurant);
        $this->assertSame('reg1', $cite->reglement_interieur_id);
        // Succès : retour au parc immobilier (et non sur le formulaire).
        $this->assertSame(route('admin.hebergement.parc-immobilier.index'), $reponse->getTargetUrl());
    }

    public function test_batiment_refuse_si_type_incompatible_avec_la_cite(): void
    {
        $reponse = $this->storeBatiment(['code_cite' => 'cH', 'name' => 'BAT B', 'type_occupation' => 'tf']);

        $this->assertSame(422, $reponse->getStatusCode());
        $this->assertArrayHasKey('type_occupation', $reponse->getData(true)['errors']);
        $this->assertSame(1, DB::table('batiment')->count());
    }

    public function test_batiment_refuse_si_nom_deja_utilise_ou_sans_chambre(): void
    {
        $doublon = $this->storeBatiment(['code_cite' => 'cH', 'name' => 'BAT A', 'type_occupation' => 'th']);
        $this->assertSame(422, $doublon->getStatusCode());
        $this->assertArrayHasKey('name', $doublon->getData(true)['errors']);

        // Cité mixte : tout type accepté, mais il faut au moins une chambre.
        $vide = $this->storeBatiment(['code_cite' => 'cM', 'name' => 'BAT M', 'type_occupation' => 'tf'], 0);
        $this->assertSame(422, $vide->getStatusCode());
        $this->assertSame(['structure_data'], array_keys($vide->getData(true)['errors']));
    }

    public function test_modification_batiment_refusee_si_nom_pris_dans_la_cite(): void
    {
        DB::table('batiment')->insert(['id_batiment' => 'b2', 'name' => 'BAT C', 'cite_id' => 'cH', 'type_occupation_id' => 'th']);
        $request = $this->requete('PUT', [
            'code' => 'b2',
            'batiment_data' => json_encode(['code_cite' => 'cH', 'name' => 'BAT A', 'type_occupation' => 'th']),
        ]);

        $reponse = app(ParcImmobilierController::class)->updateBatiment($request);

        $this->assertSame(422, $reponse->getStatusCode());
        $this->assertArrayHasKey('name', $reponse->getData(true)['errors']);
        $this->assertSame('BAT C', DB::table('batiment')->where('id_batiment', 'b2')->value('name'));
    }

    public function test_modification_batiment_affiche_les_niveaux_existants(): void
    {
        $this->structureB1();

        $structure = $this->formPage(['type' => 'batiment', 'edit' => 1, 'id' => 'b1'])['props']['item']['structure'];

        $this->assertCount(1, $structure);
        $this->assertSame('A1', $structure[0]['code']);
        $this->assertSame([0, 1], array_column($structure[0]['niveaux'], 'numero'));
        $this->assertSame([2, 1], array_column($structure[0]['niveaux'], 'chambres'));
        $this->assertSame([0, 1], array_column($structure[0]['niveaux'], 'occupees'));
        $this->assertSame('hommes', $structure[0]['niveaux'][0]['type_occupation']);
    }

    public function test_modification_batiment_ajoute_chambres_et_etage(): void
    {
        $this->structureB1();

        $reponse = $this->updateB1([
            ['code' => 'A1', 'nom' => 'Aile Principale', 'niveaux' => [
                ['code' => 'N0', 'numero' => 0, 'chambres' => 3, 'type_occupation' => 'uniquement homme'],
                ['code' => 'N1', 'numero' => 1, 'chambres' => 1, 'type_occupation' => 'uniquement homme'],
                ['code' => null, 'numero' => 2, 'chambres' => 2, 'type_occupation' => 'uniquement homme'],
            ]],
        ]);

        $this->assertSame(200, $reponse->getStatusCode(), json_encode($reponse->getData(true)));
        $this->assertSame(3, DB::table('chambre')->where('niveau_aile_code', 'N0')->count());
        $nouveau = DB::table('niveau_aile_batiment')->where('code_aile', 'A1')->where('niveau_numero', 2)->first();
        $this->assertNotNull($nouveau);
        $this->assertSame(2, DB::table('chambre')->where('niveau_aile_code', $nouveau->niveau_aile_code)->count());
        $batiment = DB::table('batiment')->where('id_batiment', 'b1')->first();
        $this->assertEquals(6, $batiment->total_chambres);
        $this->assertEquals(3, $batiment->total_etages);
    }

    public function test_modification_batiment_refuse_moins_de_chambres_ou_niveau_occupe_change(): void
    {
        $this->structureB1();

        $diminution = $this->updateB1([['code' => 'A1', 'nom' => 'Aile Principale', 'niveaux' => [
            ['code' => 'N0', 'numero' => 0, 'chambres' => 1, 'type_occupation' => 'uniquement homme'],
        ]]]);
        $this->assertSame(422, $diminution->getStatusCode());
        $this->assertArrayHasKey('structure_data', $diminution->getData(true)['errors']);

        // Le premier étage a une chambre occupée : son occupation ne change pas.
        $occupe = $this->updateB1([['code' => 'A1', 'nom' => 'Aile Principale', 'niveaux' => [
            ['code' => 'N1', 'numero' => 1, 'chambres' => 1, 'type_occupation' => 'mixte'],
        ]]]);
        $this->assertSame(422, $occupe->getStatusCode());
        $this->assertSame(3, DB::table('chambre')->count());
        $this->assertSame('hommes', DB::table('niveau_aile_batiment')->where('niveau_aile_code', 'N1')->value('type_occupation'));
    }

    public function test_modification_batiment_retire_les_niveaux_superieurs_libres(): void
    {
        $this->structureB1();
        DB::table('niveau_aile_batiment')->insert(['code_aile' => 'A1', 'niveau_aile_code' => 'N2', 'niveau_numero' => 2, 'type_occupation' => 'hommes', 'total_chambres' => 2]);
        DB::table('chambre')->insert([
            ['id_chambre' => 'c4', 'niveau_aile_code' => 'N2', 'code_aile' => 'A1', 'batiment_id' => 'b1', 'cite_id' => 'cH', 'occupants_actuels' => 0, 'etat' => 'disponible'],
            ['id_chambre' => 'c5', 'niveau_aile_code' => 'N2', 'code_aile' => 'A1', 'batiment_id' => 'b1', 'cite_id' => 'cH', 'occupants_actuels' => 0, 'etat' => 'disponible'],
        ]);
        $garder = fn (array $codes) => array_map(fn ($code) => ['code' => $code, 'numero' => (int) substr($code, 1), 'chambres' => $code === 'N0' ? 2 : 1, 'type_occupation' => 'uniquement homme'], $codes);

        // Pas de retrait « par le milieu » : l'étage 1 est sous l'étage 2 gardé.
        $milieu = $this->updateB1([['code' => 'A1', 'nom' => 'Aile Principale', 'niveaux' => $garder(['N0', 'N2']), 'niveaux_retires' => ['N1']]]);
        $this->assertSame(422, $milieu->getStatusCode());
        $this->assertStringContainsString('plus haut', $milieu->getData(true)['message']);

        // Étage 1 occupé : on ne peut retirer que l'étage 2.
        $occupe = $this->updateB1([['code' => 'A1', 'nom' => 'Aile Principale', 'niveaux' => $garder(['N0']), 'niveaux_retires' => ['N2', 'N1']]]);
        $this->assertSame(422, $occupe->getStatusCode());
        $this->assertSame(5, DB::table('chambre')->whereNull('deleted_at')->count());

        // Une proposition en cours sur une chambre bloque aussi le retrait.
        DB::table('assignation_chambres')->insert(['id_assignation' => 'as1', 'chambre_id' => 'c4', 'statut' => 'en_attente']);
        $attribue = $this->updateB1([['code' => 'A1', 'nom' => 'Aile Principale', 'niveaux' => $garder(['N0', 'N1']), 'niveaux_retires' => ['N2']]]);
        $this->assertSame(422, $attribue->getStatusCode());
        DB::table('assignation_chambres')->delete();

        $ok = $this->updateB1([['code' => 'A1', 'nom' => 'Aile Principale', 'niveaux' => $garder(['N0', 'N1']), 'niveaux_retires' => ['N2']]]);
        $this->assertSame(200, $ok->getStatusCode(), json_encode($ok->getData(true)));
        $this->assertFalse(DB::table('niveau_aile_batiment')->where('niveau_aile_code', 'N2')->exists());
        $this->assertSame(2, DB::table('chambre')->where('niveau_aile_code', 'N2')->whereNotNull('deleted_at')->count());
        $batiment = DB::table('batiment')->where('id_batiment', 'b1')->first();
        $this->assertEquals(3, $batiment->total_chambres);
        $this->assertEquals(2, $batiment->total_etages);
    }

    /** b1 : une aile, RDC (2 chambres libres) et étage 1 (1 chambre occupée). */
    private function structureB1(): void
    {
        DB::table('aile_batiment')->insert(['code_aile' => 'A1', 'batiment_id' => 'b1', 'numero' => 1, 'name' => 'Aile Principale', 'nombre_niveaux' => 2, 'total_chambres' => 3]);
        DB::table('niveau_aile_batiment')->insert([
            ['code_aile' => 'A1', 'niveau_aile_code' => 'N0', 'niveau_numero' => 0, 'type_occupation' => 'hommes', 'total_chambres' => 2],
            ['code_aile' => 'A1', 'niveau_aile_code' => 'N1', 'niveau_numero' => 1, 'type_occupation' => 'hommes', 'total_chambres' => 1],
        ]);
        DB::table('chambre')->insert([
            ['id_chambre' => 'c1', 'niveau_aile_code' => 'N0', 'code_aile' => 'A1', 'batiment_id' => 'b1', 'cite_id' => 'cH', 'occupants_actuels' => 0, 'etat' => 'disponible'],
            ['id_chambre' => 'c2', 'niveau_aile_code' => 'N0', 'code_aile' => 'A1', 'batiment_id' => 'b1', 'cite_id' => 'cH', 'occupants_actuels' => 0, 'etat' => 'disponible'],
            ['id_chambre' => 'c3', 'niveau_aile_code' => 'N1', 'code_aile' => 'A1', 'batiment_id' => 'b1', 'cite_id' => 'cH', 'occupants_actuels' => 1, 'etat' => 'occupee'],
        ]);
    }

    public function test_batiment_occupe_ne_peut_pas_passer_en_renovation(): void
    {
        $this->structureB1();
        DB::table('assignation_chambres')->insert([
            'id_assignation' => 'resident-1', 'chambre_id' => 'c1', 'statut' => 'confirmee',
        ]);
        $request = $this->requete('PUT', [
            'code' => 'b1',
            'batiment_data' => json_encode([
                'code_cite' => 'cH', 'name' => 'BAT A', 'type_occupation' => 'th', 'etat_initial' => 'renovation',
            ]),
        ]);

        $response = app(ParcImmobilierController::class)->updateBatiment($request);
        $this->assertSame(422, $response->getStatusCode());
        $this->assertStringContainsString('mise en sortie', $response->getData(true)['errors']['etat_initial'][0]);
        $this->assertSame('operationnel', DB::table('batiment')->where('id_batiment', 'b1')->value('etat_initial'));
    }

    public function test_chambre_reservee_ne_peut_pas_etre_fermee_ni_mise_hors_service(): void
    {
        $this->structureB1();
        DB::table('assignation_chambres')->insert([
            'id_assignation' => 'reservation-1', 'chambre_id' => 'c1', 'statut' => 'en_attente',
        ]);

        foreach (['maintenance', 'hors_service', 'fermee'] as $etat) {
            try {
                app(\App\Http\Services\ChambreEtatService::class)->modifier('c1', ['etat' => $etat]);
                $this->fail('Une chambre reservee doit rester disponible pour son affectation.');
            } catch (ValidationException $e) {
                $this->assertStringContainsString('mise en sortie', $e->errors()['etat'][0]);
            }
            $this->assertSame('disponible', DB::table('chambre')->where('id_chambre', 'c1')->value('etat'));
        }
    }

    public function test_une_chambre_pleine_ne_peut_pas_etre_marquee_reservee(): void
    {
        $this->structureB1();
        DB::table('chambre')->where('id_chambre', 'c1')->update(['capacite_max' => 1, 'etat' => 'occupee']);
        DB::table('assignation_chambres')->insert([
            'id_assignation' => 'resident-1', 'chambre_id' => 'c1', 'statut' => 'confirmee',
        ]);

        try {
            app(\App\Http\Services\ChambreEtatService::class)->modifier('c1', ['etat' => 'reservee']);
            $this->fail('La chambre pleine ne peut pas etre reservee.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('etat', $e->errors());
        }

        $this->assertSame('occupee', DB::table('chambre')->where('id_chambre', 'c1')->value('etat'));
    }

    private function updateB1(array $ailes)
    {
        $request = $this->requete('PUT', [
            'code' => 'b1',
            'batiment_data' => json_encode(['code_cite' => 'cH', 'name' => 'BAT A', 'type_occupation' => 'th', 'structure_data' => ['ailes' => $ailes]]),
        ]);

        return app(ParcImmobilierController::class)->updateBatiment($request);
    }

    private function storeBatiment(array $donnees, int $chambres = 4)
    {
        $donnees += [
            'code_campus' => 'k1',
            'type_architecture' => 'simple',
            'etat_initial' => 'operationnel',
            'structure_data' => ['type' => 'simple', 'nombre_etages' => 0, 'etages' => [['etage_numero' => 0, 'chambres' => $chambres, 'type_occupation' => 'mixte']]],
        ];

        return app(ParcImmobilierController::class)->storeBatiment($this->requete('POST', ['batiment_data' => json_encode($donnees)]));
    }

    private function requete(string $methode, array $donnees): Request
    {
        $request = Request::create('/admin/gestion-hebergement/parc-immobilier', $methode, $donnees);
        $request->setUserResolver(fn ($guard = null) => auth('admin')->user());
        $this->app->instance('request', $request);

        return $request;
    }

    private function formPage(array $query): array
    {
        $request = Request::create('/admin/gestion-hebergement/parc-immobilier/create', 'GET', $query);
        $request->headers->set('X-Inertia', 'true');
        $request->setUserResolver(fn ($guard = null) => auth('admin')->user());
        $this->app->instance('request', $request);

        return app()->call([app(ParcImmobilierController::class), 'create'], ['request' => $request])->toResponse($request)->getData(true);
    }
}
