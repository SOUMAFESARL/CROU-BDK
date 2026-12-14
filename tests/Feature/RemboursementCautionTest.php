<?php

namespace Tests\Feature;

use App\Http\Controllers\admin\immobilier\depart_etat_des_lieux\DepartEtatDesLieuxController;
use App\Http\Controllers\admin\immobilier\vie_residentielle\RemboursementCautionController as AdminController;
use App\Http\Controllers\etudiant\RemboursementCautionController as EtudiantController;
use App\Http\Services\RemboursementCautionService;
use App\Models\ConfigApp;
use App\Models\Etudiant;
use App\Models\RemboursementCaution;
use App\Models\User;
use App\Repositories\Interfaces\ConfigAppRepositoryInterface;
use App\Services\EtudiantRemboursementCaution;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** Remboursement de la caution au départ : demande de l'étudiant, calcul, validation, versement, reçu et liste admin. */
class RemboursementCautionTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');
        $this->mock(ConfigAppRepositoryInterface::class)->shouldReceive('getConfig')->andReturn(new ConfigApp);

        Schema::create('cite', function (Blueprint $t) {
            $t->string('id_cite')->primary();
            $t->string('name');
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('batiment', function (Blueprint $t) {
            $t->string('id_batiment')->primary();
            $t->string('cite_id');
            $t->string('name');
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('chambre', function (Blueprint $t) {
            $t->string('id_chambre')->primary();
            $t->string('cite_id');
            $t->string('batiment_id');
            $t->string('numero_chambre');
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('etudiants', function (Blueprint $t) {
            $t->string('nom')->nullable();
            $t->string('prenoms')->nullable();
            $t->string('id_etudiant')->primary();
            $t->string('name');
            $t->string('matricule')->nullable();
            $t->string('telephone1')->nullable();
            $t->string('email1')->nullable();
            $t->string('civilite_id')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('paiements', function (Blueprint $t) {
            $t->string('id_paiement')->primary();
            foreach (['numero_paiement', 'resident_id', 'contrat_id', 'chambre_id', 'batiment_id', 'cite_id', 'loyer_id', 'type_paiement', 'methode_paiement', 'reference_transaction', 'statut_paiement', 'devise', 'notes', 'created_by', 'updated_by', 'deleted_by', 'encaissement_id'] as $colonne) {
                $t->string($colonne)->nullable();
            }
            $t->text('mois')->nullable();
            $t->decimal('montant', 12, 2);
            $t->decimal('montant_du', 12, 2)->nullable();
            $t->dateTime('date_paiement')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('cautions', function (Blueprint $t) {
            $t->string('id_caution')->primary();
            $t->string('resident_id');
            $t->decimal('montant_initial', 12, 2)->default(0);
            $t->decimal('montant_retenu', 12, 2)->default(0);
            $t->decimal('montant_restitue', 12, 2)->default(0);
            $t->string('statut')->nullable();
            $t->string('paiement_restitution_id')->nullable();
            $t->date('date_encaissement')->nullable();
            $t->date('date_restitution')->nullable();
            $t->string('updated_by')->nullable();
            $t->timestamps();
        });
        (require database_path('migrations/2026_08_10_000001_create_sanctions_tables.php'))->up();
        (require database_path('migrations/2026_08_10_000005_create_departure_requests_and_settlements.php'))->up();
        (require database_path('migrations/2026_08_31_000010_complete_departure_workflow.php'))->up();
        (require database_path('migrations/2026_12_14_000001_create_remboursements_caution_table.php'))->up();

        DB::table('cite')->insert(['id_cite' => 'c1', 'name' => 'Cité Bondoukou']);
        DB::table('batiment')->insert(['id_batiment' => 'b1', 'cite_id' => 'c1', 'name' => 'Bâtiment A']);
        DB::table('chambre')->insert(['id_chambre' => 'ch1', 'cite_id' => 'c1', 'batiment_id' => 'b1', 'numero_chambre' => 'A-12']);
        DB::table('etudiants')->insert([
            ['id_etudiant' => 'e1', 'name' => 'Awa Koné', 'matricule' => 'M001', 'telephone1' => '0700000001'],
            ['id_etudiant' => 'e2', 'name' => 'Yao Kouassi', 'matricule' => 'M002', 'telephone1' => null],
        ]);
        // Caution de 20 000 versée par chacun.
        foreach (['e1', 'e2'] as $etudiant) {
            DB::table('paiements')->insert(['id_paiement' => 'p-'.$etudiant, 'resident_id' => $etudiant, 'type_paiement' => 'caution', 'statut_paiement' => 'valide', 'montant' => 20000, 'methode_paiement' => 'especes']);
        }
        DB::table('departure_requests')->insert([
            ['id_demande_sortie' => 'r1', 'etudiant_id' => 'e1', 'assignation_id' => 'a1', 'chambre_id' => 'ch1', 'date_demande' => '2026-11-01', 'date_sortie_prevue' => '2026-12-01', 'motif' => 'fin_etudes', 'statut' => 'en_attente', 'decision' => 'approuvee'],
            ['id_demande_sortie' => 'r2', 'etudiant_id' => 'e2', 'assignation_id' => 'a2', 'chambre_id' => 'ch1', 'date_demande' => '2026-10-01', 'date_sortie_prevue' => '2026-11-01', 'motif' => 'stage', 'statut' => 'cloturee', 'decision' => 'approuvee'],
        ]);
        // Séjour de e2 déjà clôturé : 5 000 de pénalité de préavis, 15 000 à restituer.
        $this->decompte('s2', 'r2', 'e2', 20000, 5000);

        $this->actingAs(new User(['id_user' => 'admin', 'name' => 'Agent caisse', 'role_id' => 1]), 'admin');
    }

    private function decompte(string $id, string $demande, string $etudiant, float $caution, float $retenues): void
    {
        DB::table('departure_settlements')->insert([
            'id_decompte' => $id, 'demande_sortie_id' => $demande, 'etat_des_lieux_id' => 'edl-'.$id, 'etudiant_id' => $etudiant, 'chambre_id' => 'ch1',
            'preavis_requis_jours' => 30, 'preavis_effectif_jours' => 10, 'penalite_preavis' => $retenues, 'total_retenues' => $retenues,
            'impute_caution' => min($caution, $retenues), 'caution_disponible' => $caution, 'caution_a_restituer' => max(0, $caution - $retenues),
            'solde_debiteur' => max(0, $retenues - $caution), 'created_at' => now()->subDays(2), 'updated_at' => now()->subDays(2),
        ]);
    }

    private function etudiant(string $id): Etudiant
    {
        $etudiant = Etudiant::findOrFail($id);
        Auth::guard('etudiant')->setUser($etudiant);

        return $etudiant;
    }

    private function demander(string $etudiant, array $donnees): mixed
    {
        $this->etudiant($etudiant);
        $request = Request::create('/etudiant/remboursement-caution', 'POST', $donnees + ['certification' => 1]);
        $this->app->instance('request', $request);

        return app()->call([app(EtudiantController::class), 'store'], ['request' => $request]);
    }

    private function admin(string $methode, string $id, array $donnees = []): mixed
    {
        $request = Request::create('/admin/gestion-hebergement/paiements/remboursements-caution', 'POST', $donnees);
        $request->setUserResolver(fn () => auth('admin')->user());
        $this->app->instance('request', $request);

        return app()->call([app(AdminController::class), $methode], ['request' => $request, 'id' => $id]);
    }

    private function page(array $query = []): array
    {
        $request = Request::create('/admin/gestion-hebergement/paiements/remboursements-caution', 'GET', $query);
        $request->headers->set('X-Inertia', 'true');
        $request->setUserResolver(fn () => auth('admin')->user());
        $this->app->instance('request', $request);

        $page = app()->call([app(AdminController::class), 'index'], ['request' => $request])->toResponse($request)->getData(true);
        $this->assertSame('Admin/Hebergement/Paiements/RemboursementsCaution', $page['component']);

        return $page['props'];
    }

    private function erreur(callable $action): array
    {
        try {
            $action();
        } catch (ValidationException $e) {
            return $e->errors();
        }
        $this->fail('Une erreur de validation était attendue.');
    }

    public function test_circuit_complet_de_la_demande_au_recu(): void
    {
        // Demande déposée avant l'état des lieux : le montant n'est pas encore connu.
        $this->demander('e1', ['mode_versement' => 'orange_money', 'telephone_versement' => '+225 07 00 00 00 09', 'titulaire' => 'Awa Koné']);
        $dossier = RemboursementCaution::where('etudiant_id', 'e1')->firstOrFail();
        $this->assertSame(RemboursementCaution::DEMANDE, $dossier->statut);
        $this->assertSame('0700000009', $dossier->telephone_versement);
        $this->assertNull($dossier->montantDu());

        // L'état des lieux de sortie établit le décompte : 2 500 de retenues sur 20 000.
        $this->decompte('s1', 'r1', 'e1', 20000, 2500);
        app(RemboursementCautionService::class)->synchroniser();
        $dossier->refresh();
        $this->assertSame(RemboursementCaution::A_VERIFIER, $dossier->statut);
        $this->assertSame(17500.0, $dossier->montantDu());

        // Le versement exige la validation préalable.
        $this->assertArrayHasKey('remboursement', $this->erreur(fn () => $this->admin('verser', $dossier->getKey(), ['mode_reglement' => 'orange_money', 'reference_versement' => 'OM-1', 'date_versement' => today()->toDateString()])));

        $this->admin('valider', $dossier->getKey(), ['commentaire' => 'Retenues vérifiées']);
        $this->assertSame(RemboursementCaution::VALIDE, $dossier->refresh()->statut);

        $this->admin('verser', $dossier->getKey(), ['mode_reglement' => 'orange_money', 'reference_versement' => 'OM-1', 'date_versement' => today()->toDateString()]);
        $dossier->refresh();
        $this->assertSame(RemboursementCaution::VERSE, $dossier->statut);
        $this->assertSame(17500.0, (float) $dossier->montant_verse);

        // Paiement « remboursé » et décompte soldé, comme l'ancienne restitution des Départs.
        $paiement = DB::table('paiements')->where('statut_paiement', 'rembourse')->first();
        $this->assertSame('e1', $paiement->resident_id);
        $this->assertSame(17500.0, (float) $paiement->montant);
        $this->assertSame('OM-1', $paiement->reference_transaction);
        $decompte = DB::table('departure_settlements')->where('id_decompte', 's1')->first();
        $this->assertSame(17500.0, (float) $decompte->caution_restituee);
        $this->assertNotNull($decompte->date_restitution);
        $this->assertSame(['demande', 'calcul', 'valide', 'verse'], array_column($dossier->historique, 'etape'));

        // L'étudiant suit le calcul et télécharge son reçu.
        $props = app(EtudiantRemboursementCaution::class)->props($this->etudiant('e1'));
        $this->assertSame('verse', $props['dossier']['statut']['code']);
        $this->assertSame(['fait', 'fait', 'fait', 'fait'], array_column($props['dossier']['etapes'], 'etat'));
        $this->assertNotNull($props['dossier']['calcul']['preavis']);
        $this->assertNull($props['formulaire']);
        $this->assertStringEndsWith('/remboursement-caution/'.$dossier->getKey().'/recu', $props['dossier']['urls']['recu']);

        $reponse = app(EtudiantController::class)->recu($dossier->getKey());
        $this->assertSame('application/pdf', $reponse->headers->get('Content-Type'));
    }

    public function test_coordonnees_exigees_selon_le_mode(): void
    {
        $this->assertArrayHasKey('telephone_versement', $this->erreur(fn () => $this->demander('e1', ['mode_versement' => 'mtn_money', 'titulaire' => 'Awa'])));
        $erreurs = $this->erreur(fn () => $this->demander('e1', ['mode_versement' => 'virement', 'titulaire' => 'Awa', 'rib' => 'ABC']));
        $this->assertArrayHasKey('banque', $erreurs);
        $this->assertArrayHasKey('rib', $erreurs);
        $this->assertArrayHasKey('certification', $this->erreur(fn () => $this->demander('e1', ['mode_versement' => 'especes', 'certification' => 0])));

        // Espèces : aucune coordonnée requise ; le RIB est normalisé pour un virement.
        $this->demander('e1', ['mode_versement' => 'virement', 'titulaire' => 'Awa Koné', 'banque' => 'SGCI', 'rib' => 'ci008 01234 012345678901 23']);
        $this->assertSame('CI0080123401234567890123', RemboursementCaution::firstOrFail()->rib);
    }

    public function test_une_seule_demande_par_sortie_et_nouvelle_demande_apres_rejet(): void
    {
        $this->demander('e1', ['mode_versement' => 'especes']);
        $this->assertArrayHasKey('remboursement', $this->erreur(fn () => $this->demander('e1', ['mode_versement' => 'especes'])));

        $dossier = RemboursementCaution::firstOrFail();
        $this->assertArrayHasKey('motif_rejet', $this->erreur(fn () => $this->admin('rejeter', $dossier->getKey())));
        $this->admin('rejeter', $dossier->getKey(), ['motif_rejet' => 'Présentez une pièce d’identité valide.']);
        $props = app(EtudiantRemboursementCaution::class)->props($this->etudiant('e1'));
        $this->assertSame('Présentez une pièce d’identité valide.', $props['dossier']['motifRejet']);
        $this->assertTrue($props['formulaire']['apresRejet']);

        $this->demander('e1', ['mode_versement' => 'moov_money', 'telephone_versement' => '0100000000', 'titulaire' => 'Awa Koné']);
        $dossier->refresh();
        $this->assertSame(RemboursementCaution::DEMANDE, $dossier->statut);
        $this->assertNull($dossier->motif_rejet);
        $this->assertSame(1, RemboursementCaution::count());
    }

    public function test_demande_refusee_sans_caution_due(): void
    {
        // Retenues supérieures à la caution : rien à rembourser.
        DB::table('departure_settlements')->where('id_decompte', 's2')->update(['caution_a_restituer' => 0, 'solde_debiteur' => 3000]);
        $this->assertArrayHasKey('remboursement', $this->erreur(fn () => $this->demander('e2', ['mode_versement' => 'especes'])));

        // Aucune sortie de chambre : la demande se fait au départ.
        DB::table('departure_requests')->where('id_demande_sortie', 'r1')->update(['statut' => 'annulee']);
        $props = app(EtudiantRemboursementCaution::class)->props($this->etudiant('e1'));
        $this->assertNull($props['formulaire']);
        $this->assertStringContainsString('demande de sortie', $props['message']);
    }

    public function test_liste_admin_avec_dossiers_ouverts_par_le_service_kpis_et_filtres(): void
    {
        $this->demander('e1', ['mode_versement' => 'especes']);

        // Onglet par défaut « Cautions versées » : un étudiant par ligne, avec son dernier dossier.
        $props = $this->page();
        $this->assertSame('cautions', $props['filters']['onglet']);
        $this->assertNull($props['remboursements']);
        $this->assertSame(['cautions' => 2, 'rembourses' => 0, 'demandes' => 1], $props['compteurs']);
        $etudiants = collect($props['etudiants']['data'])->keyBy('etudiant');
        $this->assertSame(20000.0, (float) $etudiants['Awa Koné']['caution']);
        $this->assertSame('demande', $etudiants['Awa Koné']['situation']['code']);
        // Le décompte de e2 (sans demande de l'étudiant) ouvre un dossier « à vérifier ».
        $yao = $etudiants['Yao Kouassi']['dossier'];
        $this->assertSame('a_verifier', $yao['statut']);
        $this->assertSame('administration', $yao['origine']);
        $this->assertSame(15000.0, (float) $yao['montant']);
        $this->assertNotNull($yao['urls']['valider']);
        $this->assertNull($yao['urls']['verser']);
        // KPI de l'onglet « Cautions versées » : en étudiants, comme la liste.
        $this->assertSame(2, $props['kpis']['etudiants']);
        $this->assertSame(0, $props['kpis']['sans_dossier']);
        $this->assertSame(2, $props['kpis']['en_cours']);
        $this->assertSame(15000.0, (float) $props['kpis']['montant_du']);
        $this->assertSame(0, $props['kpis']['rembourses']);
        $this->assertCount(1, $this->page(['statut' => 'a_verifier'])['etudiants']['data']);
        $this->assertCount(1, $this->page(['recherche' => 'M001'])['etudiants']['data']);
        DB::table('etudiants')->insert(['id_etudiant' => 'e3', 'name' => 'Ama Diallo']);
        DB::table('paiements')->insert(['id_paiement' => 'p-e3', 'resident_id' => 'e3', 'type_paiement' => 'caution', 'statut_paiement' => 'valide', 'montant' => 20000, 'methode_paiement' => 'especes']);
        $this->assertSame(['Ama Diallo'], collect($this->page(['statut' => 'sans_dossier'])['etudiants']['data'])->pluck('etudiant')->all());

        // Onglet « Demandes des étudiants » : seul le dossier où l'étudiant a déposé sa demande.
        $demandes = $this->page(['onglet' => 'demandes']);
        $this->assertNull($demandes['etudiants']);
        $this->assertSame(['Awa Koné'], collect($demandes['remboursements']['data'])->pluck('etudiant')->all());
        $this->assertSame('demande', $demandes['remboursements']['data'][0]['statut']);
        $this->assertNull($demandes['remboursements']['data'][0]['montant']);
        $this->assertCount(0, $this->page(['onglet' => 'demandes', 'statut' => 'a_verifier'])['remboursements']['data']);
        // KPI de l'onglet « Demandes des étudiants » : seuls les dossiers déposés par les étudiants.
        $this->assertSame(1, $demandes['kpis']['en_attente_edl']);
        $this->assertSame(0, $demandes['kpis']['a_traiter']);
        $this->assertSame(0.0, (float) $demandes['kpis']['montant_du']);

        // Onglet « Cautions remboursées » : vide tant qu'aucun versement n'est fait.
        $this->assertCount(0, $this->page(['onglet' => 'rembourses'])['remboursements']['data']);
        $dossier = RemboursementCaution::where('etudiant_id', 'e2')->firstOrFail();
        $this->admin('valider', $dossier->id_remboursement);
        $this->admin('verser', $dossier->id_remboursement, ['mode_reglement' => 'especes', 'date_versement' => now()->toDateString()]);
        $rembourses = $this->page(['onglet' => 'rembourses']);
        $this->assertSame(['Yao Kouassi'], collect($rembourses['remboursements']['data'])->pluck('etudiant')->all());
        $this->assertSame([], $rembourses['statuts']);
        // KPI de l'onglet « Cautions remboursées » : montant versé, retenues déduites, délai de versement.
        $this->assertSame(15000.0, (float) $rembourses['kpis']['verse']);
        $this->assertSame(1, $rembourses['kpis']['nombre_mois']);
        $this->assertSame(0, $rembourses['kpis']['hors_delai']);
        $this->assertSame(1, $this->page()['kpis']['rembourses']);
        // Synchronisation idempotente.
        $this->assertSame(2, RemboursementCaution::count());
    }

    public function test_l_etudiant_complete_un_dossier_ouvert_par_le_service(): void
    {
        app(RemboursementCautionService::class)->synchroniser();
        $props = app(EtudiantRemboursementCaution::class)->props($this->etudiant('e2'));
        $this->assertSame('a_verifier', $props['dossier']['statut']['code']);
        $this->assertTrue($props['formulaire']['completer']);

        $this->demander('e2', ['mode_versement' => 'mtn_money', 'telephone_versement' => '0500000000', 'titulaire' => 'Yao Kouassi']);
        $dossier = RemboursementCaution::where('etudiant_id', 'e2')->firstOrFail();
        // L'étape et l'origine sont conservées ; seules les coordonnées sont ajoutées.
        $this->assertSame(RemboursementCaution::A_VERIFIER, $dossier->statut);
        $this->assertSame('administration', $dossier->origine);
        $this->assertSame('mtn_money', $dossier->mode_versement);
        $this->assertNull(app(EtudiantRemboursementCaution::class)->props($this->etudiant('e2'))['formulaire']);
        $this->assertArrayHasKey('remboursement', $this->erreur(fn () => $this->demander('e2', ['mode_versement' => 'especes'])));
    }

    public function test_restitution_depuis_les_departs_solde_le_dossier(): void
    {
        $request = Request::create('/admin/gestion-hebergement/depart-etat-des-lieux', 'POST', ['methode_paiement' => 'especes']);
        $request->setUserResolver(fn () => auth('admin')->user());
        $this->app->instance('request', $request);
        app()->call([app(DepartEtatDesLieuxController::class), 'restituerCaution'], ['request' => $request, 'id' => 's2']);

        $dossier = RemboursementCaution::where('decompte_id', 's2')->firstOrFail();
        $this->assertSame(RemboursementCaution::VERSE, $dossier->statut);
        $this->assertSame(15000.0, (float) $dossier->montant_verse);
        $this->assertSame(1, DB::table('paiements')->where('statut_paiement', 'rembourse')->count());
    }
}
