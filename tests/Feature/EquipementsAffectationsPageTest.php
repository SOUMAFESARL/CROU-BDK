<?php

namespace Tests\Feature;

use App\Http\Controllers\admin\immobilier\equipements\EquipmentAllocationController;
use App\Models\Chambre;
use App\Services\EquipmentAllocationService;
use App\Services\EtudiantChambre;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class EquipementsAffectationsPageTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');
        Schema::create('equipement', function (Blueprint $t) { $t->string('equipement_id')->primary(); $t->string('name'); $t->decimal('stock_initial'); $t->decimal('stock_actuel')->nullable(); $t->timestamps(); });
        Schema::create('equipement_mouvement', function (Blueprint $t) { $t->string('equipement_mouvement_id')->primary(); $t->string('equipement_id'); $t->string('type'); $t->decimal('quantity'); $t->string('reason')->nullable(); $t->string('created_by')->nullable(); $t->timestamps(); });
        foreach (['cite' => 'id_cite', 'batiment' => 'id_batiment', 'chambre' => 'id_chambre'] as $table => $key) {
            Schema::create($table, function (Blueprint $t) use ($key) { $t->string($key)->primary(); $t->string('name')->nullable(); $t->string('numero_chambre')->nullable(); $t->string('cite_id')->nullable(); $t->string('batiment_id')->nullable(); $t->softDeletes(); });
        }
        (require database_path('migrations/2026_09_28_000002_create_equipement_affectations.php'))->up();
        DB::table('equipement')->insert([['equipement_id' => 'e', 'name' => 'Matelas', 'stock_initial' => 10], ['equipement_id' => 'f', 'name' => 'Chaise', 'stock_initial' => 5]]);
        DB::table('cite')->insert([['id_cite' => 'c', 'name' => 'Cité A'], ['id_cite' => 'd', 'name' => 'Cité B']]);
        DB::table('batiment')->insert(['id_batiment' => 'b', 'name' => 'Bât. 1', 'cite_id' => 'c']);
        DB::table('chambre')->insert(['id_chambre' => 'r', 'numero_chambre' => '12', 'cite_id' => 'c', 'batiment_id' => 'b']);

        $service = app(EquipmentAllocationService::class);
        $service->allocate(['equipement_id' => 'e', 'cite_id' => 'c', 'batiment_id' => 'b', 'chambre_id' => 'r', 'quantite' => 4, 'etat' => 'bon'], 'agent');
        $service->allocate(['equipement_id' => 'f', 'cite_id' => 'd', 'quantite' => 2, 'etat' => 'defectueux'], 'agent');
        $retour = $service->allocate(['equipement_id' => 'e', 'cite_id' => 'c', 'quantite' => 1, 'etat' => 'bon'], 'agent');
        $service->returnToStock($retour, 'agent');
    }

    public function test_la_chambre_etudiante_n_affiche_que_ses_equipements_actuellement_affectes(): void
    {
        DB::table('chambre')->insert(['id_chambre' => 'r2', 'numero_chambre' => '13', 'cite_id' => 'c', 'batiment_id' => 'b']);
        $allocations = app(EquipmentAllocationService::class);
        $autre = ['equipement_id' => 'f', 'cite_id' => 'c', 'batiment_id' => 'b', 'quantite' => 1, 'etat' => 'bon'];
        $retour = $allocations->allocate($autre + ['chambre_id' => 'r'], 'agent');
        $allocations->returnToStock($retour, 'agent');
        $allocations->allocate($autre + ['chambre_id' => 'r2'], 'agent');

        $chambres = app(EtudiantChambre::class);
        $chambre = Chambre::findOrFail('r');
        $this->assertSame([
            ['id' => 'e', 'nom' => 'Matelas', 'quantite' => 4, 'etat' => 'Bon état', 'ton' => 'success'],
        ], $chambres->equipements($chambre));
        $this->assertSame(['WC', 'Douche', 'Prise', 'Cuisine', 'Matelas'],
            array_column($chambres->equipements($chambre, inclureEquipementsDeBase: true), 'nom'));
    }

    public function test_telechargement_du_pdf_des_stocks(): void
    {
        Schema::create('type_equipement', function (Blueprint $table) {
            $table->string('id_type_equipement')->primary();
            $table->string('name');
        });
        $this->actingAs(new \App\Models\User(['id_user' => 'actor', 'role_id' => 1, 'name' => 'Admin']), 'admin');

        $url = route('admin.hebergement.equipements.pdf', ['q' => 'matelas']);
        $pdf = $this->get($url)->assertOk()
            ->assertHeader('Content-Type', 'application/pdf')
            ->assertDownload('liste-des-stocks.pdf');

        $this->assertStringStartsWith('%PDF-', $pdf->getContent());
    }


    public function test_telechargement_du_pdf_des_affectations_filtrees(): void
    {
        $this->actingAs(new \App\Models\User(['id_user' => 'actor', 'role_id' => 1, 'name' => 'Admin']), 'admin');

        $url = route('admin.hebergement.equipements.affectations.pdf', [
            'cite_id' => 'c',
            'statut' => 'retournees',
            'q' => 'Matelas',
        ]);
        $pdf = $this->get($url)->assertOk()
            ->assertHeader('Content-Type', 'application/pdf')
            ->assertDownload('liste-des-affectations.pdf');

        $this->assertStringStartsWith('%PDF-', $pdf->getContent());
    }


    private function page(array $query): array
    {
        $request = Request::create('/admin/gestion-hebergement/equipements/affectations', 'GET', $query);
        $request->headers->set('X-Inertia', 'true');
        $this->app->instance('request', $request);

        $page = app()->call([app(EquipmentAllocationController::class), 'index'], ['request' => $request])->toResponse($request)->getData(true);
        $this->assertSame('Admin/Hebergement/Equipements/Affectations', $page['component']);

        return $page['props'];
    }

    public function test_affectation_par_cite_batiment_et_chambre(): void
    {
        DB::table('batiment')->insert(['id_batiment' => 'b2', 'name' => 'Bâtiment 2', 'cite_id' => 'c']);
        DB::table('chambre')->insert([
            ['id_chambre' => 'r2', 'numero_chambre' => '13', 'cite_id' => 'c', 'batiment_id' => 'b'],
            ['id_chambre' => 'r3', 'numero_chambre' => '14', 'cite_id' => 'c', 'batiment_id' => 'b2'],
        ]);

        $service = app(EquipmentAllocationService::class);
        $data = ['equipement_id' => 'e', 'cite_id' => 'c', 'quantite' => 2, 'etat' => 'bon'];
        $this->assertSame(1, $service->allocateToLocation($data + ['batiment_id' => 'b', 'chambre_id' => 'r2'], 'agent'));
        try {
            $service->allocateToLocation($data + ['batiment_id' => 'b', 'chambre_id' => 'r2'], 'agent');
            $this->fail('Une chambre déjà équipée doit être exclue.');
        } catch (\Illuminate\Validation\ValidationException $exception) {
            $this->assertArrayHasKey('chambre_id', $exception->errors());
        }
        $this->assertSame(1, $service->allocateToLocation($data + ['batiment_id' => 'b2'], 'agent'));

        $autre = ['equipement_id' => 'f', 'cite_id' => 'c', 'quantite' => 2, 'etat' => 'bon'];
        try {
            $service->allocateToLocation($autre, 'agent');
            $this->fail('Le stock de la cité doit être vérifié avant les sorties.');
        } catch (\Illuminate\Validation\ValidationException $exception) {
            $this->assertStringContainsString('Quantité demandée : 6', $exception->errors()['quantite'][0]);
        }
        $this->assertSame(0, DB::table('equipement_affectations')->where('equipement_id', 'f')->where('cite_id', 'c')->count());

        $autre['quantite'] = 1;
        $this->assertSame(3, $service->allocateToLocation($autre, 'agent'));
        $this->assertSame(['r', 'r2', 'r3'], DB::table('equipement_affectations')->where('equipement_id', 'f')
            ->where('cite_id', 'c')->orderBy('chambre_id')->pluck('chambre_id')->all());
        $this->assertEquals(0, \App\Models\Equipement::findOrFail('f')->stock_actuel);
    }

    public function test_indicateurs(): void
    {
        $data = $this->page([]);

        $this->assertSame('actives', $data['statut']);
        $this->assertSame(['actives' => 2, 'unites' => 6, 'retournees' => 1, 'a_reparer' => 1, 'defectueux' => 1], array_diff_key($data['stats'], ['magasin' => 0]));
        $this->assertEquals(9, $data['stats']['magasin']);
        $this->assertSame(2, $data['affectations']['total']);
        $this->assertSame(['Cité A', 'Cité B'], array_column($data['cites'], 'name'));
        $this->assertSame([['id' => 'b', 'name' => 'Bât. 1', 'cite_id' => 'c']], $data['batiments']);
    }

    public function test_filtres_statut_cite_et_recherche(): void
    {
        $retournees = $this->page(['statut' => 'retournees'])['affectations'];
        $this->assertSame(1, $retournees['total']);
        $this->assertNotNull($retournees['data'][0]['retourne_le']);
        $this->assertSame(['Chaise'], array_column($this->page(['statut' => 'a_reparer'])['affectations']['data'], 'equipement'));
        $this->assertSame(['Matelas'], array_column($this->page(['cite_id' => 'c'])['affectations']['data'], 'equipement'));
        $this->assertSame(['Chaise'], array_column($this->page(['q' => 'chai'])['affectations']['data'], 'equipement'));
        $this->assertSame('actives', $this->page(['statut' => 'inconnu'])['statut']);
    }

    public function test_historique_des_mouvements_filtre_et_indicateurs(): void
    {
        Schema::create('type_equipement', function (Blueprint $t) { $t->string('id_type_equipement')->primary(); $t->string('name'); });
        Schema::table('equipement', function (Blueprint $t) { $t->string('type_equipement_id')->nullable(); $t->decimal('threshold')->default(0); });
        Schema::create('users', function (Blueprint $t) { $t->id(); $t->string('code'); $t->string('name'); $t->softDeletes(); });

        $historique = function (array $query) {
            $request = Request::create('/admin/gestion-hebergement/equipements/e/mouvement', 'GET', $query);
            $request->headers->set('X-Inertia', 'true');
            $this->app->instance('request', $request);

            $page = app()->call([app(\App\Http\Controllers\admin\immobilier\equipements\EquipementController::class), 'mouvements'], [
                'request' => $request, 'materiel' => \App\Models\Equipement::findOrFail('e'),
            ])->toResponse($request)->getData(true);
            $this->assertSame('Admin/Hebergement/Equipements/Historique', $page['component']);

            return $page['props'];
        };

        $data = $historique([]);
        $this->assertSame('tous', $data['type']);
        // Stock initial reporté en entrée + 2 affectations (sorties) + 1 retour (entrée).
        $this->assertSame(4, $data['stats']['tous']);
        $this->assertSame(2, $data['stats']['entry']);
        $this->assertSame(2, $data['stats']['exit']);
        $this->assertSame(4, $data['mouvements']['total']);
        $this->assertSame('Matelas', $data['equipement']['name']);

        $sorties = $historique(['type' => 'exit']);
        $this->assertSame(2, $sorties['mouvements']['total']);
        $this->assertSame(['exit', 'exit'], array_column($sorties['mouvements']['data'], 'type'));
        $this->assertSame('tous', $historique(['type' => 'inconnu'])['type']);
    }
}
