<?php

namespace Tests\Feature;

use App\Http\Controllers\admin\immobilier\parc_immobilier\ParcImmobilierController;
use App\Http\Controllers\MapController;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class ParcImmobilierPageTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');

        Schema::create('users', function (Blueprint $t) {
            $t->string('id_user')->primary(); $t->string('name'); $t->string('telephone_principal')->nullable();
            $t->integer('role_id')->nullable(); $t->string('campus_id')->nullable(); $t->timestamps(); $t->softDeletes();
        });
        Schema::create('campus', function (Blueprint $t) {
            $t->string('id_campus')->primary(); $t->string('name'); $t->string('adresse')->nullable(); $t->string('statut')->default('actif');
            $t->float('latitude')->nullable(); $t->float('longitude')->nullable(); $t->timestamps(); $t->softDeletes();
        });
        Schema::create('type_cite', function (Blueprint $t) { $t->string('id_type_cite')->primary(); $t->string('name'); $t->timestamps(); $t->softDeletes(); });
        Schema::create('type_chambre', function (Blueprint $t) { $t->string('id_type_chambre')->primary(); $t->string('name'); $t->timestamps(); $t->softDeletes(); });
        Schema::create('cite', function (Blueprint $t) {
            $t->string('id_cite')->primary(); $t->string('code_cite')->nullable(); $t->string('name');
            foreach (['type_cite_id', 'campus_id', 'adresse', 'responsable_id', 'statut', 'telephone1', 'updated_by'] as $column) {
                $t->string($column)->nullable();
            }
            foreach (['wifi_gratuit', 'salle_etude', 'infirmerie', 'restaurant'] as $column) {
                $t->boolean($column)->default(false);
            }
            $t->float('latitude')->nullable(); $t->float('longitude')->nullable();
            $t->timestamps(); $t->softDeletes();
        });
        Schema::create('batiment', function (Blueprint $t) {
            $t->string('id_batiment')->primary(); $t->string('name');
            foreach (['cite_id', 'campus_id', 'responsable_id', 'type_occupation_id', 'updated_by'] as $column) {
                $t->string($column)->nullable();
            }
            $t->string('statut')->default('actif'); $t->integer('total_etages')->default(0);
            $t->float('latitude')->nullable(); $t->float('longitude')->nullable(); $t->boolean('is_valid')->default(true);
            $t->timestamps(); $t->softDeletes();
        });
        Schema::create('chambre', function (Blueprint $t) {
            $t->string('id_chambre')->primary();
            foreach (['numero_chambre', 'type_chambre_id', 'type_occupation_id', 'batiment_id', 'cite_id', 'niveau_aile_code', 'niveau_confort', 'updated_by'] as $column) {
                $t->string($column)->nullable();
            }
            $t->string('statut')->default('actif'); $t->string('etat')->default('disponible');
            $t->integer('capacite_max')->default(1); $t->integer('nb_lits')->default(1); $t->integer('prix')->default(0);
            $t->decimal('superficie')->nullable(); $t->boolean('pmr')->default(false);
            $t->timestamps(); $t->softDeletes();
        });
        Schema::create('aile_batiment', function (Blueprint $t) {
            $t->increments('id_aile'); $t->string('code_aile'); $t->string('batiment_id'); $t->timestamps();
        });
        Schema::create('niveau_aile_batiment', function (Blueprint $t) {
            $t->increments('id_niveau_aile'); $t->string('niveau_aile_code'); $t->string('code_aile')->nullable(); $t->integer('niveau_numero'); $t->timestamps();
        });
        Schema::create('etudiants', function (Blueprint $t) {
            $t->string('nom')->nullable();
            $t->string('prenoms')->nullable();
            $t->string('id_etudiant')->primary(); $t->string('name'); $t->string('matricule')->nullable(); $t->timestamps(); $t->softDeletes();
        });
        Schema::create('assignation_chambres', function (Blueprint $t) {
            $t->string('id_assignation')->primary(); $t->string('etudiant_id'); $t->string('chambre_id'); $t->string('statut');
            $t->timestamp('date_assignation')->nullable(); $t->timestamp('date_fin')->nullable(); $t->timestamps();
        });

        DB::table('users')->insert(['id_user' => 'resp', 'name' => 'Kouassi Responsable', 'telephone_principal' => '0700000000']);
        DB::table('type_cite')->insert([['id_type_cite' => 'tg', 'name' => 'Garçons'], ['id_type_cite' => 'tf', 'name' => 'Filles']]);
        DB::table('type_chambre')->insert(['id_type_chambre' => 'simple', 'name' => 'Simple']);
        DB::table('cite')->insert([
            ['id_cite' => 'cA', 'code_cite' => 'CA', 'name' => 'Cité A', 'type_cite_id' => 'tg', 'responsable_id' => 'resp', 'statut' => 'actif'],
            ['id_cite' => 'cB', 'code_cite' => 'CB', 'name' => 'Cité B', 'type_cite_id' => 'tf', 'responsable_id' => null, 'statut' => 'desactive'],
        ]);
        foreach (range(1, 11) as $i) {
            DB::table('batiment')->insert(['id_batiment' => "b{$i}", 'name' => sprintf('Bâtiment %02d', $i), 'cite_id' => 'cA', 'type_occupation_id' => 'tg']);
        }
        DB::table('aile_batiment')->insert(['code_aile' => 'a1', 'batiment_id' => 'b1']);
        // n3 : étage dont aucune chambre n'est encore configurée, il compte quand même dans les niveaux du bâtiment.
        DB::table('niveau_aile_batiment')->insert([
            ['niveau_aile_code' => 'n1', 'code_aile' => 'a1', 'niveau_numero' => 1],
            ['niveau_aile_code' => 'n2', 'code_aile' => 'a1', 'niveau_numero' => 2],
            ['niveau_aile_code' => 'n3', 'code_aile' => 'a1', 'niveau_numero' => 3],
        ]);
        DB::table('chambre')->insert([
            ['id_chambre' => 'r1', 'numero_chambre' => '101', 'type_chambre_id' => 'simple', 'type_occupation_id' => 'tg', 'batiment_id' => 'b1', 'niveau_aile_code' => 'n1', 'etat' => 'occupee', 'capacite_max' => 2],
            ['id_chambre' => 'r2', 'numero_chambre' => '102', 'type_chambre_id' => 'simple', 'type_occupation_id' => 'tg', 'batiment_id' => 'b1', 'niveau_aile_code' => 'n1', 'etat' => 'disponible', 'capacite_max' => 2],
            ['id_chambre' => 'r3', 'numero_chambre' => '201', 'type_chambre_id' => 'simple', 'type_occupation_id' => 'tg', 'batiment_id' => 'b1', 'niveau_aile_code' => 'n2', 'etat' => 'maintenance', 'capacite_max' => 1],
            // Chambre non configurée (sans type) : ignorée partout, comme dans l'ancienne vue.
            ['id_chambre' => 'r4', 'numero_chambre' => '202', 'type_chambre_id' => null, 'type_occupation_id' => 'tg', 'batiment_id' => 'b1', 'niveau_aile_code' => 'n2', 'etat' => 'disponible', 'capacite_max' => 1],
        ]);
        DB::table('etudiants')->insert(['id_etudiant' => 'e1', 'name' => 'Awa Koné', 'matricule' => 'MAT01']);
        DB::table('assignation_chambres')->insert([
            ['id_assignation' => 'a1', 'etudiant_id' => 'e1', 'chambre_id' => 'r1', 'statut' => 'confirmee', 'date_assignation' => now()->subMonth(), 'date_fin' => null],
            ['id_assignation' => 'a2', 'etudiant_id' => 'e1', 'chambre_id' => 'r2', 'statut' => 'annulee', 'date_assignation' => now()->subMonth(), 'date_fin' => null],
        ]);

        $this->actingAs(new User(['id_user' => 'actor', 'role_id' => 1, 'name' => 'Admin']), 'admin');
    }

    public function test_liste_des_cites_rendue_avec_inertia_et_agregats(): void
    {
        $page = $this->parcPage([]);

        $this->assertSame('Admin/Hebergement/ParcImmobilier/Index', $page['component']);
        $props = $page['props'];
        $this->assertSame('cite', $props['niveau']);
        $this->assertSame(['cites' => 2, 'batiments' => 11, 'chambres' => 3, 'disponibles' => 1, 'occupees' => 1, 'reservees' => 0, 'maintenance' => 1, 'places' => 5, 'occupants' => 1], $props['stats']);

        $cites = collect($props['items']['data'])->keyBy('id');
        $this->assertSame(['cA', 'cB'], $cites->keys()->all());
        $this->assertSame('Kouassi Responsable - 0700000000', $cites['cA']['responsable']);
        $this->assertSame('Kouassi Responsable', $cites['cA']['responsable_nom']);
        $this->assertNull($cites['cB']['responsable_nom']);
        $this->assertSame(11, $cites['cA']['batiments']);
        $this->assertSame(3, $cites['cA']['resume']['chambres']);
        $this->assertSame(5, $cites['cA']['resume']['places']);
        $this->assertSame(1, $cites['cA']['resume']['occupants']);
        $this->assertSame(['Garçons' => 1], $cites['cA']['resume']['categories']);
        // r1 : 1 occupant pour 2 places → chambre à moitié occupée.
        $this->assertSame(1, $cites['cA']['resume']['partielles']);
        $this->assertSame(0, $cites['cB']['resume']['partielles']);
        $this->assertSame(0, $cites['cB']['resume']['chambres']);
        // Détail de la cité : chaque bâtiment avec son occupation, dont la somme redonne celle de la cité.
        $this->assertCount(11, $cites['cA']['liste_batiments']);
        $this->assertSame(3, collect($cites['cA']['liste_batiments'])->sum('resume.chambres'));
        $this->assertSame(1, collect($cites['cA']['liste_batiments'])->sum('resume.occupants'));
        $this->assertSame([], $cites['cB']['liste_batiments']);
        $this->assertNotNull($cites['cA']['urls']['edit']);
        $this->assertNotNull($cites['cA']['urls']['status']);
        $this->assertSame([], $props['plan']);
    }

    public function test_detail_des_indicateurs_charge_seulement_a_la_demande(): void
    {
        // Chargement initial : le détail des KPI n'est pas calculé.
        $this->assertArrayNotHasKey('detailsIndicateurs', $this->parcPage([])['props']);

        $details = $this->parcPage([], ['detailsIndicateurs'])['props']['detailsIndicateurs'];

        $cites = collect($details['cites'])->keyBy('id');
        $this->assertSame(['cA', 'cB'], $cites->keys()->all());
        $this->assertSame(11, $cites['cA']['batiments']);
        $this->assertSame(3, $cites['cA']['resume']['chambres']);
        $this->assertSame(1, $cites['cA']['resume']['occupants']);
        $this->assertSame('desactive', $cites['cB']['statut']);
        $this->assertSame(0, $cites['cB']['resume']['chambres']);

        $this->assertCount(11, $details['batiments']);
        $b1 = collect($details['batiments'])->firstWhere('id', 'b1');
        $this->assertSame('Cité A', $b1['cite']);
        $this->assertSame(3, $b1['resume']['chambres']);
        $this->assertSame(0, collect($details['batiments'])->firstWhere('id', 'b2')['resume']['chambres']);

        // Chambre non configurée (r4) exclue.
        $this->assertSame([['name' => 'Simple', 'chambres' => 3, 'disponibles' => 1, 'places' => 5]], $details['typesChambre']);
        $this->assertSame(['Garçons' => 1], $details['categories']);
    }

    public function test_cites_filtrees_par_statut(): void
    {
        $props = $this->parcPage(['statut' => 'desactive'])['props'];

        $this->assertSame(['actif', 'desactive'], $props['statutsCite']);
        $this->assertSame('desactive', $props['filters']['statut']);
        $this->assertSame(['cB'], array_column($props['items']['data'], 'id'));


        // Un statut absent du parc est ignoré : toutes les cités sont listées.
        $inconnu = $this->parcPage(['statut' => 'nimporte'])['props'];
        $this->assertSame('', $inconnu['filters']['statut']);
        $this->assertCount(2, $inconnu['items']['data']);

        $this->assertStringContainsString('/cites/pdf', $props['urls']['exports']['pdf']);
        $this->assertStringContainsString('statut=desactive', $props['urls']['exports']['pdf']);
        $pdf = $this->get($props['urls']['exports']['pdf'])->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF-', $pdf->getContent());

        // Export Excel de la même liste filtrée : seule la cité désactivée.
        $this->assertStringContainsString('/cites/excel', $props['urls']['exports']['excel']);
        $this->assertSame([['Cité', 'Code', 'Type', 'Adresse', 'Responsable', 'Bâtiments', 'Statut'], ['Cité B', 'CB', 'Filles', '', '', '0', 'desactive']], $this->lignesExcel($props['urls']['exports']['excel']));
    }

    public function test_batiments_d_une_cite_pagines_par_dix(): void
    {
        $props = $this->parcPage(['cite' => 'cA'])['props'];

        $this->assertSame('batiment', $props['niveau']);
        $this->assertSame('Cité A', $props['contexte']['cite']['name']);
        $this->assertSame(3, $props['contexte']['cite']['resume']['chambres']);
        $this->assertCount(10, $props['items']['data']);
        $this->assertSame(11, $props['items']['total']);
        $b1 = $props['items']['data'][0];
        $this->assertSame('b1', $b1['id']);
        $this->assertSame(3, $b1['niveaux']);
        $this->assertSame(['chambres' => 3, 'disponibles' => 1, 'occupees' => 1, 'reservees' => 0, 'maintenance' => 1], array_intersect_key($b1['resume'], array_flip(['chambres', 'disponibles', 'occupees', 'reservees', 'maintenance'])));

        $recherche = $this->parcPage(['cite' => 'cA', 'q' => '11'])['props'];
        $this->assertSame(['b11'], array_column($recherche['items']['data'], 'id'));
    }

    public function test_pdf_des_batiments_de_la_cite_selectionnee(): void
    {
        $props = $this->parcPage(['cite' => 'cA', 'statut' => 'actif'])['props'];
        $url = $props['urls']['exports']['pdf'];

        $this->assertStringContainsString('/cites/cA/batiments/pdf', $url);
        $this->assertStringContainsString('statut=actif', $url);
        $pdf = $this->get($url)->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF-', $pdf->getContent());

        $excel = $props['urls']['exports']['excel'];
        $this->assertStringContainsString('/cites/cA/batiments/excel', $excel);
        $lignes = $this->lignesExcel($excel);
        $this->assertCount(12, $lignes);
        $this->assertSame(['Bâtiment 01', '', 'Garçons', '', '3', '3', '20 % (1/5 places)', 'Actif'], $lignes[1]);
    }

    public function test_batiments_filtres_par_statut(): void
    {
        DB::table('batiment')->where('id_batiment', 'b3')->update(['statut' => 'desactive']);

        $props = $this->parcPage(['cite' => 'cA', 'statut' => 'desactive'])['props'];

        $this->assertSame(['actif', 'desactive'], $props['statutsBatiment']);
        $this->assertSame('desactive', $props['filters']['statut']);
        $this->assertSame(['b3'], array_column($props['items']['data'], 'id'));

        // Un statut absent des bâtiments de la cité est ignoré.
        $inconnu = $this->parcPage(['cite' => 'cA', 'statut' => 'nimporte'])['props'];
        $this->assertSame('', $inconnu['filters']['statut']);
        $this->assertSame(11, $inconnu['items']['total']);
    }

    public function test_pdf_des_chambres_du_batiment_selectionne(): void
    {
        $props = $this->parcPage(['batiment' => 'b1', 'etat' => 'disponible'])['props'];
        $url = $props['urls']['exports']['pdf'];

        $this->assertStringContainsString('/batiments/b1/chambres/pdf', $url);
        $this->assertStringContainsString('etat=disponible', $url);
        $pdf = $this->get($url)->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF-', $pdf->getContent());

        $excel = $props['urls']['exports']['excel'];
        $this->assertStringContainsString('/batiments/b1/chambres/excel', $excel);
        $this->assertSame(['102'], array_column(array_slice($this->lignesExcel($excel), 1), 0));
    }

    public function test_chambres_d_un_batiment_avec_plan_et_filtre_etat(): void
    {
        $props = $this->parcPage(['batiment' => 'b1'])['props'];

        $this->assertSame('chambre', $props['niveau']);
        // La cité est retrouvée depuis le bâtiment pour le fil de navigation.
        $this->assertSame('cA', $props['contexte']['cite']['id']);
        $this->assertSame(['101', '102', '201'], array_column($props['plan'], 'name'));
        $r1 = collect($props['plan'])->firstWhere('id', 'r1');
        $this->assertSame(1, $r1['niveau']);
        $this->assertSame([['nom' => 'Awa Koné', 'matricule' => 'MAT01']], $r1['etudiants']);
        $this->assertNull($r1['urls']['edit']);
        $this->assertNotNull($props['urls']['updateChambre']);
        $this->assertSame([['id' => 'simple', 'name' => 'Simple']], $props['typesChambre']);

        $filtre = $this->parcPage(['batiment' => 'b1', 'etat' => 'disponible'])['props'];
        $this->assertSame(['r2'], array_column($filtre['items']['data'], 'id'));
        $this->assertCount(3, $filtre['plan']);

        // Un état inconnu est ignoré.
        $this->assertSame('', $this->parcPage(['batiment' => 'b1', 'etat' => 'nimporte'])['props']['filters']['etat']);
    }

    public function test_carte_du_parc_avec_positions_et_occupation(): void
    {
        DB::table('cite')->where('id_cite', 'cA')->update(['latitude' => 8.04, 'longitude' => -2.8, 'wifi_gratuit' => true]);
        DB::table('batiment')->where('id_batiment', 'b1')->update(['latitude' => 8.041, 'longitude' => -2.801]);
        DB::table('batiment')->where('id_batiment', 'b2')->update(['is_valid' => false]);
        DB::table('campus')->insert([
            ['id_campus' => 'k1', 'name' => 'Campus Bondoukou', 'latitude' => 8.05, 'longitude' => -2.79],
            ['id_campus' => 'k2', 'name' => 'Campus sans position', 'latitude' => null, 'longitude' => null],
        ]);

        $request = Request::create('/admin/map', 'GET');
        $request->headers->set('X-Inertia', 'true');
        $request->setUserResolver(fn ($guard = null) => auth('admin')->user());
        $this->app->instance('request', $request);
        $page = app()->call([app(MapController::class), 'index'], ['request' => $request])->toResponse($request)->getData(true);

        $this->assertSame('Admin/Hebergement/Carte/Index', $page['component']);
        $props = $page['props'];
        $cites = collect($props['cites'])->keyBy('id');
        $this->assertSame(['lat' => 8.04, 'lng' => -2.8], $cites['cA']['position']);
        $this->assertNull($cites['cB']['position']);
        $this->assertSame('Kouassi Responsable', $cites['cA']['responsable']);
        $this->assertSame(['Wi-Fi gratuit'], $cites['cA']['services']);
        // Bâtiment invalide exclu : 10 bâtiments valides sur 11.
        $this->assertSame(10, $cites['cA']['batiments']);
        $this->assertSame(['chambres' => 3, 'disponibles' => 1, 'places' => 5, 'occupants' => 1], $cites['cA']['resume']);
        $this->assertCount(10, $props['batiments']);
        $this->assertSame(['lat' => 8.041, 'lng' => -2.801], collect($props['batiments'])->firstWhere('id', 'b1')['position']);
        $this->assertNotNull($cites['cA']['urls']['parc']);
        $this->assertSame(['k1'], array_column($props['campus'], 'id'));
    }

    public function test_desactivation_d_une_cite_utilise_les_valeurs_de_l_enum_statut(): void
    {
        // `cite.statut` est un enum MySQL (ouvert, ferme, en_renovation, en_construction) : « desactive » y est refusé.
        DB::table('cite')->where('id_cite', 'cB')->update(['statut' => 'ouvert']);
        DB::table('batiment')->insert(['id_batiment' => 'bB', 'name' => 'Bâtiment B', 'cite_id' => 'cB']);

        $reponse = $this->basculerStatut('cite', 'cB');
        $this->assertTrue($reponse['success']);
        $this->assertSame('ferme', $reponse['status']);
        $this->assertSame('ferme', DB::table('cite')->where('id_cite', 'cB')->value('statut'));
        $this->assertSame('desactive', DB::table('batiment')->where('id_batiment', 'bB')->value('statut'));

        $reponse = $this->basculerStatut('cite', 'cB');
        $this->assertSame('ouvert', $reponse['status']);
        $this->assertSame('ouvert', DB::table('cite')->where('id_cite', 'cB')->value('statut'));
    }

    public function test_cite_occupee_ne_peut_pas_etre_desactivee(): void
    {
        $reponse = $this->basculerStatut('cite', 'cA', 422);

        $this->assertFalse($reponse['success']);
        $this->assertStringContainsString('mise en sortie', $reponse['message']);
        $this->assertSame('actif', DB::table('cite')->where('id_cite', 'cA')->value('statut'));
    }

    public function test_suppression_cite_occupee_demande_la_mise_en_sortie(): void
    {
        app(ParcImmobilierController::class)->destroy('cite', 'cA');

        $this->assertStringContainsString('mise en sortie', session('error'));
        $this->assertNotNull(\App\Models\Cite::find('cA'));
    }

    public function test_batiment_occupe_ne_peut_pas_etre_desactive_ni_supprime(): void
    {
        $response = $this->basculerStatut('batiment', 'b1', 422);
        $this->assertStringContainsString('mise en sortie', $response['message']);

        app(ParcImmobilierController::class)->destroy('batiment', 'b1');
        $this->assertStringContainsString('mise en sortie', session('error'));
        $this->assertSame('actif', DB::table('batiment')->where('id_batiment', 'b1')->value('statut'));
    }

    public function test_chambre_occupee_ne_peut_pas_etre_desactivee_ni_supprimee(): void
    {
        $response = $this->basculerStatut('chambre', 'r1', 422);
        $this->assertStringContainsString('mise en sortie', $response['message']);

        app(ParcImmobilierController::class)->destroy('chambre', 'r1');
        $this->assertStringContainsString('mise en sortie', session('error'));
        $this->assertNotNull(\App\Models\Chambre::find('r1'));
    }

    public function test_suppression_des_chambres_cochees_garde_les_occupees_et_les_autres_batiments(): void
    {
        DB::table('chambre')->insert(['id_chambre' => 'autre', 'numero_chambre' => '900', 'batiment_id' => 'b2']);
        $this->assertStringEndsWith('/batiments/b1/chambres', $this->parcPage(['batiment' => 'b1'])['props']['urls']['destroySelection']);
        $this->assertNull($this->parcPage([])['props']['urls']['destroySelection']);

        $this->supprimerChambres(['r1', 'r2', 'r3', 'autre']);

        $this->assertSame('2 chambres supprimées.', session('success'));
        $this->assertStringContainsString('occupées ou réservées : 101.', session('error'));
        $this->assertEqualsCanonicalizing(['r1', 'r4', 'autre'], \App\Models\Chambre::pluck('id_chambre')->all());
    }

    public function test_suppression_des_batiments_coches_garde_ceux_qui_ont_des_chambres(): void
    {
        // b2 : une seule chambre, non configurée ; elle bloque quand même la suppression.
        DB::table('chambre')->insert(['id_chambre' => 'nc', 'numero_chambre' => '900', 'batiment_id' => 'b2']);
        DB::table('batiment')->insert(['id_batiment' => 'ailleurs', 'name' => 'Ailleurs', 'cite_id' => 'cB']);
        $props = $this->parcPage(['cite' => 'cA'])['props'];
        $this->assertStringEndsWith('/cites/cA/batiments', $props['urls']['destroySelection']);
        $supprimables = array_column($props['items']['data'], 'supprimable', 'id');
        $this->assertSame([false, false, true], [$supprimables['b1'], $supprimables['b2'], $supprimables['b3']]);

        $request = Request::create('/admin/gestion-hebergement/parc-immobilier/cites/cA/batiments', 'DELETE', ['batiments' => ['b1', 'b2', 'b3', 'b4', 'ailleurs']]);
        app(ParcImmobilierController::class)->destroyBatiments($request, \App\Models\Cite::findOrFail('cA'));

        $this->assertSame('2 bâtiments supprimés.', session('success'));
        $this->assertStringContainsString('encore des chambres : Bâtiment 01, Bâtiment 02.', session('error'));
        $restants = \App\Models\Batiment::pluck('id_batiment');
        $this->assertCount(10, $restants);
        $this->assertTrue($restants->contains('ailleurs'));
        $this->assertFalse($restants->contains('b3'));
    }

    public function test_suppression_groupee_sans_chambre_cochee_refusee(): void
    {
        $this->expectException(\Illuminate\Validation\ValidationException::class);
        $this->supprimerChambres([]);
    }

    private function supprimerChambres(array $ids): void
    {
        $request = Request::create('/admin/gestion-hebergement/parc-immobilier/batiments/b1/chambres', 'DELETE', ['chambres' => $ids]);
        app(ParcImmobilierController::class)->destroyChambres($request, \App\Models\Batiment::findOrFail('b1'));
    }

    public function test_le_parc_n_a_plus_d_onglet_des_equipements_affectes(): void
    {
        // Le matériel affecté au parc est un onglet de « Gestion de stocks ».
        $props = $this->parcPage(['onglet' => 'equipements', 'cite' => 'cA'])['props'];

        $this->assertArrayNotHasKey('onglet', $props);
        $this->assertArrayNotHasKey('equipementsAffectes', $props);
        $this->assertArrayNotHasKey('onglets', $props['urls']);
        $this->assertSame('batiment', $props['niveau']);
    }
    /** Lignes du classeur téléchargé : en-têtes puis valeurs, dans l'ordre des colonnes. */
    private function lignesExcel(string $url): array
    {
        $reponse = $this->get($url)->assertOk();
        $this->assertStringEndsWith('.xlsx', (string) $reponse->headers->get('Content-Disposition'));
        $lignes = \App\Support\SimpleXlsx::read(new \Illuminate\Http\UploadedFile($reponse->baseResponse->getFile()->getPathname(), 'liste.xlsx', null, null, true));

        return array_merge([array_keys($lignes[0] ?? [])], array_map('array_values', $lignes));
    }

    private function basculerStatut(string $type, string $code, int $statutHttp = 200): array
    {
        $request = Request::create("/admin/gestion-hebergement/parc-immobilier/toggle-status/{$type}/{$code}", 'POST');
        $request->headers->set('Accept', 'application/json');
        $this->app->instance('request', $request);

        $response = app(ParcImmobilierController::class)->toggleStatus($type, $code);
        $this->assertSame($statutHttp, $response->getStatusCode(), json_encode($response->getData(true)));

        return $response->getData(true);
    }

    private function parcPage(array $query, array $partiel = []): array
    {
        $request = Request::create('/admin/gestion-hebergement/parc-immobilier', 'GET', $query);
        $request->headers->set('X-Inertia', 'true');
        if ($partiel !== []) {
            // Rechargement partiel Inertia (`router.reload({ only: [...] })`).
            $request->headers->set('X-Inertia-Partial-Component', 'Admin/Hebergement/ParcImmobilier/Index');
            $request->headers->set('X-Inertia-Partial-Data', implode(',', $partiel));
        }
        $request->setUserResolver(fn ($guard = null) => auth('admin')->user());
        $this->app->instance('request', $request);

        return app()->call([app(ParcImmobilierController::class), 'index'], ['request' => $request])->toResponse($request)->getData(true);
    }
}
