<?php

namespace Tests\Feature;

use App\Http\Controllers\admin\immobilier\depart_etat_des_lieux\DepartEtatDesLieuxController;
use App\Http\Controllers\admin\immobilier\vie_residentielle\RemboursementCautionController as AdminController;
use App\Http\Controllers\etudiant\RemboursementCautionController as EtudiantController;
use App\Http\Services\CautionResident;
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
            $t->tinyInteger('statut')->nullable()->default(1);
            $t->timestamps();
            $t->softDeletes();
        });
        (require database_path('migrations/2026_12_30_000001_add_motif_suspension_to_etudiants.php'))->up();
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
        // Séjours : une réadmission confirmée après la sortie reporte la caution non remboursée.
        Schema::create('assignation_chambres', function (Blueprint $t) {
            $t->string('id_assignation')->primary();
            foreach (['etudiant_id', 'chambre_id', 'campagne_id', 'statut'] as $colonne) {
                $t->string($colonne)->nullable();
            }
            $t->timestamp('date_assignation')->nullable();
            $t->timestamp('date_fin')->nullable();
            $t->timestamps();
        });
        // Le dossier de remboursement n'est ouvert qu'après la signature de la sortie par l'étudiant.
        Schema::create('etat_des_lieux', function (Blueprint $t) {
            $t->string('etat_des_lieux_id')->primary();
            foreach (['id_cite', 'id_batiment', 'id_chambre', 'id_etudiant', 'type_etat', 'signature_crou', 'signature_etudiant'] as $colonne) {
                $t->string($colonne)->nullable();
            }
            $t->dateTime('date_etat')->nullable();
            $t->timestamps();
        });
        (require database_path('migrations/2026_08_10_000001_create_sanctions_tables.php'))->up();
        (require database_path('migrations/2026_08_10_000005_create_departure_requests_and_settlements.php'))->up();
        (require database_path('migrations/2026_08_31_000010_complete_departure_workflow.php'))->up();
        (require database_path('migrations/2026_12_14_000003_supprimer_penalite_preavis.php'))->up();
        (require database_path('migrations/2026_12_14_000001_create_remboursements_caution_table.php'))->up();
        (require database_path('migrations/2026_12_14_000005_add_date_confirmation_remboursements_caution.php'))->up();
        (require database_path('migrations/2026_12_30_000002_add_campagne_cloturee_to_departure_requests.php'))->up();
        Schema::table('departure_requests', fn (Blueprint $t) => $t->string('sanction_id', 150)->nullable());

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
        // Séjour de e2 déjà clôturé : 5 000 de retenues pour dégradations, 15 000 à restituer.
        $this->decompte('s2', 'r2', 'e2', 20000, 5000);

        $this->actingAs(new User(['id_user' => 'admin', 'name' => 'Agent caisse', 'role_id' => 1]), 'admin');
    }

    /** Décompte de sortie et son état des lieux, signé ou non par l'étudiant. */
    private function decompte(string $id, string $demande, string $etudiant, float $caution, float $retenues, bool $signe = true): void
    {
        DB::table('etat_des_lieux')->insert([
            'etat_des_lieux_id' => 'edl-'.$id, 'id_cite' => 'c1', 'id_batiment' => 'b1', 'id_chambre' => 'ch1', 'id_etudiant' => $etudiant, 'type_etat' => 'sortie',
            'signature_crou' => 'signatures/crou.png', 'signature_etudiant' => $signe ? 'signatures/'.$etudiant.'.png' : null,
        ]);
        DB::table('departure_settlements')->insert([
            'id_decompte' => $id, 'demande_sortie_id' => $demande, 'etat_des_lieux_id' => 'edl-'.$id, 'etudiant_id' => $etudiant, 'chambre_id' => 'ch1',
            'preavis_requis_jours' => 30, 'preavis_effectif_jours' => 10, 'total_retenues' => $retenues,
            'retenues_degradations' => json_encode($retenues > 0 ? [['piece' => 'Chambre', 'element' => 'Serrure', 'rule' => 'Serrure', 'amount' => $retenues]] : []),
            'impute_caution' => min($caution, $retenues), 'caution_disponible' => $caution, 'caution_a_restituer' => max(0, $caution - $retenues),
            'solde_debiteur' => max(0, $retenues - $caution), 'created_at' => now()->subDays(2), 'updated_at' => now()->subDays(2),
        ]);
    }

    private function signer(string $id): void
    {
        DB::table('etat_des_lieux')->where('etat_des_lieux_id', 'edl-'.$id)->update(['signature_etudiant' => 'signatures/etudiant.png']);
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

    /** Validation du remboursement par l'étudiant (après « Valider le remboursement » côté service). */
    private function valider(string $etudiant, string $id, array $donnees): mixed
    {
        $this->etudiant($etudiant);
        $request = Request::create('/etudiant/remboursement-caution/'.$id.'/valider', 'POST', $donnees + ['certification' => 1]);
        $this->app->instance('request', $request);

        return app()->call([app(EtudiantController::class), 'valider'], ['request' => $request, 'id' => $id]);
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
        // Aucune demande avant l'état des lieux de sortie.
        $this->assertStringContainsString('signé', $this->erreur(fn () => $this->demander('e1', []))['remboursement'][0]);

        // L'état des lieux de sortie établit le décompte (2 500 de retenues sur 20 000), mais l'étudiant ne l'a pas signé.
        $this->decompte('s1', 'r1', 'e1', 20000, 2500, signe: false);
        app(RemboursementCautionService::class)->synchroniser();
        $props = app(EtudiantRemboursementCaution::class)->props($this->etudiant('e1'));
        $this->assertNull($props['dossier']);
        $this->assertNull($props['formulaire']);
        $this->assertStringContainsString('Signez d’abord', $props['message']);
        $this->assertStringContainsString('Signez d’abord', $this->erreur(fn () => $this->demander('e1', []))['remboursement'][0]);
        $this->assertSame(0, RemboursementCaution::where('etudiant_id', 'e1')->count());

        // Sa signature ouvre le dossier.
        $this->signer('s1');
        app(RemboursementCautionService::class)->synchroniser();
        $dossier = RemboursementCaution::where('etudiant_id', 'e1')->firstOrFail();
        $this->assertSame(RemboursementCaution::A_VERIFIER, $dossier->statut);
        $this->assertSame(17500.0, $dossier->montantDu());

        // Le versement exige la validation préalable.
        $this->assertArrayHasKey('remboursement', $this->erreur(fn () => $this->admin('verser', $dossier->getKey(), ['mode_reglement' => 'orange_money', 'reference_versement' => 'OM-1', 'date_versement' => today()->toDateString()])));

        $this->admin('valider', $dossier->getKey(), ['commentaire' => 'Retenues vérifiées']);
        $this->assertSame(RemboursementCaution::A_CONFIRMER, $dossier->refresh()->statut);

        // L'étudiant doit valider à son tour : le versement est refusé avant, l'assistant est prérempli.
        $this->assertStringContainsString('étudiant', $this->erreur(fn () => $this->admin('verser', $dossier->getKey(), ['mode_reglement' => 'orange_money', 'reference_versement' => 'OM-1', 'date_versement' => today()->toDateString()]))['remboursement'][0]);
        $props = app(EtudiantRemboursementCaution::class)->props($this->etudiant('e1'));
        $this->assertSame('Non remboursé', $props['dossier']['statut']['libelle']);
        $this->assertArrayNotHasKey('modes', $props['validation']);
        $this->assertStringEndsWith('/remboursement-caution/'.$dossier->getKey().'/valider', $props['validation']['url']);
        $this->assertArrayHasKey('certification', $this->erreur(fn () => $this->valider('e1', $dossier->getKey(), ['mode_versement' => 'orange_money', 'telephone_versement' => '0700000009', 'titulaire' => 'Awa Koné', 'certification' => 0])));
        $this->valider('e1', $dossier->getKey(), ['mode_versement' => 'orange_money', 'telephone_versement' => '0700000009', 'titulaire' => 'Awa Koné']);
        $dossier->refresh();
        $this->assertSame(RemboursementCaution::VALIDE, $dossier->statut);
        $this->assertNotNull($dossier->date_confirmation);
        $this->assertArrayHasKey('remboursement', $this->erreur(fn () => $this->valider('e1', $dossier->getKey(), ['mode_versement' => 'especes'])));
        $this->assertNull(app(EtudiantRemboursementCaution::class)->props($this->etudiant('e1'))['validation']);

        $this->admin('verser', $dossier->getKey(), ['mode_reglement' => 'orange_money', 'reference_versement' => 'OM-1', 'date_versement' => today()->toDateString()]);
        $dossier->refresh();
        $this->assertSame(RemboursementCaution::VERSE, $dossier->statut);
        // Mode imposé par l'administration : espèces, quel que soit ce qui est envoyé.
        $this->assertSame('especes', $dossier->mode_reglement);
        $this->assertSame(17500.0, (float) $dossier->montant_verse);

        // Paiement « remboursé » et décompte soldé, comme l'ancienne restitution des Départs.
        $paiement = DB::table('paiements')->where('statut_paiement', 'rembourse')->first();
        $this->assertSame('e1', $paiement->resident_id);
        $this->assertSame(17500.0, (float) $paiement->montant);
        $this->assertSame('OM-1', $paiement->reference_transaction);
        $this->assertSame('especes', $paiement->methode_paiement);
        $decompte = DB::table('departure_settlements')->where('id_decompte', 's1')->first();
        $this->assertSame(17500.0, (float) $decompte->caution_restituee);
        $this->assertNotNull($decompte->date_restitution);
        $this->assertSame(['calcul', 'valide', 'confirme', 'verse'], array_column($dossier->historique, 'etape'));

        // L'étudiant suit le calcul et télécharge son reçu.
        $props = app(EtudiantRemboursementCaution::class)->props($this->etudiant('e1'));
        $this->assertSame('verse', $props['dossier']['statut']['code']);
        $this->assertSame('Remboursé', $props['dossier']['statut']['libelle']);
        $this->assertSame(['fait', 'fait', 'fait', 'fait', 'fait'], array_column($props['dossier']['etapes'], 'etat'));
        $this->assertArrayNotHasKey('preavis', $props['dossier']['calcul']);
        $this->assertNull($props['formulaire']);
        $this->assertStringEndsWith('/remboursement-caution/'.$dossier->getKey().'/recu', $props['dossier']['urls']['recu']);

        // Aperçu dans la page d'abord, téléchargement ensuite.
        $recu = fn (array $query = []) => app(EtudiantController::class)->recu(Request::create('/recu', 'GET', $query), $dossier->getKey());
        $this->assertStringStartsWith('inline', $recu()->headers->get('Content-Disposition'));
        $this->assertStringStartsWith('attachment', $recu(['telecharger' => 1])->headers->get('Content-Disposition'));
        $reponse = $recu();
        $this->assertSame('application/pdf', $reponse->headers->get('Content-Type'));
    }

    /** [statut du compte, motif de la suspension]. */
    private function compte(string $id): array
    {
        $etudiant = DB::table('etudiants')->where('id_etudiant', $id)->first();

        return [(int) $etudiant->statut, $etudiant->motif_suspension];
    }

    public function test_le_compte_est_suspendu_au_versement_de_la_caution_seulement(): void
    {
        $service = app(RemboursementCautionService::class);
        $service->synchroniser();
        $dossier = RemboursementCaution::where('etudiant_id', 'e2')->firstOrFail();
        $service->valider($dossier, 'Agent', 'admin');
        $service->confirmer($this->etudiant('e2'), $dossier, []);
        $this->assertSame([1, null], $this->compte('e2'));

        // Versement refusé : rien n'est enregistré, le compte reste actif.
        $this->erreur(fn () => $this->admin('verser', $dossier->getKey(), ['date_versement' => today()->addDay()->toDateString()]));
        $this->assertSame([1, null], $this->compte('e2'));

        $this->admin('verser', $dossier->getKey(), ['date_versement' => today()->toDateString()]);
        $this->assertSame([0, 'caution_remboursee'], $this->compte('e2'));
        $this->assertSame([1, null], $this->compte('e1'));

        // La session ouverte de l'étudiant est fermée à la requête suivante.
        $this->actingAs(Etudiant::findOrFail('e2'), 'etudiant');
        $requete = tap(Request::create('/etudiant/dashboard'))->setLaravelSession(app('session.store'));
        $reponse = (new \App\Http\Middleware\RedirectIfNotEtudiant)->handle($requete, fn () => response('ok'));
        $this->assertSame(302, $reponse->getStatusCode());
        $this->assertFalse(Auth::guard('etudiant')->check());

        // Compte réactivé par un agent : la synchronisation des dossiers ne le suspend pas de nouveau.
        DB::table('etudiants')->where('id_etudiant', 'e2')->update(['statut' => 1, 'motif_suspension' => null]);
        $service->synchroniser();
        $this->assertSame([1, null], $this->compte('e2'));
    }

    public function test_la_suspension_decidee_par_un_agent_est_conservee_au_versement(): void
    {
        DB::table('etudiants')->where('id_etudiant', 'e2')->update(['statut' => 0]);
        app(RemboursementCautionService::class)->verserDecompte(\App\Models\DepartureSettlement::findOrFail('s2'), 'Agent');

        $this->assertSame(RemboursementCaution::VERSE, RemboursementCaution::where('decompte_id', 's2')->value('statut'));
        $this->assertSame([0, null], $this->compte('e2'));
    }

    public function test_versement_toujours_en_especes_sans_coordonnees(): void
    {
        $this->decompte('s1', 'r1', 'e1', 20000, 0);
        $this->assertArrayHasKey('certification', $this->erreur(fn () => $this->demander('e1', ['certification' => 0])));

        // Coordonnées éventuellement envoyées ignorées : seules les observations sont gardées.
        $this->demander('e1', ['mode_versement' => 'virement', 'titulaire' => 'Awa Koné', 'banque' => 'SGCI', 'rib' => 'CI0080123401234567890123', 'observations' => 'Disponible le matin.']);
        $dossier = RemboursementCaution::firstOrFail();
        $this->assertSame('especes', $dossier->mode_versement);
        $this->assertNull($dossier->rib);
        $this->assertNull($dossier->banque);
        $this->assertSame('Disponible le matin.', $dossier->observations);
    }

    public function test_une_seule_demande_par_sortie_et_nouvelle_demande_apres_rejet(): void
    {
        $this->decompte('s1', 'r1', 'e1', 20000, 0);
        $this->demander('e1', ['mode_versement' => 'especes']);
        $this->assertArrayHasKey('remboursement', $this->erreur(fn () => $this->demander('e1', ['mode_versement' => 'especes'])));

        $dossier = RemboursementCaution::firstOrFail();
        $this->assertArrayHasKey('motif_rejet', $this->erreur(fn () => $this->admin('rejeter', $dossier->getKey())));
        $this->admin('rejeter', $dossier->getKey(), ['motif_rejet' => 'Présentez une pièce d’identité valide.']);
        $props = app(EtudiantRemboursementCaution::class)->props($this->etudiant('e1'));
        $this->assertSame('Présentez une pièce d’identité valide.', $props['dossier']['motifRejet']);
        $this->assertTrue($props['formulaire']['apresRejet']);
        $this->assertArrayNotHasKey('modes', $props['formulaire']);

        $this->demander('e1', ['mode_versement' => 'moov_money', 'telephone_versement' => '0100000000', 'titulaire' => 'Awa Koné']);
        $dossier->refresh();
        $this->assertSame(RemboursementCaution::A_VERIFIER, $dossier->statut);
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
        // Demande déposée avant l'état des lieux : encore possible depuis l'API mobile seulement.
        app(RemboursementCautionService::class)->demander($this->etudiant('e1'), []);

        // Onglet par défaut « Cautions encaissées » : un étudiant par ligne, avec son dernier dossier.
        $props = $this->page();
        $this->assertSame('cautions', $props['filters']['onglet']);
        $this->assertNull($props['remboursements']);
        $this->assertSame(['cautions' => 2, 'rembourses' => 0, 'demandes' => 1], $props['compteurs']);
        $etudiants = collect($props['etudiants']['data'])->keyBy('etudiant');
        $this->assertSame(20000.0, (float) $etudiants['Awa Koné']['caution']);
        $this->assertSame('non_rembourse', $etudiants['Awa Koné']['situation']['code']);
        $this->assertSame(['rembourse', 'non_rembourse'], collect($props['statuts'])->pluck('value')->all());
        // Le décompte de e2 (sans demande de l'étudiant) ouvre un dossier « à vérifier ».
        $yao = $etudiants['Yao Kouassi']['dossier'];
        $this->assertSame('a_verifier', $yao['statut']);
        $this->assertSame('administration', $yao['origine']);
        $this->assertSame(15000.0, (float) $yao['montant']);
        $this->assertNotNull($yao['urls']['valider']);
        $this->assertNull($yao['urls']['verser']);
        // KPI de l'onglet « Cautions encaissées » : en étudiants, comme la liste.
        $this->assertSame(2, $props['kpis']['etudiants']);
        $this->assertSame(0, $props['kpis']['sans_dossier']);
        $this->assertSame(2, $props['kpis']['en_cours']);
        $this->assertSame(15000.0, (float) $props['kpis']['montant_du']);
        $this->assertSame(0, $props['kpis']['rembourses']);
        $this->assertCount(2, $this->page(['statut' => 'non_rembourse'])['etudiants']['data']);
        $this->assertCount(0, $this->page(['statut' => 'rembourse'])['etudiants']['data']);
        $this->assertCount(1, $this->page(['recherche' => 'M001'])['etudiants']['data']);
        DB::table('etudiants')->insert(['id_etudiant' => 'e3', 'name' => 'Ama Diallo']);
        DB::table('paiements')->insert(['id_paiement' => 'p-e3', 'resident_id' => 'e3', 'type_paiement' => 'caution', 'statut_paiement' => 'valide', 'montant' => 20000, 'methode_paiement' => 'especes']);
        $this->assertSame(1, $this->page()['kpis']['sans_dossier']);

        // Onglet « Demandes des étudiants » : seul le dossier où l'étudiant a déposé sa demande.
        $demandes = $this->page(['onglet' => 'demandes']);
        $this->assertNull($demandes['etudiants']);
        $this->assertSame(['Awa Koné'], collect($demandes['remboursements']['data'])->pluck('etudiant')->all());
        $this->assertSame('demande', $demandes['remboursements']['data'][0]['statut']);
        $this->assertNull($demandes['remboursements']['data'][0]['montant']);
        // Cinq statuts affichés, étapes du circuit regroupées.
        $this->assertSame(['en_attente', 'a_valider', 'a_verser', 'rembourse', 'clos'], collect($demandes['statuts'])->pluck('value')->all());
        $this->assertSame(['code' => 'en_attente', 'label' => 'En attente', 'precision' => 'État des lieux à faire'], $demandes['remboursements']['data'][0]['groupe']);
        $groupes = ['demande' => 'en_attente', 'a_confirmer' => 'en_attente', 'a_verifier' => 'a_valider', 'valide' => 'a_verser', 'verse' => 'rembourse', 'rejete' => 'clos', 'sans_objet' => 'clos', 'reporte' => 'clos'];
        $this->assertSame([], array_diff(array_keys(RemboursementCaution::STATUTS), array_keys($groupes)));
        $demande = DB::table('remboursements_caution')->where('etudiant_id', 'e1');
        foreach ($groupes as $statut => $groupe) {
            (clone $demande)->update(['statut' => $statut]);
            foreach (array_unique($groupes) as $filtre) {
                $lignes = $this->page(['onglet' => 'demandes', 'statut' => $filtre])['remboursements']['data'];
                $this->assertCount($filtre === $groupe ? 1 : 0, $lignes, "{$statut} / {$filtre}");
            }
        }
        (clone $demande)->update(['statut' => 'demande']);
        // KPI de l'onglet « Demandes des étudiants » : seuls les dossiers déposés par les étudiants.
        $this->assertSame(1, $demandes['kpis']['en_attente_edl']);
        $this->assertSame(0, $demandes['kpis']['a_traiter']);
        $this->assertSame(0.0, (float) $demandes['kpis']['montant_du']);

        // Onglet « Cautions remboursées » : vide tant qu'aucun versement n'est fait.
        $this->assertCount(0, $this->page(['onglet' => 'rembourses'])['remboursements']['data']);
        $dossier = RemboursementCaution::where('etudiant_id', 'e2')->firstOrFail();
        $this->admin('valider', $dossier->id_remboursement);
        $this->valider('e2', $dossier->id_remboursement, ['mode_versement' => 'especes']);
        $this->admin('verser', $dossier->id_remboursement, ['mode_reglement' => 'especes', 'date_versement' => now()->toDateString()]);
        $rembourses = $this->page(['onglet' => 'rembourses']);
        $this->assertSame(['Yao Kouassi'], collect($rembourses['remboursements']['data'])->pluck('etudiant')->all());
        $this->assertSame([], $rembourses['statuts']);
        // KPI de l'onglet « Cautions remboursées » : montant versé, retenues déduites, délai de versement.
        $this->assertSame(15000.0, (float) $rembourses['kpis']['verse']);
        $this->assertSame(1, $rembourses['kpis']['nombre_mois']);
        $this->assertSame(1, $this->page()['kpis']['rembourses']);
        // Synchronisation idempotente.
        $this->assertSame(2, RemboursementCaution::count());
    }

    public function test_filtre_rembourse_ou_non_et_export_des_cautions_encaissees(): void
    {
        app(RemboursementCautionService::class)->synchroniser();
        // Ancien dossier versé de e2 : seul le dernier (« à vérifier ») compte, la caution n'est pas remboursée.
        $dernier = (array) DB::table('remboursements_caution')->where('etudiant_id', 'e2')->first();
        DB::table('remboursements_caution')->insert(['id_remboursement' => 'ancien', 'reference' => 'RC-ANCIEN', 'demande_sortie_id' => 'r0', 'decompte_id' => null, 'statut' => 'verse', 'date_versement' => now()->subYear(), 'created_at' => now()->subYear()] + $dernier);
        $this->assertCount(0, $this->page(['statut' => 'rembourse'])['etudiants']['data']);
        $this->assertNull($this->page(['statut' => 'rembourse'])['exports']);

        // Dernier dossier versé : remboursé, jusqu'au paiement d'une nouvelle caution (réadmission).
        DB::table('remboursements_caution')->where('etudiant_id', 'e2')->where('id_remboursement', '!=', 'ancien')->update(['statut' => 'verse', 'montant_verse' => 15000, 'date_versement' => now()->subDay()]);
        $rembourses = $this->page(['statut' => 'rembourse'])['etudiants']['data'];
        $this->assertSame(['Yao Kouassi'], collect($rembourses)->pluck('etudiant')->all());
        $this->assertSame('Remboursé', $rembourses[0]['situation']['label']);
        $this->assertSame(1, $this->page()['kpis']['rembourses']);
        DB::table('paiements')->insert(['id_paiement' => 'p-e2-bis', 'resident_id' => 'e2', 'type_paiement' => 'caution', 'statut_paiement' => 'valide', 'montant' => 20000, 'date_paiement' => now()]);
        $this->assertCount(0, $this->page(['statut' => 'rembourse'])['etudiants']['data']);
        DB::table('paiements')->where('id_paiement', 'p-e2-bis')->delete();

        $props = $this->page(['statut' => 'rembourse', 'recherche' => 'Yao']);
        $this->assertSame(['Yao Kouassi'], collect($props['etudiants']['data'])->pluck('etudiant')->all());
        $this->assertStringContainsString('/export/excel?statut=rembourse&recherche=Yao', $props['exports']['excel']);
        $this->assertNull($this->page(['onglet' => 'demandes'])['exports']);

        $exporter = function (string $format, array $query = []) {
            $request = Request::create('/admin/gestion-hebergement/paiements/remboursements-caution/export/'.$format, 'GET', $query);

            return app(AdminController::class)->export($request, $format);
        };
        $lire = function ($reponse): array {
            $zip = new \ZipArchive;
            $zip->open($reponse->getFile()->getPathname());
            $feuille = $zip->getFromName('xl/worksheets/sheet1.xml');
            $zip->close();

            return [$feuille, substr_count($feuille, '<row ')];
        };
        [$feuille, $lignes] = $lire($exporter('excel'));
        $this->assertSame(3, $lignes); // en-têtes + 2 étudiants
        $this->assertStringContainsString('<v>20000</v>', $feuille);
        [$feuille, $lignes] = $lire($exporter('excel', ['statut' => 'rembourse']));
        $this->assertSame(2, $lignes);
        $this->assertStringContainsString('M002', $feuille);
        $this->assertStringContainsString('Remboursé', $feuille);
        $this->assertStringContainsString('<v>15000</v>', $feuille);

        $this->assertStringStartsWith('%PDF', $exporter('pdf', ['statut' => 'rembourse'])->getContent());

        // Onglet « Cautions remboursées » : export des dossiers versés (l'ancien et le dernier de e2).
        $props = $this->page(['onglet' => 'rembourses', 'recherche' => 'Yao']);
        $this->assertStringContainsString('/export/excel?onglet=rembourses&recherche=Yao', $props['exports']['excel']);
        $this->assertNull($this->page(['onglet' => 'rembourses', 'recherche' => 'Inconnu'])['exports']);
        [$feuille, $lignes] = $lire($exporter('excel', ['onglet' => 'rembourses']));
        $this->assertSame(3, $lignes); // en-têtes + 2 dossiers versés
        $this->assertStringContainsString('RC-ANCIEN', $feuille);
        $this->assertStringContainsString('<v>15000</v>', $feuille);
        [, $lignes] = $lire($exporter('excel', ['onglet' => 'rembourses', 'recherche' => 'Awa']));
        $this->assertSame(1, $lignes);
        $this->assertStringStartsWith('%PDF', $exporter('pdf', ['onglet' => 'rembourses'])->getContent());
    }

    public function test_l_etudiant_valide_un_dossier_ouvert_par_le_service(): void
    {
        // Dossier ouvert par le service (décompte sans demande) : plus de « Compléter mes coordonnées ».
        app(RemboursementCautionService::class)->synchroniser();
        $props = app(EtudiantRemboursementCaution::class)->props($this->etudiant('e2'));
        $this->assertSame('a_verifier', $props['dossier']['statut']['code']);
        $this->assertNull($props['formulaire']);
        $this->assertNull($props['validation']);
        $this->assertArrayHasKey('remboursement', $this->erreur(fn () => $this->demander('e2', ['mode_versement' => 'especes'])));
        $dossier = RemboursementCaution::where('etudiant_id', 'e2')->firstOrFail();
        $this->assertArrayHasKey('remboursement', $this->erreur(fn () => $this->valider('e2', $dossier->getKey(), ['mode_versement' => 'especes'])));

        // Après « Valider le remboursement » du service, l'étudiant indique où recevoir le versement en validant.
        $this->admin('valider', $dossier->getKey());
        $this->assertSame(['Yao Kouassi'], collect($this->page(['statut' => 'non_rembourse', 'recherche' => 'Yao'])['etudiants']['data'])->pluck('etudiant')->all());
        $props = app(EtudiantRemboursementCaution::class)->props($this->etudiant('e2'));
        $this->assertSame('a_confirmer', $props['dossier']['statut']['code']);
        $this->assertArrayHasKey('certification', $this->erreur(fn () => $this->valider('e2', $dossier->getKey(), ['certification' => 0])));

        $this->valider('e2', $dossier->getKey(), ['mode_versement' => 'mtn_money', 'telephone_versement' => '0500000000', 'titulaire' => 'Yao Kouassi']);
        $dossier->refresh();
        $this->assertSame(RemboursementCaution::VALIDE, $dossier->statut);
        $this->assertSame('administration', $dossier->origine);
        $this->assertSame('especes', $dossier->mode_versement);
        $this->assertNotNull($dossier->date_demande);
        $this->assertSame(1, $this->page(['onglet' => 'demandes'])['kpis']['a_verser']);

        // Un autre étudiant ne peut pas valider ce dossier.
        $this->expectException(\Illuminate\Database\Eloquent\ModelNotFoundException::class);
        $this->valider('e1', $dossier->getKey(), ['mode_versement' => 'especes']);
    }

    public function test_l_etudiant_refuse_le_montant_avec_motif(): void
    {
        app(RemboursementCautionService::class)->synchroniser();
        $dossier = RemboursementCaution::where('etudiant_id', 'e2')->firstOrFail();
        $refuser = function (string $etudiant, ?string $motif) use ($dossier) {
            $this->etudiant($etudiant);
            $request = Request::create('/etudiant/remboursement-caution/'.$dossier->getKey().'/refuser', 'POST', ['motif_refus' => $motif]);
            $this->app->instance('request', $request);

            return app()->call([app(EtudiantController::class), 'refuser'], ['request' => $request, 'id' => $dossier->getKey()]);
        };
        $props = fn () => app(EtudiantRemboursementCaution::class)->props($this->etudiant('e2'));

        // Pas de réponse possible avant la validation du service ; motif obligatoire ensuite.
        $this->assertArrayHasKey('motif_refus', $this->erreur(fn () => $refuser('e2', 'Trop bas')));
        $this->admin('valider', $dossier->getKey());
        $this->assertArrayHasKey('motif_refus', $this->erreur(fn () => $refuser('e2', null)));
        $this->assertStringEndsWith('/refuser', $props()['validation']['refusUrl']);

        $refuser('e2', 'La serrure était déjà abîmée.');
        $this->assertSame(RemboursementCaution::A_VERIFIER, $dossier->refresh()->statut);
        $this->assertNull($dossier->date_validation);
        $this->assertNull($props()['validation']);
        $this->assertTrue($props()['dossier']['refus']['enExamen']);
        $ligne = $this->page(['onglet' => 'demandes'])['remboursements']['data'][0];
        $this->assertSame('Montant refusé par l’étudiant', $ligne['groupe']['precision']);
        $this->assertSame('La serrure était déjà abîmée.', $ligne['refus']['motif']);
        $this->assertArrayHasKey('remboursement', $this->erreur(fn () => $this->admin('verser', $dossier->getKey(), ['date_versement' => today()->toDateString()])));

        // Le service doit répondre pour valider de nouveau ; l'étudiant lit la réponse et peut accepter.
        $this->assertArrayHasKey('commentaire', $this->erreur(fn () => $this->admin('valider', $dossier->getKey())));
        $this->admin('valider', $dossier->getKey(), ['commentaire' => 'Serrure en bon état à l’entrée.']);
        $this->assertSame('Serrure en bon état à l’entrée.', $props()['dossier']['refus']['reponse']);
        $this->valider('e2', $dossier->getKey(), []);
        $this->assertSame(RemboursementCaution::VALIDE, $dossier->refresh()->statut);

        $this->expectException(\Illuminate\Database\Eloquent\ModelNotFoundException::class);
        $refuser('e1', 'Autre étudiant');
    }

    public function test_le_service_corrige_une_degradation_avec_justification(): void
    {
        app(RemboursementCautionService::class)->synchroniser();
        $dossier = RemboursementCaution::where('etudiant_id', 'e2')->firstOrFail();
        $this->assertArrayHasKey('justification', $this->erreur(fn () => $this->admin('corriger', $dossier->getKey(), ['degradations' => [2000]])));
        $this->admin('corriger', $dossier->getKey(), ['degradations' => [2000], 'justification' => 'Usure normale.']);
        $this->assertSame(18000.0, $dossier->refresh()->montantDu());
        // La correction vaut validation du service : c'est à l'étudiant de répondre.
        $this->assertSame(['correction', 'valide'], array_column(array_slice($dossier->historique, -2), 'etape'));
        $this->assertSame(RemboursementCaution::A_CONFIRMER, $dossier->statut);
        $this->assertNotNull($dossier->date_validation);
        $this->assertArrayHasKey('retenues', $this->erreur(fn () => $this->admin('corriger', $dossier->getKey(), ['degradations' => [0], 'justification' => 'Trop tard.'])));
    }

    public function test_apres_correction_l_etudiant_valide_ou_refuse_a_nouveau(): void
    {
        app(RemboursementCautionService::class)->synchroniser();
        $dossier = RemboursementCaution::where('etudiant_id', 'e2')->firstOrFail();
        $service = app(RemboursementCautionService::class);
        $props = fn () => app(EtudiantRemboursementCaution::class)->props($this->etudiant('e2'));
        $this->admin('valider', $dossier->getKey());
        $service->refuser($this->etudiant('e2'), $dossier, 'La serrure était déjà abîmée.');
        $this->assertNull($props()['validation']);

        // Première correction : nouveau montant proposé aussitôt, justification lue par l'étudiant, qui refuse encore.
        $this->admin('corriger', $dossier->getKey(), ['degradations' => [2000], 'justification' => 'Usure en partie normale.']);
        $this->assertSame(formatSystemAmount(18000), $props()['validation']['montant']);
        $this->assertStringEndsWith('/refuser', $props()['validation']['refusUrl']);
        $this->assertSame(['Usure en partie normale.', false], [$props()['dossier']['refus']['reponse'], $props()['dossier']['refus']['enExamen']]);
        // Détail admin : anciens et nouveaux montants séparés de la justification ; un texte libre reste tel quel.
        $correction = collect($this->page(['onglet' => 'demandes'])['remboursements']['data'][0]['historique'])->firstWhere('etape', 'correction')['correction'];
        $this->assertSame([formatSystemAmount(5000), formatSystemAmount(2000)], [$correction['lignes'][0]['avant'], $correction['lignes'][0]['apres']]);
        $this->assertSame('Usure en partie normale.', $correction['justification']);
        $this->assertNull($service->detailCorrection('Correction saisie à la main.'));
        $this->assertSame('Loyer impayé : Novembre 2026', $service->detailCorrection('Loyer impayé : Novembre 2026 : 8 000 FCFA → 0 FCFA. Justification : Reçu présenté.')['lignes'][0]['libelle']);
        $service->refuser($this->etudiant('e2'), $dossier, 'Rien n’était abîmé.');
        $this->assertSame(RemboursementCaution::A_VERIFIER, $dossier->refresh()->statut);
        $this->assertNull($props()['dossier']['refus']['reponse']);

        // Seconde correction : l'étudiant valide, le versement devient possible.
        $this->admin('corriger', $dossier->getKey(), ['degradations' => [0], 'justification' => 'Retenue annulée.']);
        $this->valider('e2', $dossier->getKey(), []);
        $this->assertSame([RemboursementCaution::VALIDE, 20000.0], [$dossier->refresh()->statut, $dossier->montantDu()]);
    }

    public function test_readmission_sans_remboursement_reporte_la_caution_sans_en_exiger_une_nouvelle(): void
    {
        $cautions = app(CautionResident::class);
        app(RemboursementCautionService::class)->synchroniser();
        $dossier = RemboursementCaution::where('etudiant_id', 'e2')->firstOrFail();
        $this->assertSame(RemboursementCaution::A_VERIFIER, $dossier->statut);

        // Caution de 20 000, 5 000 de retenues, rien de remboursé : 15 000 restent au CROU, aucune caution exigée en réadmission.
        $this->assertSame(15000.0, $cautions->conservee('e2'));
        $this->assertSame(0, $cautions->moisExiges('readmission', 2, 'e2'));
        $this->assertSame(3, $cautions->moisExiges('admission', 3, 'e2'));

        // Réadmission confirmée : le dossier est clos « Caution reportée », plus aucun remboursement possible.
        DB::table('assignation_chambres')->insert(['id_assignation' => 'a2-bis', 'etudiant_id' => 'e2', 'chambre_id' => 'ch1', 'statut' => 'confirmee', 'created_at' => now(), 'updated_at' => now()]);
        $props = app(EtudiantRemboursementCaution::class)->props($this->etudiant('e2'));
        $this->assertSame(RemboursementCaution::REPORTE, $dossier->refresh()->statut);
        $this->assertSame('Non remboursé', $props['dossier']['statut']['libelle']);
        $this->assertStringContainsString('nouveau séjour', $props['dossier']['message']);
        $this->assertNull($props['formulaire']);
        $this->assertArrayHasKey('remboursement', $this->erreur(fn () => $this->admin('verser', $dossier->getKey(), ['mode_reglement' => 'especes', 'date_versement' => today()->toDateString()])));
        $this->assertArrayHasKey('remboursement', $this->erreur(fn () => $this->demander('e2', ['mode_versement' => 'especes'])));

        // Au prochain départ, la caution reportée (20 000 − 5 000 de retenues) est comptée dans le décompte.
        $this->assertSame(15000.0, $cautions->disponible('e2'));
    }

    public function test_readmission_apres_remboursement_exige_la_caution_du_volet_readmission(): void
    {
        $request = Request::create('/admin/gestion-hebergement/depart-etat-des-lieux', 'POST', ['methode_paiement' => 'especes']);
        $request->setUserResolver(fn () => auth('admin')->user());
        $this->app->instance('request', $request);
        app()->call([app(DepartEtatDesLieuxController::class), 'restituerCaution'], ['request' => $request, 'id' => 's2']);

        $cautions = app(CautionResident::class);
        $this->assertSame(0.0, $cautions->conservee('e2'));
        $this->assertSame(2, $cautions->moisExiges('readmission', 2, 'e2'));
        // Résident en place (caution jamais restituée) : rien à payer à sa réadmission.
        $this->assertSame(0, $cautions->moisExiges('readmission', 2, 'e1'));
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
        $this->assertSame([0, 'caution_remboursee'], $this->compte('e2'));
    }

    public function test_restitution_depuis_les_departs_refusee_avant_la_signature(): void
    {
        DB::table('etat_des_lieux')->update(['signature_etudiant' => null]);
        $restituer = function () {
            $request = Request::create('/admin/gestion-hebergement/depart-etat-des-lieux', 'POST');
            $request->setUserResolver(fn () => auth('admin')->user());
            $this->app->instance('request', $request);

            return app()->call([app(DepartEtatDesLieuxController::class), 'restituerCaution'], ['request' => $request, 'id' => 's2']);
        };

        $this->assertStringContainsString('signer', $this->erreur($restituer)['caution'][0]);
        $this->assertSame(0, RemboursementCaution::count());
        $this->assertSame(0, DB::table('paiements')->where('statut_paiement', 'rembourse')->count());

        $this->signer('s2');
        $restituer();
        $this->assertSame(RemboursementCaution::VERSE, RemboursementCaution::where('decompte_id', 's2')->value('statut'));
    }

    public function test_readmission_sans_signature_reporte_quand_meme_la_caution(): void
    {
        DB::table('etat_des_lieux')->update(['signature_etudiant' => null]);
        app(RemboursementCautionService::class)->synchroniser();
        $this->assertSame(0, RemboursementCaution::count());

        // Sans dossier « Caution reportée », la caution du premier séjour serait perdue au prochain départ.
        DB::table('assignation_chambres')->insert(['id_assignation' => 'a2-bis', 'etudiant_id' => 'e2', 'chambre_id' => 'ch1', 'statut' => 'confirmee', 'created_at' => now(), 'updated_at' => now()]);
        app(RemboursementCautionService::class)->synchroniser();
        $this->assertSame(RemboursementCaution::REPORTE, RemboursementCaution::where('decompte_id', 's2')->value('statut'));
        $this->assertSame(15000.0, app(CautionResident::class)->disponible('e2'));
    }

    /** La sortie de e2 vient de la clôture de la campagne k1. */
    private function sortieParCloture(): void
    {
        DB::table('departure_requests')->where('id_demande_sortie', 'r2')->update(['campagne_cloturee_id' => 'k1']);
    }

    private function restituerDepuisLesDeparts(string $decompte): void
    {
        $request = Request::create('/admin/gestion-hebergement/depart-etat-des-lieux', 'POST');
        $request->setUserResolver(fn () => auth('admin')->user());
        $this->app->instance('request', $request);
        app()->call([app(DepartEtatDesLieuxController::class), 'restituerCaution'], ['request' => $request, 'id' => $decompte]);
    }

    public function test_apres_la_cloture_d_une_campagne_le_remboursement_attend_la_demande_de_l_etudiant(): void
    {
        $this->sortieParCloture();

        // Ni la liste admin ni l'espace étudiant n'ouvrent de dossier, et la caution ne peut pas être restituée.
        $this->assertSame(0, $this->page(['onglet' => 'demandes'])['compteurs']['demandes']);
        $props = app(EtudiantRemboursementCaution::class)->props($this->etudiant('e2'));
        $this->assertSame(0, RemboursementCaution::count());
        $this->assertNull($props['dossier']);
        $this->assertStringContainsString('conservée pour votre prochaine réadmission', $props['message']);
        $this->assertStringContainsString('nouvelle caution', $props['formulaire']['avertissement']);
        $this->assertStringContainsString('n’a pas demandé', $this->erreur(fn () => $this->restituerDepuisLesDeparts('s2'))['caution'][0]);
        $this->assertSame(0, DB::table('paiements')->where('statut_paiement', 'rembourse')->count());

        // L'étudiant fait sa demande : le circuit habituel commence.
        $this->demander('e2', []);
        $dossier = RemboursementCaution::where('etudiant_id', 'e2')->sole();
        $this->assertSame(['etudiant', RemboursementCaution::A_VERIFIER, 's2'], [$dossier->origine, $dossier->statut, $dossier->decompte_id]);
        $this->assertSame(1, $this->page(['onglet' => 'demandes'])['compteurs']['demandes']);
        $props = app(EtudiantRemboursementCaution::class)->props($this->etudiant('e2'));
        $this->assertNull($props['message']);
        $this->assertNull($props['formulaire']);
        $this->restituerDepuisLesDeparts('s2');
        $this->assertSame(RemboursementCaution::VERSE, $dossier->refresh()->statut);
    }

    public function test_apres_la_cloture_l_etudiant_signe_avant_de_demander(): void
    {
        $this->sortieParCloture();
        DB::table('etat_des_lieux')->update(['signature_etudiant' => null]);

        $props = app(EtudiantRemboursementCaution::class)->props($this->etudiant('e2'));
        $this->assertNull($props['formulaire']);
        $this->assertStringContainsString('vous pourrez ensuite demander', $props['message']);
        $this->assertArrayHasKey('remboursement', $this->erreur(fn () => $this->demander('e2', [])));

        // Signer n'ouvre pas de dossier, mais rend la demande possible.
        $this->signer('s2');
        $this->assertNotNull(app(EtudiantRemboursementCaution::class)->props($this->etudiant('e2'))['formulaire']);
        $this->assertSame(0, RemboursementCaution::count());
    }

    public function test_une_expulsion_ouvre_le_remboursement_meme_apres_la_cloture(): void
    {
        $this->sortieParCloture();
        DB::table('departure_requests')->where('id_demande_sortie', 'r2')->update(['sanction_id' => 'sanction-1']);

        app(RemboursementCautionService::class)->synchroniser();

        $dossier = RemboursementCaution::where('etudiant_id', 'e2')->sole();
        $this->assertSame(['administration', RemboursementCaution::A_VERIFIER], [$dossier->origine, $dossier->statut]);
    }

    public function test_caution_non_demandee_apres_la_cloture_reportee_a_la_readmission(): void
    {
        $this->sortieParCloture();
        $cautions = app(CautionResident::class);
        app(RemboursementCautionService::class)->synchroniser('e2');
        $this->assertSame(15000.0, $cautions->conservee('e2'));
        $this->assertSame(0, $cautions->moisExiges('readmission', 2, 'e2'));

        // Réadmis : la caution conservée suit l'étudiant et compte dans le décompte de son prochain départ.
        DB::table('assignation_chambres')->insert(['id_assignation' => 'a2-bis', 'etudiant_id' => 'e2', 'chambre_id' => 'ch1', 'statut' => 'confirmee', 'created_at' => now(), 'updated_at' => now()]);
        app(RemboursementCautionService::class)->synchroniser('e2');
        $this->assertSame(RemboursementCaution::REPORTE, RemboursementCaution::where('decompte_id', 's2')->value('statut'));
        $this->assertSame(15000.0, $cautions->disponible('e2'));
        $this->assertArrayHasKey('remboursement', $this->erreur(fn () => $this->demander('e2', [])));
    }

    public function test_retenues_couvrant_la_caution_apres_la_cloture_restent_corrigeables(): void
    {
        $this->sortieParCloture();
        DB::table('departure_settlements')->where('id_decompte', 's2')->update(['total_retenues' => 25000, 'impute_caution' => 20000, 'caution_a_restituer' => 0, 'solde_debiteur' => 5000]);

        app(RemboursementCautionService::class)->synchroniser();

        $this->assertSame(RemboursementCaution::SANS_OBJET, RemboursementCaution::where('etudiant_id', 'e2')->sole()->statut);
    }

    public function test_reprise_des_clotures_deja_faites(): void
    {
        Schema::create('campagne', function (Blueprint $t) {
            $t->string('id_campagne')->primary();
            $t->dateTime('cloturee_at')->nullable();
        });
        DB::table('campagne')->insert(['id_campagne' => 'k1', 'cloturee_at' => '2026-12-20 10:00:05']);
        $dossiers = [];
        // e3 à e6, sortis à la clôture : dossier sans suite, dossier validé par le service, expulsion, sortie demandée avant la clôture.
        foreach (['e3' => 'a_verifier', 'e4' => 'a_confirmer', 'e5' => 'a_verifier', 'e6' => 'a_verifier'] as $etudiant => $statut) {
            DB::table('assignation_chambres')->insert(['id_assignation' => 'a-'.$etudiant, 'etudiant_id' => $etudiant, 'campagne_id' => 'k1', 'statut' => 'annulee']);
            DB::table('departure_requests')->insert(['id_demande_sortie' => 'r-'.$etudiant, 'etudiant_id' => $etudiant, 'assignation_id' => 'a-'.$etudiant, 'chambre_id' => 'ch1', 'date_demande' => '2026-12-20', 'date_sortie_prevue' => '2026-12-22',
                'motif' => 'Fin de l’année', 'observations' => 'Clôture de la campagne « 2026 ».', 'statut' => 'cloturee', 'decision' => 'approuvee', 'sanction_id' => $etudiant === 'e5' ? 'sanction-1' : null,
                'created_at' => $etudiant === 'e6' ? '2026-12-01 08:00:00' : '2026-12-20 10:00:00']);
            $dossiers[$etudiant] = RemboursementCaution::create(['etudiant_id' => $etudiant, 'demande_sortie_id' => 'r-'.$etudiant, 'origine' => 'administration', 'statut' => $statut, 'date_validation' => $statut === 'a_confirmer' ? now() : null])->getKey();
        }
        $migration = require database_path('migrations/2026_12_30_000002_add_campagne_cloturee_to_departure_requests.php');
        $migration->up();
        $migration->up();

        $this->assertSame(['r-e3' => 'k1', 'r-e4' => 'k1', 'r-e5' => 'k1', 'r-e6' => null, 'r1' => null, 'r2' => null],
            DB::table('departure_requests')->orderBy('id_demande_sortie')->pluck('campagne_cloturee_id', 'id_demande_sortie')->sortKeys()->all());
        // Seul le dossier ouvert d'office et resté sans suite est retiré.
        $this->assertEqualsCanonicalizing([$dossiers['e4'], $dossiers['e5'], $dossiers['e6']], RemboursementCaution::pluck('id_remboursement')->all());
    }

    public function test_demande_deja_deposee_attend_la_signature(): void
    {
        $service = app(RemboursementCautionService::class);
        $dossier = $service->demander($this->etudiant('e1'), []);
        $this->decompte('s1', 'r1', 'e1', 20000, 2500, signe: false);
        $service->synchroniser();

        $this->assertSame(RemboursementCaution::DEMANDE, $dossier->refresh()->statut);
        $this->assertNull($dossier->decompte_id);
        $this->assertSame(20000.0, $service->calcul($dossier)['caution']);

        $this->signer('s1');
        $service->synchroniser();
        $this->assertSame(RemboursementCaution::A_VERIFIER, $dossier->refresh()->statut);
        $this->assertSame(1, RemboursementCaution::where('etudiant_id', 'e1')->count());
    }

    public function test_api_caution_depot_et_suivi(): void
    {
        $this->withoutMiddleware([\App\Http\Middleware\AuthenticateStudentApi::class, \App\Http\Middleware\LogUserActivity::class]);
        $this->actingAs($this->etudiant('e1'), 'etudiant');
        $url = '/api/V1/remboursement-caution';
        $this->postJson($url, [])->assertUnprocessable();
        $id = $this->postJson($url, ['certification' => true])->assertCreated()->json('data.id');
        $this->getJson($url)->assertOk()->assertJsonPath('data.demandes.total', 1);
        $this->getJson($url.'/'.$id)->assertOk()->assertJsonPath('data.id', $id);
        $this->actingAs($this->etudiant('e2'), 'etudiant');
        $this->getJson($url.'/'.$id)->assertNotFound();
    }
}
