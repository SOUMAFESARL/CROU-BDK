<?php

namespace Tests\Feature;

use App\Http\Controllers\admin\immobilier\equipements\EquipementController;
use App\Models\Equipement;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class EquipementsPageTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');
        Schema::create('type_equipement', function (Blueprint $t) { $t->string('id_type_equipement')->primary(); $t->string('name'); $t->timestamps(); $t->softDeletes(); });
        Schema::create('equipement', function (Blueprint $t) {
            $t->string('equipement_id')->primary(); $t->string('name'); $t->string('reference')->nullable(); $t->string('type_equipement_id')->nullable();
            $t->decimal('stock_initial'); $t->decimal('stock_actuel')->nullable(); $t->integer('threshold')->default(0); $t->string('photo')->nullable();
            $t->decimal('prix')->default(0); $t->dateTime('date_reception')->nullable(); $t->string('created_by')->nullable(); $t->timestamps();
        });
        Schema::create('equipement_mouvement', function (Blueprint $t) { $t->string('equipement_mouvement_id')->primary(); $t->string('equipement_id'); $t->string('type'); $t->decimal('quantity'); $t->string('reason')->nullable(); $t->string('created_by')->nullable(); $t->timestamps(); });

        DB::table('type_equipement')->insert([['id_type_equipement' => 'lit', 'name' => 'Literie'], ['id_type_equipement' => 'mob', 'name' => 'Mobilier']]);
        $rows = [['Matelas', 'lit', 50, 5], ['Oreiller', 'lit', 3, 5], ['Chaise', 'mob', 0, 2]];
        for ($i = 1; $i <= 10; $i++) {
            $rows[] = ["Table $i", 'mob', 20, 1];
        }
        foreach ($rows as $i => [$name, $type, $stock, $seuil]) {
            DB::table('equipement')->insert(['equipement_id' => "e$i", 'name' => $name, 'type_equipement_id' => $type, 'stock_initial' => $stock, 'threshold' => $seuil]);
        }
    }

    /** Props de la page Inertia `Admin/Hebergement/Equipements/Index`. */
    private function page(array $query): array
    {
        $request = Request::create('/admin/gestion-hebergement/equipements', 'GET', $query);
        $request->headers->set('X-Inertia', 'true');
        $this->app->instance('request', $request);

        $page = app()->call([app(EquipementController::class), 'index'], ['request' => $request])->toResponse($request)->getData(true);
        $this->assertSame('Admin/Hebergement/Equipements/Index', $page['component']);

        return $page['props'];
    }

    public function test_indicateurs_et_pagination_par_dix(): void
    {
        $data = $this->page([]);

        $this->assertSame(['tous' => 13, 'disponible' => 11, 'faible' => 1, 'rupture' => 1], $data['stats']);
        $this->assertSame(13, $data['equipements']['total']);
        $this->assertCount(10, $data['equipements']['data']);
        $this->assertEquals(253, $data['stockTotal']);
        // Sans admin connecté, aucune action n'est proposée.
        $this->assertNull($data['urls']['store']);
        $this->assertNull($data['urls']['exports']);
        $this->assertNull($data['equipements']['data'][0]['urls']['destroy']);
    }

    public function test_onglet_des_types_d_equipement(): void
    {
        DB::table('type_equipement')->insert(['id_type_equipement' => 'vide', 'name' => 'Cuisine']);
        $data = $this->page(['onglet' => 'types']);

        $this->assertSame('types', $data['onglet']);
        $this->assertSame('equipements', $this->page([])['onglet']);
        $types = collect($data['typesEquipement'])->keyBy('id');
        $this->assertSame(['Cuisine', 'Literie', 'Mobilier'], collect($data['typesEquipement'])->pluck('name')->all());
        $this->assertSame(2, $types['lit']['equipements']);
        $this->assertSame(11, $types['mob']['equipements']);
        $this->assertSame(0, $types['vide']['equipements']);
        // Sans admin connecté, aucune action n'est proposée.
        $this->assertNull($types['lit']['urls']['update']);
        $this->assertNull($data['urls']['storeType']);
    }

    public function test_onglet_des_equipements_affectes(): void
    {
        foreach (['cite' => 'id_cite', 'batiment' => 'id_batiment', 'chambre' => 'id_chambre'] as $table => $key) {
            Schema::create($table, function (Blueprint $t) use ($key) { $t->string($key)->primary(); $t->string('name')->nullable(); $t->string('code')->nullable(); $t->string('numero_chambre')->nullable(); $t->string('cite_id')->nullable(); $t->string('batiment_id')->nullable(); $t->softDeletes(); });
        }
        (require database_path('migrations/2026_09_28_000002_create_equipement_affectations.php'))->up();
        DB::table('cite')->insert(['id_cite' => 'c', 'name' => 'Cité A']);
        DB::table('equipement')->where('equipement_id', 'e0')->update(['stock_actuel' => 50]);
        app(\App\Services\EquipmentAllocationService::class)->allocate(['equipement_id' => 'e0', 'cite_id' => 'c', 'quantite' => 3, 'etat' => 'bon'], 'agent');

        // Sans le droit de consulter les affectations, l'onglet n'existe pas.
        $sansDroit = $this->page(['onglet' => 'affectations']);
        $this->assertSame('equipements', $sansDroit['onglet']);
        $this->assertNull($sansDroit['affectations']);
        $this->assertNull($sansDroit['urls']['onglets']['affectations']);

        $this->actingAs(new User(['id_user' => 'actor', 'role_id' => 1, 'name' => 'Admin']), 'admin');
        $this->assertNull($this->page([])['affectations'], 'Les affectations ne sont calculées que sur leur onglet.');

        $data = $this->page(['onglet' => 'affectations']);
        $this->assertSame('affectations', $data['onglet']);
        $this->assertStringContainsString('onglet=affectations', $data['urls']['onglets']['affectations']);
        $this->assertSame(['Matelas'], array_column($data['affectations']['affectations']['data'], 'equipement'));
        $this->assertStringContainsString('onglet=affectations', $data['affectations']['urls']['index']);
        $this->assertStringContainsString('onglet=affectations', $data['affectations']['urls']['filtres']['retournees']);
        $this->assertNull($data['affectations']['urls']['catalogue']);
        // Catalogue : « Exporter » propose Excel ou PDF à imprimer, avec les filtres en cours.
        $catalogue = $this->page(['statut' => 'faible']);
        $this->assertStringContainsString('equipements/excel?statut=faible', $catalogue['urls']['exports']['excel']);
        $this->assertStringContainsString('equipements/pdf?statut=faible', $catalogue['urls']['exports']['pdf']);
        // Bouton « Exporter » des affectations : Excel ou PDF à imprimer, avec les filtres de l'onglet.
        $this->assertSame(['excel', 'pdf'], array_keys($data['affectations']['urls']['exports']));
        $this->assertStringContainsString('affectations/excel?statut=actives', $data['affectations']['urls']['exports']['excel']);
        $this->assertStringContainsString('affectations/pdf?statut=actives', $data['affectations']['urls']['exports']['pdf']);
    }
    public function test_filtres_statut_type_et_recherche_sans_accents(): void
    {
        $this->assertSame(['Oreiller'], array_column($this->page(['statut' => 'faible'])['equipements']['data'], 'name'));
        $this->assertSame('faible', $this->page(['statut' => 'faible'])['equipements']['data'][0]['statut']);
        $this->assertSame(['Chaise'], array_column($this->page(['statut' => 'rupture'])['equipements']['data'], 'name'));
        $this->assertSame(2, $this->page(['type' => 'lit'])['equipements']['total']);
        $this->assertSame(2, $this->page(['q' => 'LITERIE'])['equipements']['total']);
        $this->assertSame('tous', $this->page(['statut' => 'inconnu'])['filters']['statut']);
        $this->assertSame('', $this->page(['type' => 'inconnu'])['filters']['type']);
    }

    public function test_suppression_depuis_le_formulaire_redirige_avec_un_message(): void
    {
        DB::table('equipement')->where('equipement_id', 'e2')->update(['stock_initial' => 0]);

        $response = app(EquipementController::class)->destroy(Equipement::find('e2'));

        $this->assertTrue($response->isRedirect());
        $this->assertSame('Équipement supprimé avec succès.', session('success'));
        $this->assertNull(Equipement::find('e2'));
    }

    public function test_entree_de_stock_sans_photo_enregistre_l_equipement_et_le_mouvement(): void
    {
        $this->actingAs(new User(['id_user' => 'ADM1']), 'admin');
        $request = Request::create('/admin/gestion-hebergement/equipements', 'POST', [
            'type_equipement_id' => 'lit', 'name' => 'Matelas 2 places', 'stock_initial' => 12,
            'prix' => 25000, 'threshold' => 3, 'date_reception' => '2026-10-17',
        ]);
        $this->app->instance('request', $request);

        app(EquipementController::class)->store($request);

        $this->assertSame('Équipement enregistré avec succès.', session('success'));
        $equipement = Equipement::where('name', 'Matelas 2 places')->firstOrFail();
        $this->assertNull($equipement->photo);
        $this->assertSame('ADM1', $equipement->created_by);
        $this->assertEquals(12, $equipement->stock_actuel);
        $this->assertSame(1, $equipement->mouvements()->where('type', 'entry')->where('quantity', 12)->count());
    }

    public function test_entree_de_stock_invalide_renvoie_les_erreurs_par_champ(): void
    {
        $this->actingAs(new User(['code' => 'ADM1']), 'admin');
        $request = Request::create('/admin/gestion-hebergement/equipements', 'POST', [
            'type_equipement_id' => 'inconnu', 'name' => '', 'stock_initial' => -1, 'threshold' => 0,
        ]);

        try {
            app(EquipementController::class)->store($request);
            $this->fail('Une erreur de validation était attendue.');
        } catch (\Illuminate\Validation\ValidationException $e) {
            $this->assertEqualsCanonicalizing(['type_equipement_id', 'name', 'stock_initial'], array_keys($e->errors()));
        }
        $this->assertSame(13, Equipement::count());
    }
}
