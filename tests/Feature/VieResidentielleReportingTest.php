<?php

namespace Tests\Feature;

use App\Http\Controllers\admin\immobilier\ReportingHebergementController;
use App\Models\User;
use App\Services\HousingReportingService;
use App\Services\VieResidentielleReportingService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** Onglets de « Vie résidentielle » : indicateurs et listes détaillées. */
class VieResidentielleReportingTest extends TestCase
{
    private const PERIODE = ['2026-09-01', '2026-09-25 23:59:59'];

    private User $agent;

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');
        $this->travelTo(now()->setDate(2026, 9, 25)->startOfDay());
        $this->agent = new User(['role_id' => 1]);
        $this->actingAs($this->agent, 'admin');

        $tables = [
            'cite' => ['id_cite', 'name', 'deleted_at'],
            'chambre' => ['id_chambre', 'cite_id', 'numero_chambre', 'deleted_at'],
            'etudiants' => ['id_etudiant', 'name', 'matricule', 'deleted_at'],
            'equipement' => ['equipement_id', 'name', 'deleted_at'],
            'ordres_travail' => ['etudiant_id', 'id_ordres_travail', 'numero_ot', 'titre', 'cite_id', 'chambre_id', 'equipement_id', 'categorie', 'type_intervention',
                'priorite', 'statut', 'cout_reel', 'date_echeance', 'date_resolution', 'created_at', 'deleted_at'],
            'etat_des_lieux' => ['etat_des_lieux_id', 'date_etat', 'id_etudiant', 'id_cite', 'id_chambre', 'type_etat', 'signature_crou', 'signature_etudiant'],
            'departure_requests' => ['id_demande_sortie', 'etudiant_id', 'chambre_id', 'date_demande', 'date_sortie_prevue', 'motif', 'statut', 'decision', 'sanction_id'],
            'disciplinary_reports' => ['id_rapport', 'numero_rapport', 'etudiant_id', 'cite_id', 'chambre_id', 'date_incident', 'nature', 'gravite', 'statut', 'confidentiel', 'transmis_at', 'decision_at'],
            'sanctions' => ['id_sanction', 'rapport_id', 'cite_id', 'type', 'statut', 'date_decision'],
            'annonce_lectures' => ['annonce_id', 'etudiant_id'],
            'annonces' => ['id_annonce', 'titre', 'canaux', 'audience', 'statut', 'vues', 'created_at', 'deleted_at'],
        ];
        foreach ($tables as $table => $colonnes) {
            Schema::create($table, function (Blueprint $t) use ($colonnes) {
                foreach ($colonnes as $colonne) {
                    $t->string($colonne)->nullable();
                }
            });
        }
        DB::table('cite')->insert([['id_cite' => 'A', 'name' => 'Cité A'], ['id_cite' => 'B', 'name' => 'Cité B']]);
        DB::table('chambre')->insert([['id_chambre' => 'r1', 'cite_id' => 'A', 'numero_chambre' => '101'], ['id_chambre' => 'r2', 'cite_id' => 'B', 'numero_chambre' => '201']]);
        DB::table('etudiants')->insert([['id_etudiant' => 'e1', 'name' => 'KONE Awa', 'matricule' => 'M1'], ['id_etudiant' => 'e2', 'name' => 'YAO Koffi', 'matricule' => 'M2']]);
        $edl = ['date_etat' => '2026-09-10', 'id_etudiant' => 'e1', 'id_cite' => 'A', 'id_chambre' => 'r1',
            'type_etat' => 'entree', 'signature_crou' => null, 'signature_etudiant' => 'signature étudiant'];
        DB::table('etat_des_lieux')->insert([
            ['etat_des_lieux_id' => 'entree1'] + $edl,
            ['etat_des_lieux_id' => 'sortie1', 'type_etat' => 'sortie', 'signature_crou' => 'signature admin', 'signature_etudiant' => null] + $edl,
            ['etat_des_lieux_id' => 'entree2', 'id_etudiant' => 'e2', 'id_cite' => 'B', 'id_chambre' => 'r2', 'signature_crou' => '  '] + $edl,
            ['etat_des_lieux_id' => 'ancienne', 'date_etat' => '2026-08-10'] + $edl,
        ]);
        $ot = ['etudiant_id' => null, 'titre' => 'Fuite', 'cite_id' => 'A', 'chambre_id' => 'r1', 'categorie' => 'plomberie', 'type_intervention' => 'corrective', 'priorite' => 'critique',
            'statut' => 'en_cours', 'cout_reel' => null, 'date_echeance' => '2026-09-20', 'date_resolution' => null, 'created_at' => '2026-09-10 08:00:00', 'deleted_at' => null];
        DB::table('ordres_travail')->insert([
            ['id_ordres_travail' => 'o1', 'etudiant_id' => 'e1', 'numero_ot' => 'OT-1'] + $ot,
            ['id_ordres_travail' => 'o2', 'numero_ot' => 'OT-2', 'titre' => 'Prise', 'cite_id' => 'B', 'chambre_id' => 'r2', 'categorie' => 'electricite', 'statut' => 'termine',
                'cout_reel' => '5000', 'date_resolution' => '2026-09-13 08:00:00', 'priorite' => 'faible'] + $ot,
            ['id_ordres_travail' => 'o3', 'numero_ot' => 'OT-3', 'deleted_at' => '2026-09-11'] + $ot,
            ['id_ordres_travail' => 'o4', 'numero_ot' => 'OT-4', 'created_at' => '2026-08-10 08:00:00'] + $ot,
        ]);
        $sortie = ['etudiant_id' => 'e1', 'chambre_id' => 'r1', 'date_demande' => '2026-09-05', 'date_sortie_prevue' => '2026-10-10', 'motif' => 'stage', 'statut' => 'en_attente', 'decision' => null];
        DB::table('departure_requests')->insert([
            ['id_demande_sortie' => 'traiter'] + $sortie,
            // Déposée avant la période, sortie approuvée encore à faire : toujours dans la liste.
            ['id_demande_sortie' => 'retard', 'date_demande' => '2026-07-01', 'date_sortie_prevue' => '2026-09-01', 'decision' => 'approuvee', 'etudiant_id' => 'e2'] + $sortie,
            ['id_demande_sortie' => 'avenir', 'decision' => 'approuvee', 'motif' => 'Stage professionnel'] + $sortie,
            ['id_demande_sortie' => 'close', 'statut' => 'cloturee', 'decision' => 'approuvee'] + $sortie,
            ['id_demande_sortie' => 'ancienne', 'date_demande' => '2026-07-01', 'statut' => 'cloturee', 'decision' => 'approuvee'] + $sortie,
        ]);
        $rapport = ['etudiant_id' => 'e1', 'cite_id' => 'A', 'chambre_id' => 'r1', 'date_incident' => '2026-09-08 20:00:00', 'gravite' => 'grave', 'statut' => 'decision_prise',
            'confidentiel' => '0', 'transmis_at' => '2026-09-09 08:00:00', 'decision_at' => '2026-09-11 08:00:00'];
        DB::table('disciplinary_reports')->insert([
            ['id_rapport' => 'i1', 'numero_rapport' => 'RDI-1', 'nature' => 'violence'] + $rapport,
            ['id_rapport' => 'i2', 'numero_rapport' => 'RDI-2', 'nature' => 'Violence ou menace', 'gravite' => 'faible', 'statut' => 'transmis', 'confidentiel' => '1', 'decision_at' => null] + $rapport,
            ['id_rapport' => 'i3', 'numero_rapport' => 'RDI-3', 'nature' => 'vol', 'statut' => 'transmis', 'decision_at' => null] + $rapport,
        ]);
        DB::table('sanctions')->insert(['id_sanction' => 's1', 'rapport_id' => 'i1', 'cite_id' => 'A', 'type' => 'blame', 'statut' => 'active', 'date_decision' => '2026-09-11']);
        DB::table('annonces')->insert([
            ['id_annonce' => 'a1', 'titre' => 'Coupure d’eau', 'canaux' => '["flux","sms"]', 'audience' => 'all', 'statut' => 'publie', 'vues' => '0', 'created_at' => '2026-09-10', 'deleted_at' => null],
            ['id_annonce' => 'a2', 'titre' => 'Réunion', 'canaux' => '["flux"]', 'audience' => 'cite', 'statut' => 'brouillon', 'vues' => '0', 'created_at' => '2026-09-12', 'deleted_at' => null],
        ]);
    }

    /** Deux étudiants ont ouvert a1 ; la lecture d'une annonce hors période ne compte pas. */
    private function lectures(): void
    {
        DB::table('annonce_lectures')->insert([['annonce_id' => 'a1', 'etudiant_id' => 'e1'], ['annonce_id' => 'a1', 'etudiant_id' => 'e2'], ['annonce_id' => 'ancienne', 'etudiant_id' => 'e1']]);
    }

    private function props(string $onglet, array $entree = []): array
    {
        return app(VieResidentielleReportingService::class)->props($onglet, $entree + ['onglet' => $onglet], self::PERIODE, null, $this->agent, ['periode' => 'month']);
    }

    private function ids(string $onglet, array $entree = []): array
    {
        return collect($this->props($onglet, $entree)['liste']->items())->pluck('id')->all();
    }

    public function test_work_orders_list_follows_the_period_and_its_filters(): void
    {
        $this->assertSame(['o1', 'o2'], $this->ids('maintenance'));
        $this->assertSame(['o1'], $this->ids('maintenance', ['origine' => 'etudiant']));
        $this->assertSame(['o2'], $this->ids('maintenance', ['origine' => 'administration']));
        $this->assertStringContainsString('origine=etudiant', $this->props('maintenance', ['origine' => 'etudiant'])['exports']['pdf']);
        $this->assertSame(['o2'], $this->ids('maintenance', ['statut' => 'Terminé']));
        $this->assertSame(['o2'], $this->ids('maintenance', ['residence' => 'B']));
        $this->assertSame(['o1'], $this->ids('maintenance', ['recherche' => 'fuite 101']));
        $this->assertSame([], $this->ids('maintenance', ['recherche' => '%']));
        $this->assertSame(['o1', 'o2'], $this->ids('maintenance', ['statut' => 'inconnu', 'residence' => 'Z']));
        // Les filtres d'un autre onglet ne s'appliquent pas.
        $this->assertSame(['o1', 'o2'], $this->ids('maintenance', ['onglet' => 'departs', 'statut' => 'Terminé']));
        $props = $this->props('maintenance', ['statut' => 'Terminé']);
        $this->assertStringContainsString('periode=month', $props['exports']['pdf']);
        $this->assertStringContainsString('onglet=maintenance', $props['liste']->url(1));
    }

    public function test_inspections_list_separates_types_and_administrative_signatures(): void
    {
        $base = ['onglet' => 'departs'];
        $this->assertSame(['entree1', 'entree2', 'sortie1'], $this->ids('etats-lieux', $base));
        $this->assertSame(['entree1', 'entree2'], $this->ids('etats-lieux', $base + ['edl_validation' => 'attente']));
        $this->assertSame(['entree2'], $this->ids('etats-lieux', $base + ['edl_residence' => 'B']));
        $this->assertSame(['entree1'], $this->ids('etats-lieux', $base + ['edl_recherche' => 'M1 101', 'edl_type_etat' => 'Entrée']));
        $props = $this->props('etats-lieux', $base + ['edl_validation' => 'valide', 'recherche' => 'autre', 'page' => '3']);
        $this->assertSame('sortie1', $props['liste']->items()[0]['id']);
        $this->assertStringContainsString('onglet=departs', $props['liste']->url(1));
        $this->assertStringContainsString('edl_page=1', $props['liste']->url(1));
        $this->assertStringContainsString('validation=valide', $props['exports']['pdf']);
        $export = app(VieResidentielleReportingService::class)->export('etats-lieux', ['validation' => 'valide'], self::PERIODE, null, $this->agent);
        $this->assertSame([['10/09/2026', 'KONE Awa (M1)', 'Chambre 101 (Cité A)', 'Sortie', 'Validé']], $export['lignes']);
    }

    public function test_departures_list_keeps_pending_exits_and_shows_their_real_situation(): void
    {
        $this->assertEqualsCanonicalizing(['traiter', 'retard', 'avenir', 'close'], $this->ids('departs'));
        $this->assertSame('retard', $this->ids('departs')[0]);
        foreach (['a_traiter' => 'traiter', 'en_retard' => 'retard', 'a_venir' => 'avenir', 'cloturee' => 'close'] as $situation => $id) {
            $this->assertSame([$id], $this->ids('departs', ['situation' => $situation]));
        }
        // Motif enregistré par code ou par libellé : un seul choix, qui retient les deux.
        $motifs = collect($this->props('departs')['choix'])->firstWhere('cle', 'motif')['options'];
        $this->assertSame(['Stage professionnel'], array_column($motifs, 'name'));
        $this->assertCount(4, $this->ids('departs', ['motif' => 'Stage professionnel']));
        $this->assertSame(['retard'], $this->ids('departs', ['recherche' => 'yao']));
    }

    public function test_incidents_list_and_exports(): void
    {
        $this->assertSame(['i1', 'i2'], $this->ids('discipline', ['nature' => 'Violence ou menace']));
        $this->assertSame(['i1'], $this->ids('discipline', ['gravite' => 'Grave', 'statut' => 'Décision prise']));
        $export = app(VieResidentielleReportingService::class)->export('discipline', ['nature' => 'Violence ou menace'], self::PERIODE, null, $this->agent);
        $this->assertSame(['08/09/2026', 'Violence ou menace (RDI-1)', 'KONE Awa (M1)', 'Chambre 101 (Cité A)', 'Grave', 'Décision prise', 'Blâme'], $export['lignes'][0]);
        $this->assertSame('Violence ou menace (RDI-2 · Confidentiel)', $export['lignes'][1][1]);
        $this->assertSame('Type d’incident : Violence ou menace', $export['precisions']);
        // « Liste des annonces » retirée : l'onglet Annonces n'a que ses indicateurs.
        $this->assertFalse(app(VieResidentielleReportingService::class)->disponible('annonces', $this->agent));
        foreach (array_keys(VieResidentielleReportingService::DROITS) as $onglet) {
            $export = app(VieResidentielleReportingService::class)->export($onglet, [], self::PERIODE, null, $this->agent);
            $this->assertCount(count($export['entetes']), $export['lignes'][0]);
            $this->assertSame(96, array_sum($export['largeurs']));
        }
    }

    public function test_tab_indicators(): void
    {
        $this->lectures();
        $sections = collect((new HousingReportingService)->reports('vie-cite', now()->startOfMonth(), now()->endOfDay(), null, $this->agent)['vie-cite']['sections'])->keyBy('tab');
        $this->assertSame(['overview', 'maintenance', 'departs', 'discipline', 'annonces'], $sections->keys()->all());
        $attendus = [
            'maintenance' => ['Interventions' => 2, 'Interventions en retard' => 1, 'Interventions ouvertes' => 1, 'OT résolus' => 1, 'Délai moyen de résolution (j)' => 3.0, 'Coût réel (F CFA)' => 5000.0],
            'departs' => ['Demandes de sortie' => 3, 'Sorties à réaliser' => 2, 'Sorties en retard' => 1, 'Demandes clôturées' => 1],
            'discipline' => ['Incidents signalés' => 3, 'Incidents à traiter' => 2, 'Incidents décidés' => 1, 'Incidents graves ou critiques' => 2, 'Délai moyen de décision (j)' => 2.0, 'Sanctions décidées' => 1],
            'annonces' => ['Annonces' => 2, 'Annonces publiées' => 1, 'Vues des annonces' => 2, 'Vues par annonce' => 1.0],
        ];
        foreach ($attendus as $onglet => $metriques) {
            foreach ($metriques as $cle => $valeur) {
                $this->assertEquals($valeur, $sections[$onglet]['metrics'][$cle] ?? null, "$onglet : $cle");
            }
        }
    }

    public function test_export_needs_the_permission_of_the_tab(): void
    {
        $agent = \Mockery::mock(User::class)->makePartial();
        $agent->shouldReceive('hasPermission')->andReturnUsing(fn ($droit) => in_array($droit, ['hebergement.reporting.view', 'hebergement.maintenance.view'], true));
        $listes = app(VieResidentielleReportingService::class);
        $this->assertTrue($listes->disponible('maintenance', $agent));
        $this->assertFalse($listes->disponible('discipline', $agent));
        $this->assertFalse($listes->disponible('etats-lieux', $agent));
        $request = Request::create('/');
        $request->setUserResolver(fn () => $agent);
        $this->expectException(\Symfony\Component\HttpKernel\Exception\HttpException::class);
        app(ReportingHebergementController::class)->exporterVieCite($request, new HousingReportingService, $listes, 'discipline', 'excel');
    }
}
