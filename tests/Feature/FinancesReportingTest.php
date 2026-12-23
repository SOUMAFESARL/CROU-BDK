<?php

namespace Tests\Feature;

use App\Services\EtudiantPaiements;
use App\Services\FinanceReportingService;
use App\Services\HousingReportingService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** Reporting « Loyers et paiements » : chiffres de la campagne affichée, calculés comme sur la page Paiements. */
class FinancesReportingTest extends TestCase
{
    /** Campagnes demandées à la page « Loyers impayés » simulée. */
    private array $campagnesImpayes = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(new \App\Models\User(['role_id' => 1]), 'admin');
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');
        $this->travelTo(now()->setDate(2026, 9, 25)->startOfDay());

        // Lignes de la page « Loyers impayés » (testée par ailleurs) : f1 en retard en cité B ; x1, en cité A, doit un loyer
        // facturé et un mois non facturé, pas encore échus.
        $this->mock(EtudiantPaiements::class, function ($mock) {
            $mock->shouldReceive('impayesDesResidents')->andReturnUsing(function (?string $campagne = null) {
                $this->campagnesImpayes[] = $campagne;

                return [
                    ['id' => 'f1', 'nom' => 'KONE', 'prenoms' => 'Awa', 'residence' => 'Cité B', 'en_retard' => 1, 'montant' => 15000.0, 'mois' => [
                        ['cle' => '2026-09', 'montant' => 15000.0, 'en_retard' => true],
                    ]],
                    ['id' => 'x1', 'nom' => 'BAMBA', 'prenoms' => 'Ali', 'residence' => 'Cité A', 'en_retard' => 0, 'montant' => 40000.0, 'mois' => [
                        ['cle' => '2026-09', 'montant' => 20000.0, 'en_retard' => false],
                        ['cle' => '2026-10', 'montant' => 20000.0, 'en_retard' => false],
                    ]],
                ];
            });
        });

        Schema::create('cite', function (Blueprint $t) {
            $t->string('id_cite'); $t->string('name'); $t->timestamps(); $t->softDeletes();
        });
        Schema::create('batiment', function (Blueprint $t) {
            $t->string('id_batiment'); $t->string('cite_id'); $t->string('name'); $t->softDeletes();
        });
        Schema::create('chambre', function (Blueprint $t) {
            $t->string('id_chambre'); $t->string('cite_id'); $t->string('batiment_id'); $t->string('numero_chambre'); $t->softDeletes();
        });
        Schema::create('lits', function (Blueprint $t) {
            $t->id(); $t->string('chambre_id'); $t->unsignedInteger('numero'); $t->timestamps();
        });
        Schema::create('etudiants', function (Blueprint $t) {
            $t->string('id_etudiant'); $t->string('name'); $t->string('nom')->nullable(); $t->string('prenoms')->nullable();
            $t->string('matricule')->nullable(); $t->string('telephone1')->nullable(); $t->timestamps(); $t->softDeletes();
        });
        Schema::create('campagne', function (Blueprint $t) {
            $t->string('id_campagne'); $t->string('libelle'); $t->string('annee_campagne')->nullable(); $t->string('statut')->default('active');
            $t->timestamps(); $t->softDeletes();
        });
        Schema::create('assignation_chambres', function (Blueprint $t) {
            $t->string('id_assignation'); $t->string('chambre_id'); $t->string('etudiant_id'); $t->string('statut');
            $t->unsignedBigInteger('lit_id')->nullable(); $t->dateTime('date_assignation'); $t->dateTime('date_fin')->nullable();
            $t->string('campagne_id')->nullable(); $t->timestamps();
        });
        Schema::create('loyers', function (Blueprint $t) {
            $t->string('id_loyer'); $t->string('etudiant_id'); $t->string('assignation_id'); $t->string('cite_id')->nullable(); $t->string('statut');
            $t->decimal('montant_total', 12, 2); $t->decimal('total_paye', 12, 2); $t->decimal('solde_restant', 12, 2); $t->timestamps(); $t->softDeletes();
        });
        Schema::create('paiements', function (Blueprint $t) {
            $t->string('id_paiement'); $t->string('numero_paiement')->nullable(); $t->string('resident_id')->nullable();
            $t->string('contrat_id')->nullable(); $t->string('loyer_id')->nullable(); $t->string('chambre_id')->nullable(); $t->string('cite_id')->nullable();
            $t->decimal('montant', 12, 2); $t->string('type_paiement')->nullable(); $t->string('methode_paiement')->nullable();
            $t->string('statut_paiement'); $t->text('mois')->nullable(); $t->dateTime('date_paiement')->nullable(); $t->timestamps(); $t->softDeletes();
        });
        (require database_path('migrations/2026_12_16_000001_add_numero_quittance_to_paiements.php'))->up();
        // Types de paiement paramétrables (types système semés), pour les libellés.
        (require database_path('migrations/2026_11_23_000002_create_types_paiement_table.php'))->up();
        // Demandes : rattachent à une campagne les paiements avant l'attribution (`Paiement::scopeDeCampagne`).
        Schema::create('demande', function (Blueprint $t) {
            $t->string('id_demande'); $t->string('etudiant_id'); $t->string('campagne_id'); $t->timestamps();
        });

