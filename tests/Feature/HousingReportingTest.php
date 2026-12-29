<?php

namespace Tests\Feature;

use App\Services\HousingReportingService;
use App\Services\ParkReportingService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class HousingReportingTest extends TestCase
{
    /** Classement de recevabilité simulé (il dépend des critères de campagne) : étudiants de la liste « irrecevables ». */
    private array $irrecevables = [];

    /** Population passée au classement, par campagne demandée. */
    private array $populations = [];

    /** Population rendue par le dépôt simulé (étudiant => sa dernière demande) ; à défaut, trois étudiants fictifs. */
    private ?array $populationTest = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->mock(\App\Repositories\EtudiantRepository::class, function ($mock) {
            $mock->shouldReceive('getPopulationDemandes')->andReturnUsing(function (?string $campagne = null) {
                $this->populations[] = $campagne;
                if ($this->populationTest !== null) {
                    return new \Illuminate\Database\Eloquent\Collection(collect($this->populationTest)->map(fn ($demande, $id) => (new \App\Models\Etudiant(['id_etudiant' => $id]))
                        ->setRelation('derniereDemande', \App\Models\DemandeEtudiant::find($demande)))->values()->all());
                }

                return new \Illuminate\Database\Eloquent\Collection(collect(['e1' => 'c1', 'e2' => 'c1', 'e3' => 'c2'])->map(function ($campagneId, $id) {
                    $etudiant = new \App\Models\Etudiant(['id_etudiant' => $id]);

                    return $etudiant->setRelation('derniereDemande', new \App\Models\DemandeEtudiant(['campagne_id' => $campagneId]));
                })->values()->all());
            });
        });
        $this->mock(\App\Http\Services\Eligibilite\RecevabiliteDemandes::class, function ($mock) {
            $mock->shouldReceive('classer')->andReturnUsing(fn ($population) => ['rejetees' => collect($population)
                ->map(fn ($etudiant) => (string) $etudiant->getKey())->intersect($this->irrecevables)->values()->all()]);
        });
        $this->actingAs(new \App\Models\User(['role_id' => 1]), 'admin');
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');
        $this->travelTo(now()->setDate(2026, 9, 25)->startOfDay());
        Schema::create('cite', function (Blueprint $t) {
            $t->string('id_cite'); $t->string('name'); $t->string('statut')->default('actif');
            $t->string('type_cite_id')->default('mixte'); $t->softDeletes();
        });
        Schema::create('batiment', function (Blueprint $t) {
            $t->string('id_batiment'); $t->string('cite_id'); $t->string('name');
            $t->string('statut')->default('actif'); $t->string('type_occupation_id')->default('mixte'); $t->softDeletes();
        });
        Schema::create('chambre', function (Blueprint $t) {
            $t->string('id_chambre'); $t->string('cite_id'); $t->string('numero_chambre')->nullable(); $t->string('type_chambre_id')->nullable();
            $t->integer('capacite_max'); $t->string('etat'); $t->string('statut')->default('actif');
            $t->string('batiment_id')->default('b1'); $t->string('type_occupation_id')->default('mixte');
            $t->boolean('pmr')->default(false); $t->softDeletes();
        });
        Schema::create('assignation_chambres', function (Blueprint $t) {
            $t->string('id_assignation'); $t->string('chambre_id'); $t->string('etudiant_id'); $t->string('statut');
            $t->dateTime('date_assignation'); $t->dateTime('date_fin')->nullable(); $t->string('campagne_id')->nullable();
        });
        Schema::create('type_cite', function (Blueprint $t) {
            $t->string('id_type_cite'); $t->string('name');
        });
        Schema::create('type_chambre', function (Blueprint $t) {
            $t->string('id_type_chambre'); $t->string('name');
        });
        Schema::create('etudiants', function (Blueprint $t) {
            $t->string('id_etudiant'); $t->unsignedBigInteger('genre_id')->nullable(); $t->softDeletes();
        });
        Schema::create('genre', function (Blueprint $t) {
            $t->id(); $t->string('name');
        });
        DB::table('type_cite')->insert(['id_type_cite' => 'mixte', 'name' => 'Mixte']);
        DB::table('type_chambre')->insert(['id_type_chambre' => 't', 'name' => 'Double']);
        DB::table('cite')->insert([['id_cite' => 'A', 'name' => 'Cité A'], ['id_cite' => 'B', 'name' => 'Cité B']]);
        DB::table('batiment')->insert(['id_batiment' => 'b1', 'cite_id' => 'A', 'name' => 'Bâtiment A']);
        DB::table('chambre')->insert([
            ['id_chambre' => 'r1', 'cite_id' => 'A', 'numero_chambre' => '101', 'type_chambre_id' => 't', 'capacite_max' => 4, 'etat' => 'disponible'],
            ['id_chambre' => 'r2', 'cite_id' => 'A', 'numero_chambre' => '102', 'type_chambre_id' => 't', 'capacite_max' => 2, 'etat' => 'maintenance'],
            ['id_chambre' => 'r3', 'cite_id' => 'B', 'numero_chambre' => '201', 'type_chambre_id' => 't', 'capacite_max' => 20, 'etat' => 'disponible'],
            // Chambre non configurée (sans numéro ni type) : absente de la page Parc immobilier, donc du reporting.
            ['id_chambre' => 'r4', 'cite_id' => 'A', 'numero_chambre' => null, 'type_chambre_id' => null, 'capacite_max' => 8, 'etat' => 'disponible'],
        ]);
    }

    private function report(string $module): array
    {
        return (new HousingReportingService)->reports($module, now()->startOfMonth(), now()->endOfDay(), 'A')[$module]['sections'];
    }

    public function test_only_the_selected_module_is_loaded(): void
    {
        $reports = (new HousingReportingService)->reports('parc-immobilier', now()->startOfMonth(), now()->endOfDay(), 'A');

        $this->assertSame(['parc-immobilier'], array_keys($reports));
        $this->assertFalse($reports['parc-immobilier']['sections'][0]['unavailable']);
    }

    public function test_tables_declare_their_chart_kind_for_the_react_page(): void
    {
        $tables = $this->report('parc-immobilier')[0]['tables'];

        $this->assertSame(['breakdown', 'comparison', 'comparison', 'breakdown'], array_column($tables, 'kind'));
        $this->assertFileExists(resource_path('js/pages/Admin/Hebergement/Reporting/Index.tsx'));
    }

    public function test_rooms_are_broken_down_by_admitted_gender(): void
    {
        DB::table('type_cite')->insert([['id_type_cite' => 'h', 'name' => 'Garçons'], ['id_type_cite' => 'x', 'name' => 'Inconnu']]);
        DB::table('chambre')->where('id_chambre', 'r1')->update(['type_occupation_id' => 'h']);
        $table = collect($this->report('parc-immobilier')[0]['tables'])->firstWhere('title', 'Chambres par genre');

        $this->assertSame([['Hommes', 1], ['Femmes', 0], ['Mixte', 1]], $table['rows']);

        // « À vérifier » n'apparaît que s'il y a une chambre au paramétrage incomplet ou incohérent.
        DB::table('chambre')->where('id_chambre', 'r2')->update(['type_occupation_id' => 'x']);
        $table = collect($this->report('parc-immobilier')[0]['tables'])->firstWhere('title', 'Chambres par genre');
        $this->assertSame([['Hommes', 1], ['Femmes', 0], ['Mixte', 0], ['À vérifier', 1]], $table['rows']);
    }

    private function assignment(string $id, string $status = 'confirmee', string $date = '2026-09-01', string $room = 'r1'): void
    {
        DB::table('assignation_chambres')->insert(['id_assignation' => $id, 'chambre_id' => $room, 'etudiant_id' => $id, 'statut' => $status, 'date_assignation' => $date]);
    }

    public function test_capacity_excludes_reserved_and_unusable_places_without_counting_other_cities(): void
    {
        $this->assignment('resident');
        $this->assignment('reservation', 'en_attente');
        $this->assignment('future', 'confirmee', '2026-10-01');
        $this->assignment('cancelled', 'annulee');
        $this->assignment('other', 'confirmee', '2026-09-01', 'r3');
        $metrics = $this->report('parc-immobilier')[0]['metrics'];
        $this->assertSame(6, $metrics['Capacité totale']);
        $this->assertSame(1, $metrics['Places occupées']);
        $this->assertSame(2, $metrics['Places réservées']);
        $this->assertSame(1, $metrics['Places libres utilisables']);
    }

    public function test_available_places_follow_the_gender_of_existing_occupants(): void
    {
        DB::table('genre')->insert(['id' => 1, 'name' => 'Femmes']);
        DB::table('etudiants')->insert(['id_etudiant' => 'resident', 'genre_id' => 1]);
        DB::table('chambre')->where('id_chambre', 'r1')->update(['pmr' => true]);
        $this->assignment('resident');

        $this->assertSame(3, $this->report('parc-immobilier')[0]['metrics']['Places libres utilisables']);
        $this->assertSame(['Double · PMR', 1, 3], array_values(array_intersect_key($this->ligne('r1'), array_flip(['type', 'occupants', 'libres']))));
    }

    /** Ligne d'une chambre dans la liste de l'onglet « Chambres » (sans filtre). */
    private function ligne(string $chambre): array
    {
        return collect($this->chambres())->firstWhere('id', $chambre);
    }

    private function chambres(array $filtres = []): array
    {
        $service = app(ParkReportingService::class);
        $user = auth('admin')->user();

        return $service->lignesChambres($service->requeteChambres($user, $service->filtresChambres($filtres))->get(), $user);
    }

    public function test_rooms_tab_replaces_availability_and_out_of_order_tabs(): void
    {
        $tabs = array_column($this->report('parc-immobilier'), 'tab');

        $this->assertContains('chambres', $tabs);
        $this->assertEmpty(array_intersect(['availability', 'maintenance', 'hors_service'], $tabs));
    }

    public function test_rooms_list_shows_every_configured_room_with_its_state(): void
    {
        $this->assignment('resident');
        $this->assignment('reservation', 'en_attente');

        $lignes = $this->chambres();

        // Les deux cités, rangées par cité puis numéro ; la chambre non configurée est absente.
        $this->assertSame(['r1', 'r2', 'r3'], array_column($lignes, 'id'));
        $this->assertSame(['Cité A', 'Bâtiment A', '101', 'Mixte', 4, 1, 2, 'Disponible'], [
            $lignes[0]['cite'], $lignes[0]['batiment'], $lignes[0]['numero'], $lignes[0]['genre'],
            $lignes[0]['capacite'], $lignes[0]['occupants'], $lignes[0]['libres'], $lignes[0]['etat_label'],
        ]);
        // Chambre en maintenance : pas de places libres annoncées.
        $this->assertNull($lignes[1]['libres']);
        $this->assertSame('En maintenance', $lignes[1]['etat_label']);
    }

    public function test_rooms_list_filters_ignore_unknown_values(): void
    {
        $this->assertSame(['r2'], array_column($this->chambres(['etat' => 'maintenance']), 'id'));
        $this->assertSame(['r3'], array_column($this->chambres(['residence' => 'B']), 'id'));
        $this->assertSame(['r2'], array_column($this->chambres(['recherche' => '102']), 'id'));
        $this->assertSame([], array_column($this->chambres(['type' => 'inconnu']), 'id'));
        // État inconnu ou recherche « % » : pas d'effet de filtre ni de joker SQL.
        $this->assertCount(3, $this->chambres(['etat' => 'n_importe_quoi']));
        $this->assertSame([], $this->chambres(['recherche' => '%']));
    }

    public function test_rooms_list_filters_by_pmr_and_admitted_gender(): void
    {
        DB::table('type_cite')->insert([
            ['id_type_cite' => 'h', 'name' => 'Uniquement Homme'],
            ['id_type_cite' => 'f', 'name' => 'Uniquement Femme'],
        ]);
        DB::table('batiment')->insert(['id_batiment' => 'b2', 'cite_id' => 'B', 'name' => 'Bâtiment B']);
        DB::table('chambre')->where('id_chambre', 'r1')->update(['pmr' => true]);
        // r1 : pour hommes (chambre) ; r2 : conflit (chambre pour femmes dans un bâtiment pour hommes)…
        DB::table('chambre')->where('id_chambre', 'r1')->update(['type_occupation_id' => 'h']);
        DB::table('chambre')->where('id_chambre', 'r2')->update(['type_occupation_id' => 'f', 'batiment_id' => 'b2']);
        DB::table('batiment')->where('id_batiment', 'b2')->update(['type_occupation_id' => 'h']);
        // … r3 : pour femmes par sa cité ; r5 : type d'occupation inconnu du référentiel.
        DB::table('cite')->where('id_cite', 'B')->update(['type_cite_id' => 'f']);
        DB::table('chambre')->insert(['id_chambre' => 'r5', 'cite_id' => 'A', 'numero_chambre' => '103', 'type_chambre_id' => 't', 'capacite_max' => 1, 'etat' => 'disponible', 'type_occupation_id' => 'inconnu']);

        $this->assertSame(['r1'], array_column($this->chambres(['pmr' => 'oui']), 'id'));
        $this->assertSame(['r5', 'r2', 'r3'], array_column($this->chambres(['pmr' => 'non']), 'id'));
        $this->assertSame(['r1'], array_column($this->chambres(['genre' => 'hommes']), 'id'));
        $this->assertSame(['r3'], array_column($this->chambres(['genre' => 'femmes']), 'id'));
        $this->assertSame([], array_column($this->chambres(['genre' => 'mixte']), 'id'));
        $this->assertSame(['r5', 'r2'], array_column($this->chambres(['genre' => 'a_verifier']), 'id'));
        // Le filtre suit la colonne « Genre admis » ; une valeur inconnue est ignorée.
        $this->assertSame(['À vérifier', 'À vérifier'], array_column($this->chambres(['genre' => 'a_verifier']), 'genre'));
        $this->assertCount(4, $this->chambres(['genre' => 'autre', 'pmr' => 'peut-etre']));

        DB::table('chambre')->where('id_chambre', 'r5')->update(['type_occupation_id' => 'mixte']);
        $this->assertSame(['r5'], array_column($this->chambres(['genre' => 'mixte']), 'id'));
    }

    public function test_room_filters_cascade_from_city_to_building_and_present_values(): void
    {
        $service = app(ParkReportingService::class);
        $user = auth('admin')->user();
        $ids = fn (array $options, string $liste) => array_column($options[$liste]->all(), 'id');

        // Deux cités et aucune choisie : pas de choix de bâtiment (un bâtiment passé dans l'URL est abandonné).
        ['filtres' => $filtres, 'options' => $options] = $service->filtresEtOptions($user, ['batiment' => 'b1']);
        $this->assertSame(['A', 'B'], $ids($options, 'cites'));
        $this->assertSame([], $ids($options, 'batiments'));
        $this->assertSame('', $filtres['batiment']);
        // Seules les valeurs présentes sont proposées : toutes les chambres sont mixtes et non PMR.
        $this->assertSame(['disponible', 'maintenance'], $ids($options, 'etats'));
        $this->assertSame(['mixte'], $ids($options, 'genres'));
        $this->assertSame(['non'], $ids($options, 'pmr'));

        // Cité A choisie : ses bâtiments ; un état absent de la cité B est abandonné quand on passe à B.
        ['options' => $options] = $service->filtresEtOptions($user, ['residence' => 'A']);
        $this->assertSame(['b1'], $ids($options, 'batiments'));
        ['filtres' => $filtres, 'options' => $options] = $service->filtresEtOptions($user, ['residence' => 'B', 'etat' => 'maintenance', 'genre' => 'mixte']);
        $this->assertSame(['disponible'], $ids($options, 'etats'));
        $this->assertSame(['', 'mixte'], [$filtres['etat'], $filtres['genre']]);
        // Cité inconnue ou inaccessible : ignorée.
        $this->assertSame('', $service->filtresEtOptions($user, ['residence' => 'Z'])['filtres']['residence']);
    }

    public function test_rooms_tab_reloads_only_the_list_and_links_exports_with_the_same_filters(): void
    {
        $request = \Illuminate\Http\Request::create('/admin/gestion-hebergement/reporting/parc-immobilier', 'GET', ['etat' => 'disponible', 'onglet' => 'chambres']);
        $request->headers->set('X-Inertia', 'true');
        // Rechargement partiel (`router.get(..., { only: ['chambres'] })`) : le rapport n'est pas recalculé.
        $request->headers->set('X-Inertia-Partial-Component', 'Admin/Hebergement/Reporting/Index');
        $request->headers->set('X-Inertia-Partial-Data', 'chambres');
        $request->setUserResolver(fn ($guard = null) => auth('admin')->user());
        $this->app->instance('request', $request);

        $props = app()->call([app(\App\Http\Controllers\admin\immobilier\ReportingHebergementController::class), 'index'], ['request' => $request, 'module' => 'parc-immobilier'])->getData(true)['props'];

        $this->assertArrayNotHasKey('reports', $props);
        $this->assertSame(['r1', 'r3'], array_column($props['chambres']['liste']['data'], 'id'));
        $this->assertStringContainsString('onglet=chambres', $props['chambres']['liste']['first_page_url']);
        $this->assertStringContainsString('/reporting/parc-immobilier/chambres/pdf?etat=disponible', $props['chambres']['exports']['pdf']);

        $pdf = $this->get($props['chambres']['exports']['pdf'])->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF-', $pdf->getContent());
        $excel = $this->get($props['chambres']['exports']['excel'])->assertOk();
        $this->assertStringEndsWith('.xlsx', (string) $excel->headers->get('Content-Disposition'));
        $lignes = \App\Support\SimpleXlsx::read(new \Illuminate\Http\UploadedFile($excel->baseResponse->getFile()->getPathname(), 'chambres.xlsx', null, null, true));
        $this->assertSame(['101', '201'], array_column($lignes, 'Chambre'));
    }

    public function test_rooms_export_has_one_row_per_filtered_room(): void
    {
        $service = app(ParkReportingService::class);
        $export = $service->exportChambres(auth('admin')->user(), $service->filtresChambres(['residence' => 'A']));

        $this->assertSame(['Cité', 'Bâtiment', 'Chambre', 'Type', 'Genre admis', 'Nombre de lits', 'Occupants', 'Places libres', 'État'], $export['entetes']);
        $this->assertSame([
            ['Cité A', 'Bâtiment A', '101', 'Double', 'Mixte', 4, 0, 4, 'Disponible'],
            ['Cité A', 'Bâtiment A', '102', 'Double', 'Mixte', 2, 0, '—', 'En maintenance'],
        ], $export['lignes']);
    }

    public function test_park_rooms_show_open_work_orders_without_equipment_or_preventive_tabs(): void
    {
        Schema::create('ordres_travail', function (Blueprint $table) {
            $table->string('etudiant_id')->nullable(); $table->string('id_ordres_travail'); $table->string('numero_ot'); $table->string('cite_id');
            $table->string('batiment_id')->nullable(); $table->string('chambre_id')->nullable();
            $table->string('type_intervention'); $table->string('statut'); $table->string('titre');
            $table->string('cause')->nullable(); $table->date('date_echeance')->nullable();
            $table->dateTime('date_debut_intervention')->nullable(); $table->dateTime('date_resolution')->nullable();
            $table->string('categorie')->nullable(); $table->string('equipement_id')->nullable();
            $table->decimal('cout_reel')->nullable(); $table->timestamps(); $table->softDeletes();
        });

        $order = [
            'etudiant_id' => 'e1', 'cite_id' => 'A', 'batiment_id' => 'b1', 'chambre_id' => 'r2', 'statut' => 'en_cours',
            'titre' => 'Réparation', 'type_intervention' => 'corrective', 'created_at' => '2026-09-20',
            'cause' => 'Fuite', 'date_echeance' => null, 'deleted_at' => null,
            'date_resolution' => null, 'categorie' => 'plomberie',
        ];
        DB::table('ordres_travail')->insert([
            ['id_ordres_travail' => 'a', 'numero_ot' => 'OT-1'] + $order,
            ['id_ordres_travail' => 'b', 'numero_ot' => 'OT-2', 'type_intervention' => 'preventive', 'date_echeance' => '2026-10-01'] + $order,
            ['id_ordres_travail' => 'c', 'numero_ot' => 'OT-3', 'type_intervention' => 'preventive', 'date_echeance' => '2026-10-02', 'deleted_at' => now()] + $order,
            ['id_ordres_travail' => 'd', 'numero_ot' => 'OT-4', 'statut' => 'termine', 'date_resolution' => '2026-09-22'] + $order,
        ]);

        $tabs = array_column($this->report('parc-immobilier'), 'tab');

        // OT correctif ouvert d'une chambre en maintenance : dans sa ligne de la liste des chambres.
        $this->assertSame('OT-1 · Fuite · depuis 5 j', $this->ligne('r2')['intervention']);
        $this->assertNull($this->ligne('r1')['intervention']);
        // L'intervention s'affiche à l'écran, pas dans les exports.
        $service = app(ParkReportingService::class);
        $export = $service->exportChambres(auth('admin')->user(), $service->filtresChambres([]));
        $this->assertNotContains('Intervention en cours', $export['entetes']);
        $this->assertCount(9, $export['lignes'][0]);
        // Onglets « État des équipements » et « Contrôles préventifs » retirés du parc à la demande du CROU.
        $this->assertSame(['overview', 'chambres'], $tabs);

        $maintenance = collect($this->report('vie-cite'))->firstWhere('tab', 'maintenance')['metrics'];
        $this->assertSame(3, $maintenance['Interventions']);
        $this->assertSame(3, $maintenance['Demandes de maintenance']);
        $this->assertSame(1, $maintenance['Étudiants demandeurs']);
        $this->assertSame(2, $maintenance['Demandes de maintenance ouvertes']);
        $this->assertSame(1, $maintenance['Demandes de maintenance résolues']);
        $this->assertSame(33.3, $maintenance['Taux d’OT résolus (%)']);
        $this->assertSame(2.0, $maintenance['Délai moyen de résolution (j)']);
    }

    public function test_park_counts_only_configured_rooms_like_the_park_page(): void
    {
        $this->assignment('ghost', 'confirmee', '2026-09-01', 'r4');
        $metrics = $this->report('parc-immobilier')[0]['metrics'];

        $this->assertSame(1, $metrics['Cités']);
        $this->assertSame(2, $metrics['Chambres']);
        $this->assertSame(6, $metrics['Capacité totale']);
        $this->assertSame(0, $metrics['Places occupées']);
    }

    public function test_park_counts_rooms_for_every_state(): void
    {
        $metrics = $this->report('parc-immobilier')[0]['metrics'];

        $expected = ['Chambres disponibles' => 1, 'Chambres occupées' => 0, 'Chambres réservées' => 0,
            'Chambres en maintenance' => 1, 'Chambres hors service' => 0, 'Chambres fermées' => 0];
        foreach ($expected as $label => $count) {
            $this->assertSame($count, $metrics[$label], $label);
            $this->assertSame($count * 50.0, $metrics[$label.' (%)'], $label);
        }
    }

    public function test_stock_reporting_neither_writes_nor_double_counts_initial_stock(): void
    {
        Schema::create('equipement', function (Blueprint $t) {
            $t->string('equipement_id'); $t->string('name')->default('Lit'); $t->integer('stock_initial'); $t->integer('stock_actuel')->nullable(); $t->integer('threshold'); $t->softDeletes();
        });
        Schema::create('equipement_mouvement', function (Blueprint $t) {
            $t->string('equipement_id'); $t->string('type'); $t->integer('quantity'); $t->timestamps();
        });
        DB::table('equipement')->insert(['equipement_id' => 'e1', 'stock_initial' => 10, 'threshold' => 8]);
        DB::table('equipement_mouvement')->insert([
            ['equipement_id' => 'e1', 'type' => 'entry', 'quantity' => 10, 'created_at' => '2026-08-01'],
            ['equipement_id' => 'e1', 'type' => 'exit', 'quantity' => 3, 'created_at' => '2026-09-02'],
        ]);
        Schema::create('equipement_affectations', function (Blueprint $t) {
            $t->string('cite_id'); $t->string('equipement_id'); $t->integer('quantite');
            $t->string('etat'); $t->timestamp('returned_at')->nullable();
        });
        foreach ([['A', 3, 'bon', null], ['A', 2, 'moyen', null], ['A', 1, 'defectueux', null],
                  ['A', 4, 'bon', now()], ['B', 5, 'bon', null]] as [$cite, $qte, $etat, $retour]) {
            DB::table('equipement_affectations')->insert(['cite_id' => $cite, 'equipement_id' => 'e1',
                'quantite' => $qte, 'etat' => $etat, 'returned_at' => $retour]);
        }
        DB::enableQueryLog();
        [$overview, $detail, $affectations] = $this->report('equipements');
        $this->assertSame('overview', $overview['tab']);
        $this->assertSame('equipements', $detail['tab']);
        $this->assertEquals(['Lit', 'Non renseigné', 10, 0, 3, 7, 8, 'Stock faible'], $detail['tables'][0]['rows'][0]);
        // Graphiques : stock par type, matériel par cité, puis unités (et non nombre d'opérations) par jour.
        $this->assertSame(['breakdown', 'breakdown', 'aire'], array_column($overview['tables'], 'kind'));
        $this->assertEquals([['Non renseigné', 7]], $overview['tables'][0]['rows']);
        $this->assertSame([['Cité A', 6]], $overview['tables'][1]['rows']);
        $this->assertEquals([['2026-08-01', 10, 0], ['2026-09-02', 0, 3]], $overview['tables'][2]['rows']);
        $this->assertEquals(
            ['Stocks disponibles' => 0, 'Stocks faibles' => 1, 'Stocks en rupture' => 0, 'Stocks faibles (%)' => 100, 'Unités dans les cités' => 6, 'Cités équipées' => 1, 'Bon état' => 3, 'État moyen' => 2, 'Défectueux' => 1, 'Bon état (%)' => 50],
            \Illuminate\Support\Arr::only($overview['metrics'], ['Stocks disponibles', 'Stocks faibles', 'Stocks en rupture', 'Stocks faibles (%)', 'Unités dans les cités', 'Cités équipées', 'Bon état', 'État moyen', 'Défectueux', 'Bon état (%)']),
        );
        $this->assertArrayNotHasKey('Autre état', $overview['metrics']);
        $this->assertSame('affectations', $affectations['tab']);
        $this->assertSame([['Cité A', 'Lit', 10, 4, 6, 3, 2, 1, 0]], $affectations['tables'][0]['rows']);
        // Matériel d'une cité supprimée : jamais son identifiant technique.
        DB::disableQueryLog();
        DB::table('equipement_affectations')->insert(['cite_id' => 'zz-disparue', 'equipement_id' => 'e1', 'quantite' => 1, 'etat' => 'bon']);
        DB::enableQueryLog();
        $global = (new HousingReportingService)->reports('equipements', now()->startOfMonth(), now(), null);
        $this->assertSame([['Cité A', 6], ['Cité B', 5], ['Cité supprimée', 1]],
            array_map(fn ($ligne) => [$ligne[0], $ligne[4]], $global['equipements']['sections'][2]['tables'][0]['rows']));
        $metrics = $overview['metrics'];
        $queries = DB::getQueryLog();
        $this->assertEquals(7, $metrics['Unités en stock']);
        $this->assertSame(1, $metrics['Références au seuil d’alerte']);
        $this->assertSame(3.0, $metrics['Unités sorties']);
        $this->assertNull(DB::table('equipement')->value('stock_actuel'));
        foreach ($queries as $query) $this->assertDoesNotMatchRegularExpression('/^\s*(insert|update|delete)\b/i', $query['query']);

        $params = ['debut' => '2026-09-01', 'fin' => '2026-09-25'];
        $route = 'admin.hebergement.reporting.equipements.export';
        $excel = $this->get(route($route, $params + ['format' => 'excel', 'liste' => 'affectations', 'residence' => 'Cité B']))->assertOk();
        $lignes = \App\Support\SimpleXlsx::read(new \Illuminate\Http\UploadedFile($excel->baseResponse->getFile()->getPathname(), 'stock.xlsx', null, null, true));
        $this->assertSame(['Cité B'], array_column($lignes, 'Cité'));
        foreach (['affectations', 'inventaire'] as $liste) {
            $pdf = $this->get(route($route, $params + ['format' => 'pdf', 'liste' => $liste]))->assertOk();
            $this->assertStringStartsWith('%PDF-', $pdf->getContent());
        }
    }

    public function test_admissions_only_count_assignments_linked_to_the_selected_cohort(): void
    {
        Schema::create('demande', function (Blueprint $t) {
            $t->string('assignation_id')->nullable(); $t->dateTime('date_demande')->nullable(); $t->timestamps();
            $t->string('id_demande')->nullable(); $t->string('etudiant_id')->nullable(); $t->string('etat_dossier'); $t->string('campagne_id');
            $t->string('niveau_etude_actuel_code'); $t->string('filiere_code')->nullable();
            $t->string('type_hebergement_souhaite')->nullable(); $t->boolean('boursier');
        });
        Schema::create('campagne', function (Blueprint $table) {
            $table->string('id_campagne'); $table->string('libelle');
            $table->boolean('admission'); $table->boolean('readmission'); $table->softDeletes();
        });
        DB::table('campagne')->insert(['id_campagne' => 'camp', 'libelle' => 'Campagne test', 'admission' => true, 'readmission' => false]);
        $this->assignment('matching'); $this->assignment('unrelated');
        $this->assignment('pending', 'en_attente');
        $this->assignment('other', 'confirmee', '2026-09-01', 'r3');
        foreach (['matching', 'pending', 'other', null] as $assignment) {
            DB::table('demande')->insert(['id_demande' => 'd-'.($assignment ?? 'aucune'), 'assignation_id' => $assignment, 'date_demande' => '2026-09-01', 'etat_dossier' => $assignment === 'matching' ? 'attribue_definitif' : 'soumis', 'campagne_id' => 'camp', 'niveau_etude_actuel_code' => 'L1', 'boursier' => false]);
        }
        // Dérogations : une approuvée sur un dossier compté (deux fois, comptée une fois), une refusée, une hors cohorte.
        Schema::create('admission_derogations', function (Blueprint $t) {
            $t->string('id'); $t->string('demande_id'); $t->string('status'); $t->string('type')->default('recevabilite');
        });
        DB::table('admission_derogations')->insert([
            ['id' => 'x1', 'demande_id' => 'd-matching', 'status' => 'approved', 'type' => 'recevabilite'],
            ['id' => 'x2', 'demande_id' => 'd-matching', 'status' => 'approved', 'type' => 'integration'],
            ['id' => 'x3', 'demande_id' => 'd-pending', 'status' => 'rejected', 'type' => 'recevabilite'],
            ['id' => 'x4', 'demande_id' => 'd-other', 'status' => 'approved', 'type' => 'recevabilite'],
        ]);
        $report = $this->report('campagnes');
        // Une seule vue générale, comme le parc immobilier : indicateurs et deux graphiques.
        $this->assertCount(1, $report);
        $this->assertSame('overview', $report[0]['tab']);
        $metrics = $report[0]['metrics'];
        $this->assertSame(2, $metrics['Dossiers déposés']);
        // Groupe « Attributions et réadmissions » retiré : aucune de ses métriques ne doit revenir dans « Autres indicateurs ».
        foreach (['Dossiers avec attribution confirmée', 'Taux d’attribution (%)', 'Délai moyen d’attribution (j)', 'Réadmissions validées', 'Taux de réadmission (%)'] as $retiree) {
            $this->assertArrayNotHasKey($retiree, $metrics);
        }
        $this->assertSame(50.0, $metrics['Dossiers recevables ou admis (%)']);
        $this->assertSame(2, $metrics['Demandes d’admission']);
        $this->assertSame(0, $metrics['Demandes de réadmission']);
        $this->assertSame(1, $metrics['Nombre de dérogations']);
        $this->assertArrayNotHasKey('Dossiers boursiers', $metrics);
        $this->assertSame(
            [['Niveaux d’étude', 'stacked'], ['Dossiers par campagne', 'breakdown']],
            array_map(fn ($table) => [$table['title'], $table['kind']], $report[0]['tables']),
        );
        $this->assertSame([['Campagne test', 2]], $report[0]['tables'][1]['rows']);
        // Mêmes libellés « Résident » et « Ancien résident » ici et dans le parcours du dossier.
        $this->assertSame('Résident', \App\Services\AdmissionReportingService::libellesEtats()['attribue_definitif']);
        $this->assertSame('Ancien résident', \App\Services\AdmissionReportingService::libellesEtats()['cloture']);
        $this->assertSame('Résident', \App\Http\Services\DossierWorkflow::LABELS['attribue_definitif']);
        $this->assertSame('Ancien résident', \App\Http\Services\DossierWorkflow::LABELS['cloture']);
    }

    public function test_admissions_follow_the_selected_campaign_without_period_limit(): void
    {
        Schema::create('demande', function (Blueprint $t) {
            $t->string('id_demande'); $t->string('etudiant_id')->nullable(); $t->string('assignation_id')->nullable(); $t->dateTime('date_demande')->nullable(); $t->timestamps();
            $t->string('etat_dossier'); $t->string('campagne_id'); $t->string('niveau_etude_actuel_code');
            $t->string('type_hebergement_souhaite')->nullable(); $t->boolean('boursier')->default(false);
        });
        Schema::create('campagne', function (Blueprint $t) {
            $t->string('id_campagne'); $t->string('libelle'); $t->boolean('admission'); $t->boolean('readmission'); $t->softDeletes();
        });
        DB::table('campagne')->insert([
            ['id_campagne' => 'c1', 'libelle' => 'Admission 2026', 'admission' => true, 'readmission' => false],
            ['id_campagne' => 'c2', 'libelle' => 'Réadmission 2026', 'admission' => false, 'readmission' => true],
        ]);
        // c1 : un dossier hors de la période du rapport (mois en cours), un brouillon ; c2 : un dossier de la période.
        DB::table('demande')->insert([
            ['id_demande' => 'a', 'date_demande' => '2026-06-15', 'etat_dossier' => 'soumis', 'campagne_id' => 'c1', 'niveau_etude_actuel_code' => 'L1'],
            ['id_demande' => 'b', 'date_demande' => '2026-09-02', 'etat_dossier' => 'refuse', 'campagne_id' => 'c1', 'niveau_etude_actuel_code' => 'L2'],
            ['id_demande' => 'c', 'date_demande' => '2026-09-03', 'etat_dossier' => 'brouillon', 'campagne_id' => 'c1', 'niveau_etude_actuel_code' => 'L2'],
            ['id_demande' => 'd', 'date_demande' => '2026-09-04', 'etat_dossier' => 'soumis', 'campagne_id' => 'c2', 'niveau_etude_actuel_code' => 'L3'],
        ]);
        $report = fn (?string $campagne) => (new HousingReportingService)
            ->reports('campagnes', now()->startOfMonth(), now()->endOfDay(), null, null, $campagne)['campagnes']['sections'][0];

        $this->irrecevables = ['e1', 'e3'];
        $c1 = $report('c1');
        $this->assertSame(2, $c1['metrics']['Dossiers déposés']);
        // Irrecevables : classement de la page Admissions, sur les étudiants de la campagne affichée seulement.
        $this->assertSame(1, $c1['metrics']['Dossiers irrecevables']);
        $this->assertSame(50.0, $c1['metrics']['Dossiers irrecevables (%)']);
        $this->assertSame('c1', end($this->populations));
        $this->assertSame(2, $c1['metrics']['Demandes d’admission']);
        $this->assertSame(0, $c1['metrics']['Demandes de réadmission']);
        // Une seule campagne : le rythme des dépôts remplace la répartition par campagne.
        // Étendue de 81 jours : par semaine, semaines sans dépôt comprises (lundi 15 juin → lundi 31 août).
        $this->assertSame(['courbe', 'Dépôts par semaine', ['Semaine du', 'Dépôts']], [$c1['tables'][1]['kind'], $c1['tables'][1]['title'], $c1['tables'][1]['headers']]);
        $rows = $c1['tables'][1]['rows'];
        $this->assertSame([['2026-06-15', 1], ['2026-06-22', 0]], array_slice($rows, 0, 2));
        $this->assertSame(['2026-08-31', 1], end($rows));
        $this->assertCount(12, $rows);
        // Niveaux par genre (le niveau inconnu garde son code).
        $this->assertSame(['Niveau', 'Hommes', 'Femmes', 'Non renseigné'], $c1['tables'][0]['headers']);
        $this->assertEqualsCanonicalizing([['L1', 0, 0, 1], ['L2', 0, 0, 1]], $c1['tables'][0]['rows']);

        $toutes = $report(HousingReportingService::TOUTES_CAMPAGNES);
        $this->assertSame(3, $toutes['metrics']['Dossiers déposés']);
        $this->assertSame(2, $toutes['metrics']['Dossiers irrecevables']);
        $this->assertSame('Dossiers par campagne', $toutes['tables'][1]['title']);

        // Sans campagne : dossiers déposés pendant la période.
        $this->assertSame(2, $report(null)['metrics']['Dossiers déposés']);
        $this->assertArrayNotHasKey('Dossiers irrecevables', $report(null)['metrics']);
    }

    public function test_admissions_count_men_and_women_by_volet_decision_and_derogation(): void
    {
        Schema::create('demande', function (Blueprint $t) {
            $t->string('id_demande'); $t->string('etudiant_id')->nullable(); $t->string('assignation_id')->nullable();
            $t->dateTime('date_demande')->nullable(); $t->timestamps(); $t->string('etat_dossier'); $t->string('campagne_id');
            $t->string('niveau_etude_actuel_code')->default('L1'); $t->string('type_hebergement_souhaite')->nullable(); $t->boolean('boursier')->default(false);
        });
        Schema::create('campagne', function (Blueprint $t) {
            $t->string('id_campagne'); $t->string('libelle'); $t->boolean('admission'); $t->boolean('readmission'); $t->softDeletes();
        });
        Schema::create('admission_derogations', function (Blueprint $t) {
            $t->string('id'); $t->string('demande_id'); $t->string('status');
        });
        // Campagne mixte : l'ancien résident (séjour hors de cette campagne) est en réadmission, les autres en admission.
        DB::table('campagne')->insert(['id_campagne' => 'mixte', 'libelle' => 'Mixte 2026', 'admission' => true, 'readmission' => true]);
        DB::table('genre')->insert([['id' => 1, 'name' => 'Masculin'], ['id' => 2, 'name' => 'Féminin']]);
        DB::table('etudiants')->insert([
            ['id_etudiant' => 'h1', 'genre_id' => 1], ['id_etudiant' => 'h2', 'genre_id' => 1],
            ['id_etudiant' => 'f1', 'genre_id' => 2], ['id_etudiant' => 'x1', 'genre_id' => null],
        ]);
        DB::table('assignation_chambres')->insert(['id_assignation' => 'ancien', 'chambre_id' => 'r3', 'etudiant_id' => 'f1', 'statut' => 'terminee', 'date_assignation' => '2025-09-01', 'campagne_id' => 'avant']);
        foreach ([['h1', 'eligible'], ['h2', 'refuse'], ['f1', 'confirme'], ['x1', 'soumis']] as [$etudiant, $etat]) {
            DB::table('demande')->insert(['id_demande' => "d-$etudiant", 'etudiant_id' => $etudiant, 'date_demande' => '2026-09-02', 'etat_dossier' => $etat, 'campagne_id' => 'mixte']);
        }
        DB::table('admission_derogations')->insert([['id' => 'x', 'demande_id' => 'd-h2', 'status' => 'approved'], ['id' => 'y', 'demande_id' => 'd-f1', 'status' => 'rejected']]);

        $m = (new HousingReportingService)->reports('campagnes', now()->startOfMonth(), now()->endOfDay(), null, null, 'mixte')['campagnes']['sections'][0]['metrics'];

        $this->assertSame([3, 2, 0, 1], [$m['Demandes d’admission'], $m['Demandes d’admission · Hommes'], $m['Demandes d’admission · Femmes'], $m['Demandes d’admission · Non renseigné']]);
        $this->assertSame([1, 0, 1], [$m['Demandes de réadmission'], $m['Demandes de réadmission · Hommes'], $m['Demandes de réadmission · Femmes']]);
        $this->assertSame([2, 1, 1], [$m['Recevables'], $m['Recevables · Hommes'], $m['Recevables · Femmes']]);
        $this->assertSame([1, 1, 0], [$m['Non recevables'], $m['Non recevables · Hommes'], $m['Non recevables · Femmes']]);
        $this->assertSame([1, 1, 0], [$m['Dérogés'], $m['Dérogés · Hommes'], $m['Dérogés · Femmes']]);
        $this->assertSame(1, $m['Nombre de dérogations']);
        $this->assertArrayNotHasKey('Dossiers incomplets', $m);
        $this->assertArrayNotHasKey('Délai moyen jusqu’à la première décision (j)', $m);

        // Un dossier encore « Soumis » mais classé irrecevable est non recevable ; un refusé n'est compté qu'une fois et un
        // dossier déjà validé par un agent reste recevable.
        $this->populationTest = ['h1' => 'd-h1', 'h2' => 'd-h2', 'x1' => 'd-x1'];
        $this->irrecevables = ['h1', 'h2', 'x1'];
        $this->app->forgetScopedInstances();
        $m = (new HousingReportingService)->reports('campagnes', now()->startOfMonth(), now()->endOfDay(), null, null, 'mixte')['campagnes']['sections'][0]['metrics'];
        $this->assertSame([2, 1, 0, 1], [$m['Non recevables'], $m['Non recevables · Hommes'], $m['Non recevables · Femmes'], $m['Non recevables · Non renseigné']]);
        $this->assertSame(2, $m['Recevables']);
    }

    /** Demandes de deux campagnes (une mixte) pour l'onglet « Détail des demandes ». */
    private function demandesDeuxCampagnes(): void
    {
        Schema::create('demande', function (Blueprint $t) {
            $t->string('id_demande'); $t->string('numero_demande')->nullable(); $t->string('etudiant_id')->nullable();
            $t->string('assignation_id')->nullable(); $t->dateTime('date_demande')->nullable(); $t->timestamps();
            $t->string('etat_dossier'); $t->string('campagne_id'); $t->string('niveau_etude_actuel_code')->nullable();
            $t->string('type_hebergement_souhaite')->nullable(); $t->boolean('boursier')->nullable()->default(false); $t->string('filiere_code')->nullable();
        });
        Schema::create('filiere', function (Blueprint $t) {
            $t->increments('id_filiere'); $t->string('code_filiere'); $t->string('name');
        });
        Schema::create('groupe_sanguins', function (Blueprint $t) {
            $t->increments('id'); $t->string('name');
        });
        Schema::create('campagne', function (Blueprint $t) {
            $t->string('id_campagne'); $t->string('libelle'); $t->string('annee_campagne')->nullable(); $t->string('statut')->default('active');
            $t->boolean('admission'); $t->boolean('readmission'); $t->timestamps(); $t->softDeletes();
        });
        Schema::create('niveau_etude', function (Blueprint $t) {
            $t->string('id_niveau_etude'); $t->string('name'); $t->integer('ordre')->default(0);
        });
        Schema::create('admission_derogations', function (Blueprint $t) {
            $t->string('id'); $t->string('demande_id'); $t->string('status');
        });
        Schema::table('etudiants', function (Blueprint $t) {
            $t->string('name')->nullable(); $t->string('matricule')->nullable(); $t->string('telephone1')->nullable();
            $t->unsignedInteger('groupe_sanguin_id')->nullable();
        });
        DB::table('filiere')->insert([['id_filiere' => 1, 'code_filiere' => 'INFO', 'name' => 'Informatique'], ['id_filiere' => 2, 'code_filiere' => 'DRT', 'name' => 'Droit'], ['id_filiere' => 3, 'code_filiere' => 'MED', 'name' => 'Médecine']]);
        DB::table('groupe_sanguins')->insert([['id' => 1, 'name' => 'A+'], ['id' => 7, 'name' => 'O+'], ['id' => 8, 'name' => 'O-']]);
        DB::table('campagne')->insert([
            ['id_campagne' => 'mixte', 'libelle' => 'Campagne 2026', 'admission' => true, 'readmission' => true, 'created_at' => '2026-01-01'],
            ['id_campagne' => 'autre', 'libelle' => 'Campagne 2025', 'admission' => true, 'readmission' => false, 'created_at' => '2025-01-01'],
        ]);
        DB::table('niveau_etude')->insert([['id_niveau_etude' => 'L1', 'name' => 'Licence 1', 'ordre' => 1], ['id_niveau_etude' => 'M1', 'name' => 'Master 1', 'ordre' => 4]]);
        DB::table('genre')->insert([['id' => 1, 'name' => 'Masculin'], ['id' => 2, 'name' => 'Féminin']]);
        DB::table('etudiants')->insert([
            ['id_etudiant' => 'h1', 'groupe_sanguin_id' => 7, 'genre_id' => 1, 'name' => 'KOUAME Yao', 'matricule' => 'M-001'],
            ['id_etudiant' => 'f1', 'groupe_sanguin_id' => 1, 'genre_id' => 2, 'name' => 'KONE Awa', 'matricule' => 'M-002'],
            ['id_etudiant' => 'x1', 'groupe_sanguin_id' => null, 'genre_id' => null, 'name' => 'BAMBA Ali', 'matricule' => 'M-003'],
        ]);
        // f1 est une ancienne résidente : réadmission dans la campagne mixte.
        DB::table('assignation_chambres')->insert(['id_assignation' => 'ancien', 'chambre_id' => 'r3', 'etudiant_id' => 'f1', 'statut' => 'terminee', 'date_assignation' => '2025-09-01', 'campagne_id' => 'autre']);
        DB::table('demande')->insert([
            ['id_demande' => 'd1', 'filiere_code' => 1, 'numero_demande' => 'DEM-1', 'etudiant_id' => 'h1', 'date_demande' => '2026-09-01', 'etat_dossier' => 'eligible', 'campagne_id' => 'mixte', 'niveau_etude_actuel_code' => 'L1'],
            ['id_demande' => 'd2', 'filiere_code' => 2, 'numero_demande' => 'DEM-2', 'etudiant_id' => 'f1', 'date_demande' => '2026-09-03', 'etat_dossier' => 'refuse', 'campagne_id' => 'mixte', 'niveau_etude_actuel_code' => 'M1'],
            ['id_demande' => 'd3', 'filiere_code' => 1, 'numero_demande' => 'DEM-3', 'etudiant_id' => 'x1', 'date_demande' => '2026-09-02', 'etat_dossier' => 'soumis', 'campagne_id' => 'mixte', 'niveau_etude_actuel_code' => 'L1'],
            ['id_demande' => 'd4', 'filiere_code' => 2, 'numero_demande' => 'DEM-4', 'etudiant_id' => 'h1', 'date_demande' => '2025-09-01', 'etat_dossier' => 'cloture', 'campagne_id' => 'autre', 'niveau_etude_actuel_code' => 'L1'],
            ['id_demande' => 'd5', 'filiere_code' => 1, 'numero_demande' => 'DEM-5', 'etudiant_id' => 'f1', 'date_demande' => '2026-09-04', 'etat_dossier' => 'brouillon', 'campagne_id' => 'mixte', 'niveau_etude_actuel_code' => 'L1'],
        ]);
        DB::table('admission_derogations')->insert(['id' => 'x', 'demande_id' => 'd2', 'status' => 'approved']);
    }

    public function test_requests_tab_lists_and_filters_the_campaign_requests(): void
    {
        $this->demandesDeuxCampagnes();
        $service = app(\App\Services\AdmissionReportingService::class);
        $ids = function (array $entree, string $campagne = 'mixte') use ($service) {
            $filtres = $service->filtresEtOptions($entree, $campagne)['filtres'];

            return $service->requete($campagne, $filtres)->pluck('id_demande')->all();
        };

        // Hors brouillons, les plus récentes d'abord ; « toutes » ajoute l'autre campagne.
        $this->assertSame(['d2', 'd3', 'd1'], $ids([]));
        $this->assertSame(['d2', 'd3', 'd1', 'd4'], $ids([], 'toutes'));
        $this->assertSame(['d2'], $ids(['volet' => 'readmission']));
        $this->assertSame(['d3', 'd1'], $ids(['volet' => 'admission']));
        $this->assertSame(['d1'], $ids(['genre' => 'hommes']));
        $this->assertSame(['d2'], $ids(['genre' => 'femmes']));
        $this->assertSame(['d3'], $ids(['genre' => 'non_renseigne']));
        $this->assertSame(['d2'], $ids(['derogation' => 'oui']));
        $this->assertSame(['d3', 'd1'], $ids(['derogation' => 'non']));
        $this->assertSame(['d3', 'd1'], $ids(['niveau' => 'L1']));
        $this->assertSame(['d1'], $ids(['etat' => 'eligible']));
        $this->assertSame(['d1'], $ids(['recherche' => 'kouame']));
        $this->assertSame(['d2'], $ids(['recherche' => 'DEM-2']));
        // Valeur absente de la campagne (état clôturé) ou inconnue : ignorée.
        $this->assertSame(['d2', 'd3', 'd1'], $ids(['etat' => 'cloture', 'genre' => 'autre']));

        $options = $service->filtresEtOptions([], 'mixte')['options'];
        // États présents dans la campagne seulement, dans l'ordre du parcours (DossierWorkflow::LABELS).
        $this->assertSame(['soumis', 'eligible', 'refuse'], collect($options['etats'])->pluck('id')->all());
        $this->assertSame(['Licence 1', 'Master 1'], collect($options['niveaux'])->pluck('name')->all());

        $ligne = collect($service->lignes(\App\Models\DemandeEtudiant::whereKey('d2')->get(), auth('admin')->user()))->first();
        $this->assertSame(['DEM-2', 'KONE Awa', 'M-002', 'Femme', 'Réadmission', 'Master 1', '03/09/2026', 'Refusé', true],
            [$ligne['numero'], $ligne['etudiant'], $ligne['matricule'], $ligne['genre'], $ligne['volet'], $ligne['niveau'], $ligne['date'], $ligne['etat_label'], $ligne['derogation']]);
    }

    public function test_requests_can_be_filtered_by_field_blood_group_and_scholarship(): void
    {
        $this->demandesDeuxCampagnes();
        $service = app(\App\Services\AdmissionReportingService::class);
        $ids = fn (array $entree) => $service->requete('mixte', $service->filtresEtOptions($entree, 'mixte')['filtres'])->pluck('id_demande')->all();

        // Choix limités aux valeurs présentes dans la campagne (ni Médecine ni O-).
        $options = $service->filtresEtOptions([], 'mixte')['options'];
        $this->assertSame(['Droit', 'Informatique'], $options['filieres']->pluck('name')->all());
        $this->assertSame(['A+', 'O+'], $options['groupes_sanguins']->pluck('name')->all());

        $this->assertSame(['d3', 'd1'], $ids(['filiere' => '1']));
        $this->assertSame(['d2'], $ids(['filiere' => '2']));
        $this->assertSame(['d1'], $ids(['groupe_sanguin' => '7']));
        $this->assertSame(['d2'], $ids(['groupe_sanguin' => '1', 'filiere' => '2']));
        $this->assertSame(['d2', 'd3', 'd1'], $ids(['filiere' => '3', 'groupe_sanguin' => '8'])); // absents : ignorés

        // Bourse : d1 boursier ; d2 non boursier ; d3 non renseigné (compté non boursier).
        DB::table('demande')->where('id_demande', 'd1')->update(['boursier' => true]);
        DB::table('demande')->where('id_demande', 'd3')->update(['boursier' => null]);
        $this->assertSame(['d1'], $ids(['boursier' => 'oui']));
        $this->assertSame(['d2', 'd3'], $ids(['boursier' => 'non']));
    }

    public function test_requests_can_be_filtered_by_submission_period_like_the_dashboard(): void
    {
        $this->demandesDeuxCampagnes();
        DB::table('demande')->where('id_demande', 'd3')->update(['date_demande' => '2026-09-25 08:00:00']); // aujourd'hui
        $service = app(\App\Services\AdmissionReportingService::class);
        $ids = function (array $entree, string $campagne = 'mixte') use ($service) {
            return $service->requete($campagne, $service->filtresEtOptions($entree, $campagne)['filtres'])->pluck('id_demande')->all();
        };

        $this->assertSame(['d3'], $ids(['depot' => 'today']));
        $this->assertSame(['d3'], $ids(['depot' => 'week']));
        $this->assertSame(['d3', 'd2', 'd1'], $ids(['depot' => 'month']));
        $this->assertSame(['d4'], $ids(['depot' => 'month', 'depot_repere' => '2025-09'], 'toutes'));
        $this->assertSame(['d4'], $ids(['depot' => 'campaign', 'depot_repere' => '2025-2026'], 'toutes'));
        // Canevas futur ou invalide : période en cours ; type inconnu : toutes les dates.
        $this->assertSame(['d3', 'd2', 'd1'], $ids(['depot' => 'month', 'depot_repere' => '2030-01']));
        $this->assertSame(['d3', 'd2', 'd1'], $ids(['depot' => 'siecle']));

        // Période personnalisée : bornes comprises ; dates inversées ou invalides : toutes les dates.
        $this->assertSame(['d3'], $ids(['depot' => 'custom', 'depot_repere' => '2026-09-25_2026-09-25']));
        $this->assertSame(['d4'], $ids(['depot' => 'custom', 'depot_repere' => '2025-09-01_2025-09-30'], 'toutes'));
        $this->assertSame([], $ids(['depot' => 'custom', 'depot_repere' => '2024-01-01_2024-01-31']));
        foreach (['', '2026-09-28_2026-09-05', '2026-02-30_2026-03-02', '2026-09-05'] as $invalide) {
            $this->assertSame(['d3', 'd2', 'd1'], $ids(['depot' => 'custom', 'depot_repere' => $invalide]));
        }
        $this->assertSame('du 05/12/2026 au 28/12/2026', $service->filtresEtOptions(['depot' => 'custom', 'depot_repere' => '2026-12-05_2026-12-28'], 'mixte')['options']['depot_libelle']);

        ['filtres' => $filtres, 'options' => $options] = $service->filtresEtOptions(['depot' => 'month'], 'mixte');
        $this->assertSame('2026-09', $filtres['depot_repere']);
        $this->assertSame(['value' => '2026-09', 'label' => 'Ce mois · Septembre 2026'], $options['reperes']->first());
        $this->assertSame('Ce mois · Septembre 2026', $options['depot_libelle']);
    }

    public function test_submitted_requests_show_their_real_state(): void
    {
        $this->demandesDeuxCampagnes();
        // d3 (soumis) : classé irrecevable par la page Admissions ; d1 validé, d2 refusé gardent leur état.
        $this->populationTest = ['h1' => 'd1', 'f1' => 'd2', 'x1' => 'd3'];
        $this->irrecevables = ['x1'];
        $service = app(\App\Services\AdmissionReportingService::class);

        $this->assertSame(['d3' => 'irrecevable'], $service->sousEtats('mixte'));
        ['filtres' => $filtres, 'options' => $options] = $service->filtresEtOptions(['etat' => 'irrecevable'], 'mixte');
        $this->assertSame(['irrecevable', 'eligible', 'refuse'], collect($options['etats'])->pluck('id')->all());
        $this->assertSame(['Irrecevable', 'Validé', 'Refusé'], collect($options['etats'])->pluck('name')->all());
        $this->assertSame(['d3'], $service->requete('mixte', $filtres)->pluck('id_demande')->all());
        $ligne = collect($service->lignes(\App\Models\DemandeEtudiant::whereKey('d3')->get(), auth('admin')->user(), 'mixte'))->first();
        $this->assertSame(['irrecevable', 'Irrecevable'], [$ligne['sous_etat'], $ligne['etat_label']]);

        $tables = (new HousingReportingService)->reports('campagnes', now()->startOfMonth(), now()->endOfDay(), null, null, 'mixte')['campagnes']['sections'][0]['tables'];
        // Niveaux d'étude dans l'ordre des niveaux, par genre (h1 homme, f1 femme, x1 sans genre).
        $this->assertSame([['Licence 1', 1, 0, 1], ['Master 1', 0, 1, 0]], $tables[0]['rows']);
        // Dépôts du 1er au 3 septembre : par jour.
        $this->assertSame([['2026-09-01', 1], ['2026-09-02', 1], ['2026-09-03', 1]], $tables[1]['rows']);
    }

    public function test_requests_tab_reloads_only_the_list_and_exports_the_same_requests(): void
    {
        $this->demandesDeuxCampagnes();
        $request = \Illuminate\Http\Request::create('/admin/gestion-hebergement/reporting/campagnes', 'GET', ['campagne' => 'mixte', 'genre' => 'hommes', 'onglet' => 'demandes']);
        $request->headers->set('X-Inertia', 'true');
        $request->headers->set('X-Inertia-Partial-Component', 'Admin/Hebergement/Reporting/Index');
        $request->headers->set('X-Inertia-Partial-Data', 'demandes');
        $request->setUserResolver(fn ($guard = null) => auth('admin')->user());
        $this->app->instance('request', $request);

        $props = app()->call([app(\App\Http\Controllers\admin\immobilier\ReportingHebergementController::class), 'index'], ['request' => $request, 'module' => 'campagnes'])->getData(true)['props'];

        $this->assertArrayNotHasKey('reports', $props);
        $this->assertSame(['d1'], array_column($props['demandes']['liste']['data'], 'id'));
        $this->assertFalse($props['demandes']['toutes']);
        $this->assertStringContainsString('onglet=demandes', $props['demandes']['liste']['first_page_url']);
        $this->assertStringContainsString('campagne=mixte', $props['demandes']['exports']['excel']);
        $this->assertStringNotContainsString('depot', $props['demandes']['exports']['excel']);

        $excel = $this->get($props['demandes']['exports']['excel'])->assertOk();
        $lignes = \App\Support\SimpleXlsx::read(new \Illuminate\Http\UploadedFile($excel->baseResponse->getFile()->getPathname(), 'demandes.xlsx', null, null, true));
        $this->assertSame(['DEM-1'], array_column($lignes, 'N° demande'));
        $pdf = $this->get($props['demandes']['exports']['pdf'])->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF-', $pdf->getContent());
    }

    public function test_campaign_choice_defaults_to_the_active_campaign(): void
    {
        Schema::create('campagne', function (Blueprint $t) {
            $t->string('id_campagne'); $t->string('libelle'); $t->string('annee_campagne')->nullable(); $t->string('statut');
            $t->boolean('admission')->default(true); $t->boolean('readmission')->default(false); $t->timestamps(); $t->softDeletes();
        });
        DB::table('campagne')->insert([
            ['id_campagne' => 'ancienne', 'libelle' => 'Ancienne', 'statut' => 'active', 'created_at' => '2025-01-01'],
            ['id_campagne' => 'recente', 'libelle' => 'Récente', 'statut' => 'cloturee', 'created_at' => '2026-01-01'],
        ]);
        $props = function (array $query) {
            $request = \Illuminate\Http\Request::create('/admin/gestion-hebergement/reporting/campagnes', 'GET', $query);
            $request->headers->set('X-Inertia', 'true');
            // Seuls le choix et ses options : le rapport lui-même est couvert ailleurs.
            $request->headers->set('X-Inertia-Partial-Component', 'Admin/Hebergement/Reporting/Index');
            $request->headers->set('X-Inertia-Partial-Data', 'filters,campagnes');
            $request->setUserResolver(fn ($guard = null) => auth('admin')->user());
            $this->app->instance('request', $request);

            return app()->call([app(\App\Http\Controllers\admin\immobilier\ReportingHebergementController::class), 'index'], ['request' => $request, 'module' => 'campagnes'])->getData(true)['props'];
        };

        $defaut = $props([]);
        $this->assertSame(['recente', 'ancienne'], array_column($defaut['campagnes'], 'id'));
        $this->assertSame('ancienne', $defaut['filters']['campagne']);
        $this->assertSame('recente', $props(['campagne' => 'recente'])['filters']['campagne']);
        $this->assertSame('toutes', $props(['campagne' => 'toutes'])['filters']['campagne']);
        $this->assertSame('ancienne', $props(['campagne' => 'inconnue'])['filters']['campagne']);
    }

    public function test_missing_module_tables_are_reported_as_unavailable_not_zero(): void
    {
        $sections = array_values(array_filter($this->report('vie-cite'), fn ($section) => $section['tab'] === 'departs'));
        $this->assertTrue($sections[0]['unavailable']);
        $this->assertSame([], $sections[0]['metrics']);
    }

    public function test_inspections_count_distinct_residents_and_only_crou_signatures_by_type(): void
    {
        Schema::create('etat_des_lieux', function (Blueprint $t) {
            $t->string('id_etudiant'); $t->string('id_cite'); $t->string('type_etat');
            $t->dateTime('date_etat'); $t->text('signature_crou')->nullable(); $t->text('signature_etudiant')->nullable();
        });
        $ajouter = fn ($id, $type, $signature, $cite = 'A', $date = '2026-09-10') =>
            DB::table('etat_des_lieux')->insert([
                'id_etudiant' => $id, 'type_etat' => $type, 'signature_crou' => $signature,
                'signature_etudiant' => $signature ? null : 'étudiant', 'id_cite' => $cite, 'date_etat' => $date,
            ]);
        $ajouter('1', 'entree', 'CROU');
        $ajouter('1', 'entree', null);
        $ajouter('2', 'entree', 'CROU');
        $ajouter('3', 'entree', '  ');
        $ajouter('1', 'sortie', 'CROU');
        $ajouter('2', 'sortie', '');
        $ajouter('4', 'entree', 'CROU', 'B');
        $ajouter('5', 'sortie', 'CROU', 'A', '2026-08-31');

        $m = collect($this->report('vie-cite'))->firstWhere('tab', 'departs')['metrics'];
        foreach (['d’entrée' => [4, 2, 3, 1, 2], 'de sortie' => [2, 1, 2, 1, 1]] as $type => $attendu) {
            $this->assertSame($attendu, [
                $m["États des lieux $type"], $m["Constats $type signés"], $m["Résidents avec état des lieux $type"],
                $m["Résidents avec tous les constats $type signés"], $m["Résidents en attente de signature $type"],
            ]);
        }
    }

    public function test_residential_life_gathers_maintenance_and_departures(): void
    {
        $modules = (new HousingReportingService)->visibleModules(auth('admin')->user());
        $this->assertArrayHasKey('vie-cite', $modules);
        $this->assertArrayNotHasKey('maintenance', $modules);
        $this->assertArrayNotHasKey('departs', $modules);
        // « Synthèse de direction » a été retirée des statistiques par module.
        $this->assertArrayNotHasKey('direction', $modules);

        Schema::create('departure_requests', function (Blueprint $t) {
            $t->string('id_demande_sortie'); $t->string('chambre_id'); $t->date('date_demande'); $t->date('date_sortie_prevue');
            $t->string('motif'); $t->string('statut'); $t->string('decision')->nullable(); $t->string('sanction_id')->nullable();
        });
        $sortie = ['chambre_id' => 'r1', 'date_demande' => '2026-09-10', 'motif' => 'stage', 'statut' => 'en_attente', 'decision' => 'approuvee'];
        DB::table('departure_requests')->insert([
            ['id_demande_sortie' => 'retard', 'date_sortie_prevue' => '2026-09-24'] + $sortie,
            // Après la fin de la période (aujourd'hui) : figure bien au calendrier.
            ['id_demande_sortie' => 'avenir', 'date_sortie_prevue' => '2026-11-02'] + $sortie,
            ['id_demande_sortie' => 'close', 'date_sortie_prevue' => '2026-09-20', 'statut' => 'cloturee', 'motif' => 'Stage professionnel'] + $sortie,
            ['id_demande_sortie' => 'autre-cite', 'date_sortie_prevue' => '2026-10-02', 'chambre_id' => 'r3'] + $sortie,
        ]);

        $sections = $this->report('vie-cite');
        $this->assertSame('overview', $sections[0]['tab']);
        $this->assertFalse($sections[0]['unavailable']);
        $this->assertSame(['Demandes de sortie' => 3, 'Demandes clôturées' => 1, 'Sorties à réaliser' => 2, 'Sorties en retard' => 1], $sections[0]['metrics']);
        $this->assertSame([], $sections[0]['tables']);
        $this->assertSame(['maintenance', 'departs', 'discipline', 'annonces'], array_values(array_unique(array_column(array_slice($sections, 1), 'tab'))));
        // Départs : indicateurs et liste seulement, plus aucun graphique.
        $this->assertSame([], collect($sections)->where('tab', 'departs')->pluck('tables')->flatten(1)->all());
        $this->assertSame([], array_values(array_filter($sections, fn ($section) => $section['tab'] === 'departs' && $section['unavailable'])));
    }

    public function test_former_maintenance_and_departure_reports_redirect_to_their_tab(): void
    {
        foreach (['maintenance', 'departs'] as $module) {
            $request = \Illuminate\Http\Request::create('/', 'GET', ['periode' => 'year']);
            $reponse = app(\App\Http\Controllers\admin\immobilier\ReportingHebergementController::class)->index($request, new HousingReportingService, $module);
            $this->assertSame(route('admin.hebergement.reporting.module', ['module' => 'vie-cite', 'onglet' => $module, 'periode' => 'year']), $reponse->headers->get('Location'));
        }
    }
}