        DB::table('cite')->insert([['id_cite' => 'A', 'name' => 'Cité A'], ['id_cite' => 'B', 'name' => 'Cité B']]);
        DB::table('batiment')->insert([['id_batiment' => 'b1', 'cite_id' => 'A', 'name' => 'Bâtiment A'], ['id_batiment' => 'b2', 'cite_id' => 'B', 'name' => 'Bâtiment B']]);
        DB::table('chambre')->insert([
            ['id_chambre' => 'r1', 'cite_id' => 'A', 'batiment_id' => 'b1', 'numero_chambre' => '101'],
            ['id_chambre' => 'r3', 'cite_id' => 'B', 'batiment_id' => 'b2', 'numero_chambre' => '201'],
        ]);
        DB::table('lits')->insert(['id' => 1, 'chambre_id' => 'r1', 'numero' => 2]);
        DB::table('etudiants')->insert([
            ['id_etudiant' => 'h1', 'name' => 'KOUAME Yao', 'matricule' => 'M-001', 'telephone1' => '0701010101'],
            ['id_etudiant' => 'f1', 'name' => 'KONE Awa', 'matricule' => 'M-002', 'telephone1' => '0702020202'],
            ['id_etudiant' => 'x1', 'name' => 'BAMBA Ali', 'matricule' => 'M-003', 'telephone1' => null],
            ['id_etudiant' => 'o1', 'name' => 'YAO Marie', 'matricule' => 'M-005', 'telephone1' => null],
        ]);
        DB::table('campagne')->insert([
            ['id_campagne' => 'c26', 'libelle' => 'Campagne 2026', 'statut' => 'active', 'created_at' => '2026-01-01'],
            ['id_campagne' => 'c25', 'libelle' => 'Campagne 2025', 'statut' => 'cloturee', 'created_at' => '2025-01-01'],
        ]);
        DB::table('assignation_chambres')->insert([
            ['id_assignation' => 'a1', 'chambre_id' => 'r1', 'etudiant_id' => 'h1', 'statut' => 'confirmee', 'lit_id' => 1, 'date_assignation' => '2026-09-10', 'campagne_id' => 'c26'],
            ['id_assignation' => 'a2', 'chambre_id' => 'r3', 'etudiant_id' => 'f1', 'statut' => 'confirmee', 'lit_id' => null, 'date_assignation' => '2026-09-20', 'campagne_id' => 'c26'],
            ['id_assignation' => 'a3', 'chambre_id' => 'r1', 'etudiant_id' => 'x1', 'statut' => 'confirmee', 'lit_id' => null, 'date_assignation' => '2026-09-15', 'campagne_id' => 'c26'],
            // Entrée prévue plus tard : pas encore résident.
            ['id_assignation' => 'a4', 'chambre_id' => 'r3', 'etudiant_id' => 'o1', 'statut' => 'confirmee', 'lit_id' => null, 'date_assignation' => '2026-10-15', 'campagne_id' => 'c26'],
            ['id_assignation' => 'a5', 'chambre_id' => 'r1', 'etudiant_id' => 'o1', 'statut' => 'confirmee', 'lit_id' => null, 'date_assignation' => '2025-09-05', 'campagne_id' => 'c25'],
        ]);
        DB::table('loyers')->insert([
            ['id_loyer' => 'l1', 'etudiant_id' => 'h1', 'assignation_id' => 'a1', 'cite_id' => 'A', 'statut' => 'paye', 'montant_total' => 20000, 'total_paye' => 20000, 'solde_restant' => 0],
            ['id_loyer' => 'l2', 'etudiant_id' => 'f1', 'assignation_id' => 'a2', 'cite_id' => 'B', 'statut' => 'en_retard', 'montant_total' => 20000, 'total_paye' => 5000, 'solde_restant' => 15000],
            ['id_loyer' => 'l3', 'etudiant_id' => 'x1', 'assignation_id' => 'a3', 'cite_id' => 'A', 'statut' => 'actif', 'montant_total' => 20000, 'total_paye' => 0, 'solde_restant' => 20000],
            // Loyer annulé : jamais compté.
            ['id_loyer' => 'l4', 'etudiant_id' => 'h1', 'assignation_id' => 'a1', 'cite_id' => 'A', 'statut' => 'annule', 'montant_total' => 99999, 'total_paye' => 0, 'solde_restant' => 99999],
            // Autre campagne.
            ['id_loyer' => 'l5', 'etudiant_id' => 'o1', 'assignation_id' => 'a5', 'cite_id' => 'A', 'statut' => 'paye', 'montant_total' => 30000, 'total_paye' => 30000, 'solde_restant' => 0],
        ]);
        DB::table('types_paiement')->insert(['id_type_paiement' => 't-frais', 'code' => 'frais_dossier', 'name' => 'Frais de dossier', 'actif' => true, 'systeme' => false, 'ordre' => 9]);
        $paiement = fn (string $id, string $resident, string $contrat, string $type, string $canal, string $statut, int $montant, string $date, string $cite, string $chambre, ?string $mois = null) => [
            'id_paiement' => $id, 'numero_paiement' => 'PAY-'.$id, 'resident_id' => $resident, 'contrat_id' => $contrat, 'type_paiement' => $type,
            'methode_paiement' => $canal, 'statut_paiement' => $statut, 'montant' => $montant, 'date_paiement' => $date, 'cite_id' => $cite,
            'chambre_id' => $chambre, 'mois' => $mois, 'created_at' => $date,
        ];
        DB::table('paiements')->insert([
            $paiement('p1', 'h1', 'a1', 'loyer', 'especes', 'valide', 20000, '2026-09-12 10:00:00', 'A', 'r1', json_encode(['2026-09'])),
            $paiement('p2', 'f1', 'a2', 'loyer', 'orange_money', 'valide', 5000, '2026-09-21 09:00:00', 'B', 'r3', json_encode(['2026-09'])),
            $paiement('p3', 'f1', 'a2', 'caution', 'especes', 'valide', 10000, '2026-09-20 08:00:00', 'B', 'r3'),
            $paiement('p4', 'x1', 'a3', 'loyer', 'mtn_money', 'en_attente', 20000, '2026-09-24 11:00:00', 'A', 'r1', json_encode(['2026-09'])),
            $paiement('p5', 'x1', 'a3', 'frais_dossier', 'especes', 'valide', 2000, '2026-08-30 15:00:00', 'A', 'r1'),
            // Versement d'un remboursement de caution : seulement dans « Détail des remboursements ».
            $paiement('p7', 'f1', 'a2', 'caution', 'virement', 'rembourse', 8000, '2026-09-24 12:00:00', 'B', 'r3'),
            // Autre campagne.
            $paiement('p6', 'o1', 'a5', 'loyer', 'especes', 'valide', 30000, '2025-10-01 10:00:00', 'A', 'r1'),
        ]);
    }

    private function sections(string $campagne = 'c26'): array
    {
        return (new HousingReportingService)->reports('finances', now()->startOfMonth(), now()->endOfDay(), null, null, $campagne)['finances']['sections'];
    }

    public function test_overview_matches_the_payments_page_for_the_selected_campaign(): void
    {
        [$vue, $detail] = $this->sections();
        $m = $vue['metrics'];

        $this->assertSame(['overview', 'paiements'], [$vue['tab'], $detail['tab']]);
        $this->assertSame(['c26'], $this->campagnesImpayes);
        // Attendus : loyers facturés non annulés (60 000) + mois écoulé non facturé de x1 (20 000).
        $this->assertEquals([80000, 25000, 31.3], [$m['Loyers attendus (F CFA)'], $m['Loyers recouvrés (F CFA)'], $m['Taux de recouvrement (%)']]);
        $this->assertEquals([55000, 15000, 27.3, 1], [$m['Impayés (F CFA)'], $m['Impayés en retard (F CFA)'], $m['Impayés en retard (%)'], $m['Mois en retard']]);
        // Carte « Impayés à échoir » retirée (demande du CROU) : la part à échoir n'est plus qu'un segment des graphiques.
        $this->assertArrayNotHasKey('Impayés à échoir (F CFA)', $m);
        // Résidents entrés (o1 n'entre qu'en octobre) : f1 en retard ; x1 doit des loyers pas encore échus, il est à jour.
        $this->assertEquals([3, 2, 66.7, 1, 33.3], [$m['Résidents'], $m['Résidents à jour'], $m['Résidents à jour (%)'], $m['Résidents en retard'], $m['Résidents en retard (%)']]);
        // Encaissements validés de la campagne, tous types (le paiement en attente n'en fait pas partie).
        $this->assertEquals([37000, 4], [$m['Encaissements validés (F CFA)'], $m['Paiements validés']]);
        $this->assertEquals([25000, 67.6, 2], [$m['Loyers et avances (F CFA)'], $m['Loyers et avances (%)'], $m['Loyers et avances · paiements']]);
        $this->assertEquals([10000, 27.0, 1], [$m['Cautions versées (F CFA)'], $m['Cautions versées (%)'], $m['Cautions versées · paiements']]);
        // Plus de carte « Autres frais » ; sans table des remboursements, pas de carte « Cautions remboursées ».
        $this->assertArrayNotHasKey('Autres frais (F CFA)', $m);
        $this->assertArrayNotHasKey('Cautions remboursées (F CFA)', $m);
        // Paiements en attente : plus de carte (demande du CROU), ils se filtrent dans « Détail des paiements ».
        $this->assertArrayNotHasKey('Paiements en attente', $m);
        // Sans table des paiements en ligne, pas de carte « à vérifier ».
        $this->assertArrayNotHasKey('Paiements en ligne à vérifier', $m);

        $tables = collect($vue['tables'])->keyBy('title');
        $this->assertSame(['Recouvrement par cité', 'Encaissements par mois'], array_column($vue['tables'], 'title'));
        $this->assertEquals([['Cité A', 20000, 40000, 0], ['Cité B', 5000, 0, 15000]], $tables['Recouvrement par cité']['rows']);
        $this->assertSame(FinanceReportingService::COULEURS_SITUATION, $tables['Recouvrement par cité']['colors']);
        $this->assertEquals([['2026-08', 2000], ['2026-09', 35000]], $tables['Encaissements par mois']['rows']);
    }

    public function test_all_campaigns_include_other_campaigns(): void
    {
        $m = $this->sections(HousingReportingService::TOUTES_CAMPAGNES)[0]['metrics'];

        $this->assertSame([null], $this->campagnesImpayes);
        $this->assertEquals([110000, 55000, 67000, 4], [$m['Loyers attendus (F CFA)'], $m['Loyers recouvrés (F CFA)'], $m['Encaissements validés (F CFA)'], $m['Résidents']]);
    }

    public function test_direction_summary_reads_the_finance_indicators(): void
    {
        // Agent qui ne voit que la direction et les paiements (les autres modules ne sont pas calculés).
        $actor = new class extends \App\Models\User {
            public function __construct() { parent::__construct(['id_user' => 'dg', 'role_id' => 2]); }
            public function hasPermission(string $permission): bool { return in_array($permission, ['hebergement.reporting.view', 'dashboard.view', 'hebergement.paiements.view'], true); }
        };
        $sections = (new HousingReportingService)->reports('direction', now()->startOfMonth(), now()->endOfDay(), null, $actor)['direction']['sections'];
        $finances = collect($sections)->firstWhere('title', 'Loyers et paiements');

        $this->assertSame(['Taux de recouvrement (%)', 'Impayés (F CFA)', 'Encaissements validés (F CFA)'], array_keys($finances['metrics']));
        $this->assertSame('Encaissements par mois', $finances['tables'][0]['title']);
    }

    public function test_payments_list_filters_and_options(): void
    {
        $service = app(FinanceReportingService::class);
        $ids = fn (array $entree, string $campagne = 'c26') => $service->requete($campagne, $service->filtresEtOptions($entree, $campagne)['filtres'])->pluck('id_paiement')->all();

        // Les plus récents d'abord, tous statuts, sans les remboursements ni les paiements d'une autre campagne.
        $this->assertSame(['p4', 'p2', 'p3', 'p1', 'p5'], $ids([]));
        $this->assertSame(['p4'], $ids(['statut' => 'en_attente']));
        $this->assertSame(['p3'], $ids(['type' => 'caution']));
        $this->assertSame(['p2'], $ids(['canal' => 'orange_money']));
        $this->assertSame(['p2', 'p3'], $ids(['residence' => 'B']));
        $this->assertSame(['p4', 'p1', 'p5'], $ids(['residence' => 'A', 'batiment' => 'b1']));
        // Chaque mot, dans n'importe quel ordre (les accents dépendent de la collation : MySQL les ignore).
        $this->assertSame(['p2', 'p3'], $ids(['recherche' => 'awa kone']));
        $this->assertSame(['p1'], $ids(['recherche' => 'PAY-p1']));
        $this->assertSame(['p5'], $ids(['date' => 'month', 'date_repere' => '2026-08']));
        // Valeurs inconnues ou plus proposées : ignorées (le bâtiment b1 n'est pas dans la cité B).
        $this->assertSame(['p2', 'p3'], $ids(['residence' => 'B', 'batiment' => 'b1', 'statut' => 'inconnu']));
        $this->assertSame(['p4', 'p2', 'p3', 'p1', 'p5', 'p6'], $ids([], HousingReportingService::TOUTES_CAMPAGNES));

        // Graphique : paiements validés seulement, par jour ; le total est celui des encaissements validés (37 000).
        $this->assertEquals([['2026-08-30', 2000], ['2026-09-12', 20000], ['2026-09-20', 10000], ['2026-09-21', 5000]], $service->encaissementsParJour('c26'));
        // Vue générale : étudiants ayant des impayés, f1 (en retard) avant x1 (plus gros montant, mais à échoir).
        $impayes = $service->etudiantsImpayes('c26');
        $this->assertSame(['KONE Awa', 'BAMBA Ali'], array_column($impayes['lignes'], 'resident'));
        $this->assertEquals([[1, 1, 15000], [2, 0, 40000]], array_map(fn ($l) => [$l['mois'], $l['en_retard'], $l['montant']], $impayes['lignes']));
        $this->assertStringContainsString('campagne=c26', $impayes['lien']);
        $un = $service->etudiantsImpayes('c26', 1);
        $this->assertSame([2, 1], [$un['total'], count($un['lignes'])]);
        // Indicateurs et liste : une seule lecture des impayés.
        $service->vueGenerale('c26');
        $this->assertSame(['c26'], $this->campagnesImpayes);

        ['filtres' => $filtres, 'options' => $options] = $service->filtresEtOptions([], 'c26');
        $this->assertSame(['Cité A', 'Cité B'], $options['cites']->pluck('name')->all());
        $this->assertSame([], $options['batiments']->all());
        $this->assertSame(['Validé', 'En attente'], $options['statuts']->pluck('name')->all());
        $this->assertSame(['Caution', 'Frais de dossier', 'Loyer'], $options['types']->pluck('name')->all());
        $this->assertSame(['Espèces', 'Orange Money', 'MTN Money'], $options['canaux']->pluck('name')->all());
        $this->assertSame('', $filtres['batiment']);
        $this->assertSame(['Bâtiment A'], $service->filtresEtOptions(['residence' => 'A'], 'c26')['options']['batiments']->pluck('name')->all());

        $ligne = $service->liste('c26', $service->filtresEtOptions(['recherche' => 'PAY-p1'], 'c26')['filtres'])->items()[0];
        $this->assertSame(['12/09/2026', 'PAY-p1', 'KOUAME Yao', 'M-001', 'Chambre 101 · lit 2', 'Bâtiment A', 'Cité A', 'Loyer', 'loyers', 'Espèces', 20000.0, 'valide', 'Validé'],
            [$ligne['date'], $ligne['numero'], $ligne['resident'], $ligne['matricule'], $ligne['logement'], $ligne['batiment'], $ligne['cite'], $ligne['type'], $ligne['nature'],
                $ligne['canal'], $ligne['montant'], $ligne['statut'], $ligne['statut_label']]);
    }

    public function test_payments_tab_reloads_only_the_list_and_exports_the_same_payments(): void
    {
        $request = \Illuminate\Http\Request::create('/admin/gestion-hebergement/reporting/finances', 'GET', ['campagne' => 'c26', 'residence' => 'B', 'onglet' => 'paiements']);
        $request->headers->set('X-Inertia', 'true');
        $request->headers->set('X-Inertia-Partial-Component', 'Admin/Hebergement/Reporting/Index');
        $request->headers->set('X-Inertia-Partial-Data', 'paiements');
        $request->setUserResolver(fn ($guard = null) => auth('admin')->user());
        $this->app->instance('request', $request);

        $props = app()->call([app(\App\Http\Controllers\admin\immobilier\ReportingHebergementController::class), 'index'], ['request' => $request, 'module' => 'finances'])->getData(true)['props'];

        $this->assertArrayNotHasKey('reports', $props);
        $this->assertSame(['p2', 'p3'], array_column($props['paiements']['liste']['data'], 'id'));
        $this->assertArrayNotHasKey('date_debut', $props['paiements']['filtres']);
        $this->assertStringContainsString('onglet=paiements', $props['paiements']['liste']['first_page_url']);
        $this->assertStringContainsString('campagne=c26', $props['paiements']['exports']['excel']);

        $excel = $this->get($props['paiements']['exports']['excel'])->assertOk();
        $lignes = \App\Support\SimpleXlsx::read(new \Illuminate\Http\UploadedFile($excel->baseResponse->getFile()->getPathname(), 'paiements.xlsx', null, null, true));
        $this->assertSame(['PAY-p2', 'PAY-p3'], array_column($lignes, 'N° de paiement'));
        $this->assertEquals([5000, 10000], array_column($lignes, 'Montant (F CFA)'));
        $this->assertSame(['Orange Money', 'Espèces'], array_column($lignes, 'Moyen de paiement'));
        $this->assertArrayNotHasKey('Statut', $lignes[0]);
        $pdf = $this->get($props['paiements']['exports']['pdf'])->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF-', $pdf->getContent());
    }

    /** Dossiers de remboursement de caution : r1 versé (cité B), r2 à valider (cité A), r3 d'une autre campagne, sans décompte. */
    private function remboursements(): void
    {
        Schema::create('departure_requests', function (Blueprint $t) {
            $t->string('id_demande_sortie'); $t->string('etudiant_id'); $t->string('assignation_id'); $t->string('chambre_id');
            $t->date('date_demande')->nullable(); $t->date('date_sortie_prevue')->nullable(); $t->string('statut')->default('cloturee'); $t->timestamps();
        });
        Schema::create('departure_settlements', function (Blueprint $t) {
            $t->string('id_decompte'); $t->string('demande_sortie_id'); $t->decimal('caution_disponible', 12, 2)->default(0);
            $t->decimal('total_retenues', 12, 2)->default(0); $t->decimal('caution_a_restituer', 12, 2)->default(0); $t->timestamps();
        });
        (require database_path('migrations/2026_12_14_000001_create_remboursements_caution_table.php'))->up();
        DB::table('departure_requests')->insert([
            ['id_demande_sortie' => 'ds1', 'etudiant_id' => 'f1', 'assignation_id' => 'a2', 'chambre_id' => 'r3', 'date_sortie_prevue' => '2026-09-22'],
            ['id_demande_sortie' => 'ds2', 'etudiant_id' => 'h1', 'assignation_id' => 'a1', 'chambre_id' => 'r1', 'date_sortie_prevue' => '2026-09-23'],
            ['id_demande_sortie' => 'ds3', 'etudiant_id' => 'o1', 'assignation_id' => 'a5', 'chambre_id' => 'r1', 'date_sortie_prevue' => '2025-12-20'],
        ]);
        DB::table('departure_settlements')->insert([
            ['id_decompte' => 'dc1', 'demande_sortie_id' => 'ds1', 'caution_disponible' => 10000, 'total_retenues' => 2000, 'caution_a_restituer' => 8000],
            ['id_decompte' => 'dc2', 'demande_sortie_id' => 'ds2', 'caution_disponible' => 10000, 'total_retenues' => 0, 'caution_a_restituer' => 10000],
        ]);
        DB::table('remboursements_caution')->insert([
            ['id_remboursement' => 'r1', 'reference' => 'RC-2026-AAA111', 'etudiant_id' => 'f1', 'demande_sortie_id' => 'ds1', 'decompte_id' => 'dc1', 'statut' => 'verse',
                'montant_verse' => 8000, 'date_demande' => '2026-09-22 08:00:00', 'date_versement' => '2026-09-24 10:00:00', 'created_at' => '2026-09-22 08:00:00'],
            ['id_remboursement' => 'r2', 'reference' => 'RC-2026-BBB222', 'etudiant_id' => 'h1', 'demande_sortie_id' => 'ds2', 'decompte_id' => 'dc2', 'statut' => 'a_verifier',
                'montant_verse' => null, 'date_demande' => '2026-09-23 09:00:00', 'date_versement' => null, 'created_at' => '2026-09-23 09:00:00'],
            ['id_remboursement' => 'r3', 'reference' => 'RC-2025-CCC333', 'etudiant_id' => 'o1', 'demande_sortie_id' => 'ds3', 'decompte_id' => null, 'statut' => 'demande',
                'montant_verse' => null, 'date_demande' => '2025-12-20 09:00:00', 'date_versement' => null, 'created_at' => '2025-12-20 09:00:00'],
        ]);
    }

    public function test_overview_shows_the_refunded_deposits_of_the_campaign(): void
    {
        $this->remboursements();

        // Seul r1 est remboursé dans la campagne (8 000 F CFA sur 10 000 F CFA de cautions versées).
        $m = $this->sections()[0]['metrics'];
        $this->assertEquals([8000, 80.0, 1], [$m['Cautions remboursées (F CFA)'], $m['Cautions remboursées (%)'], $m['Cautions remboursées · dossiers']]);
        // r3 (autre campagne) n'est pas remboursé : même total sur toutes les campagnes.
        $tout = $this->sections(HousingReportingService::TOUTES_CAMPAGNES)[0]['metrics'];
        $this->assertEquals([8000, 1], [$tout['Cautions remboursées (F CFA)'], $tout['Cautions remboursées · dossiers']]);
    }

    public function test_refunds_tab_lists_the_campaign_refunds_with_filters(): void
    {
        $this->remboursements();
        $this->assertSame(['overview', 'paiements', 'remboursements'], array_column($this->sections(), 'tab'));

        $service = app(\App\Services\RemboursementReportingService::class);
        $ids = fn (array $entree, string $campagne = 'c26') => $service->requete($campagne, $service->filtresEtOptions($entree, $campagne)['filtres'])->pluck('id_remboursement')->all();

        // Les plus récents d'abord (versement, sinon demande), sans les dossiers d'une autre campagne.
        $this->assertSame(['r1', 'r2'], $ids([]));
        $this->assertSame(['r1', 'r2', 'r3'], $ids([], HousingReportingService::TOUTES_CAMPAGNES));
        // Paramètres préfixés : les filtres de la liste des paiements (même nom sans préfixe) ne s'appliquent pas.
        $this->assertSame(['r1', 'r2'], $ids(['residence' => 'B', 'etape' => 'rembourse']));
        $this->assertSame(['r1'], $ids(['rb_residence' => 'B']));
        $this->assertSame(['r2'], $ids(['rb_etape' => 'a_valider']));
        $this->assertSame(['r2'], $ids(['rb_recherche' => 'BBB222']));
        $this->assertSame(['r1'], $ids(['rb_recherche' => 'awa']));
        $this->assertSame(['r1', 'r2'], $ids(['rb_etape' => 'inconnue']));

        $options = $service->filtresEtOptions([], 'c26')['options'];
        $this->assertSame(['Cité A', 'Cité B'], $options['cites']->pluck('name')->all());
        $this->assertSame(['À valider', 'Remboursé'], $options['etapes']->pluck('name')->all());

        $ligne = $service->liste('c26', $service->filtresEtOptions(['rb_recherche' => 'AAA111'], 'c26')['filtres'])->items()[0];
        $this->assertEquals(['22/09/2026', 'RC-2026-AAA111', 'KONE Awa', 'Chambre 201', 'Cité B', 10000, 2000, 8000, 8000, '24/09/2026', 'rembourse', 'Remboursé'],
            [$ligne['date_sortie'], $ligne['reference'], $ligne['resident'], $ligne['logement'], $ligne['cite'], $ligne['caution'], $ligne['retenues'],
                $ligne['a_rembourser'], $ligne['verse'], $ligne['date_versement'], $ligne['etape'], $ligne['etape_label']]);
        $sansDecompte = $service->liste(HousingReportingService::TOUTES_CAMPAGNES, $service->filtresEtOptions(['rb_recherche' => 'CCC333'], 'toutes')['filtres'])->items()[0];
        $this->assertSame([null, null, 'en_attente', 'État des lieux à faire'], [$sansDecompte['caution'], $sansDecompte['a_rembourser'], $sansDecompte['etape'], $sansDecompte['precision']]);
    }

    public function test_refunds_tab_reloads_only_its_list_and_exports_the_same_refunds(): void
    {
        $this->remboursements();
        $request = \Illuminate\Http\Request::create('/admin/gestion-hebergement/reporting/finances', 'GET', ['campagne' => 'c26', 'rb_residence' => 'A', 'onglet' => 'remboursements']);
        $request->headers->set('X-Inertia', 'true');
        $request->headers->set('X-Inertia-Partial-Component', 'Admin/Hebergement/Reporting/Index');
        $request->headers->set('X-Inertia-Partial-Data', 'remboursements');
        $request->setUserResolver(fn ($guard = null) => auth('admin')->user());
        $this->app->instance('request', $request);

        $props = app()->call([app(\App\Http\Controllers\admin\immobilier\ReportingHebergementController::class), 'index'], ['request' => $request, 'module' => 'finances'])->getData(true)['props'];

        $this->assertSame(['remboursements'], array_keys($props));
        $this->assertSame(['r2'], array_column($props['remboursements']['liste']['data'], 'id'));
        $this->assertStringContainsString('rb_residence=A', $props['remboursements']['liste']['first_page_url']);
        $this->assertStringContainsString('onglet=remboursements', $props['remboursements']['liste']['first_page_url']);

        $excel = $this->get($props['remboursements']['exports']['excel'])->assertOk();
        $lignes = \App\Support\SimpleXlsx::read(new \Illuminate\Http\UploadedFile($excel->baseResponse->getFile()->getPathname(), 'remboursements.xlsx', null, null, true));
        $this->assertSame(['RC-2026-BBB222'], array_column($lignes, 'Référence'));
        $this->assertEquals([10000], array_column($lignes, 'À rembourser (F CFA)'));
        $pdf = $this->get($props['remboursements']['exports']['pdf'])->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF-', $pdf->getContent());
    }

    public function test_refunds_tab_needs_the_refunds_permission(): void
    {
        $this->remboursements();
        $actor = new class extends \App\Models\User {
            public function __construct() { parent::__construct(['id_user' => 'fin', 'role_id' => 2]); }
            public function hasPermission(string $permission): bool { return in_array($permission, ['hebergement.reporting.view', 'hebergement.paiements.view'], true); }
        };
        $sections = (new HousingReportingService)->reports('finances', now()->startOfMonth(), now()->endOfDay(), null, $actor, 'c26')['finances']['sections'];

        $this->assertSame(['overview', 'paiements'], array_column($sections, 'tab'));
        $this->assertFalse(app(\App\Services\RemboursementReportingService::class)->disponible($actor));
    }

    public function test_campaign_choice_defaults_to_the_active_campaign(): void
    {
        $request = \Illuminate\Http\Request::create('/admin/gestion-hebergement/reporting/finances', 'GET');
        $request->headers->set('X-Inertia', 'true');
        $request->headers->set('X-Inertia-Partial-Component', 'Admin/Hebergement/Reporting/Index');
        $request->headers->set('X-Inertia-Partial-Data', 'filters,campagnes');
        $request->setUserResolver(fn ($guard = null) => auth('admin')->user());
        $this->app->instance('request', $request);
        $props = app()->call([app(\App\Http\Controllers\admin\immobilier\ReportingHebergementController::class), 'index'], ['request' => $request, 'module' => 'finances'])->getData(true)['props'];

        $this->assertSame('c26', $props['filters']['campagne']);
        $this->assertSame(['c26', 'c25'], array_column($props['campagnes'], 'id'));
    }
}
