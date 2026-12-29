<?php

namespace Tests\Feature;

use App\Http\Services\RemboursementCautionService;
use App\Http\Services\RetenueLoyersSortie;
use App\Models\AssignationChambre;
use App\Models\ConfigApp;
use App\Models\DepartureSettlement;
use App\Models\RemboursementCaution;
use App\Repositories\Interfaces\ConfigAppRepositoryInterface;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** Loyers impayés retranchés de la caution au décompte de sortie, avant le remboursement. */
class RetenueLoyersSortieTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');
        $this->mock(ConfigAppRepositoryInterface::class)->shouldReceive('getConfig')->andReturn(new ConfigApp);
        Carbon::setTestNow('2026-12-20 10:00:00');

        foreach ([
            'etudiants' => ['id_etudiant', 'name', 'matricule'],
            'cite' => ['id_cite', 'name'],
            'batiment' => ['id_batiment', 'cite_id', 'name'],
            'chambre' => ['id_chambre', 'cite_id', 'batiment_id', 'numero_chambre', 'type_chambre_id', 'prix'],
            'type_chambre' => ['id_type_chambre', 'montant'],
            'campagne' => ['id_campagne', 'annee_campagne', 'calendrier_loyer'],
            'demande' => ['id_demande', 'etudiant_id', 'campagne_id'],
            'assignation_chambres' => ['id_assignation', 'etudiant_id', 'chambre_id', 'campagne_id', 'statut', 'date_assignation', 'date_fin'],
            'loyers' => ['id_loyer', 'etudiant_id', 'assignation_id', 'chambre_id', 'cite_id', 'statut', 'annee_universitaire', 'date_limit_paiement', 'date_dernier_paiement', 'date_paiement', 'notes', 'updated_by'],
            'paiements' => ['id_paiement', 'resident_id', 'contrat_id', 'loyer_id', 'chambre_id', 'cite_id', 'type_paiement', 'statut_paiement', 'mois', 'date_paiement'],
            'cautions' => ['id_caution', 'resident_id', 'statut', 'montant_retenu', 'date_encaissement', 'updated_by'],
            'etat_des_lieux' => ['etat_des_lieux_id', 'signature_etudiant'],
        ] as $table => $colonnes) {
            Schema::create($table, function (Blueprint $t) use ($table, $colonnes) {
                $t->string(array_shift($colonnes))->primary();
                foreach ($colonnes as $colonne) {
                    $t->string($colonne)->nullable();
                }
                match ($table) {
                    'loyers' => collect(['mois_facturation', 'annee_facturation', 'montant_total', 'total_paye', 'solde_restant'])->each(fn ($c) => $t->decimal($c, 12, 2)->default(0)),
                    'paiements' => $t->decimal('montant', 12, 2),
                    default => null,
                };
                $t->timestamps();
                $t->softDeletes();
            });
        }
        foreach ([
            '2026_08_10_000001_create_sanctions_tables.php',
            '2026_08_10_000005_create_departure_requests_and_settlements.php',
            '2026_08_31_000010_complete_departure_workflow.php',
            '2026_12_14_000001_create_remboursements_caution_table.php',
            '2026_12_14_000005_add_date_confirmation_remboursements_caution.php',
            '2026_12_29_000001_add_loyers_impayes_to_departure_settlements.php',
        ] as $migration) {
            (require database_path('migrations/'.$migration))->up();
        }

        // Entrée en octobre (payé) ; novembre facturé et réglé en partie (5 000 restants) ; décembre jamais facturé (8 000).
        DB::table('etudiants')->insert(['id_etudiant' => 'e1', 'name' => 'Awa Koné']);
        DB::table('chambre')->insert(['id_chambre' => 'ch1', 'prix' => '8000']);
        DB::table('campagne')->insert(['id_campagne' => 'k1', 'annee_campagne' => '2026-2027']);
        DB::table('assignation_chambres')->insert(['id_assignation' => 'a1', 'etudiant_id' => 'e1', 'chambre_id' => 'ch1', 'campagne_id' => 'k1', 'statut' => 'confirmee', 'date_assignation' => '2026-10-01 08:00:00']);
        $loyer = fn (string $id, int $mois, int $paye) => ['id_loyer' => $id, 'etudiant_id' => 'e1', 'assignation_id' => 'a1', 'chambre_id' => 'ch1', 'statut' => $paye === 8000 ? 'termine' : 'actif',
            'mois_facturation' => $mois, 'annee_facturation' => 2026, 'montant_total' => 8000, 'total_paye' => $paye, 'solde_restant' => 8000 - $paye];
        DB::table('loyers')->insert([$loyer('l10', 10, 8000), $loyer('l11', 11, 3000)]);
        DB::table('paiements')->insert(['id_paiement' => 'p1', 'resident_id' => 'e1', 'type_paiement' => 'caution', 'statut_paiement' => 'valide', 'montant' => 24000]);
    }

    private function impayes(string $sortie): array
    {
        return app(RetenueLoyersSortie::class)->impayes('e1', AssignationChambre::findOrFail('a1'), Carbon::parse($sortie));
    }

    /** Séjour clôturé avant la règle : décompte sans loyers, caution entière à rendre. */
    private function decompteAncien(): void
    {
        DB::table('assignation_chambres')->update(['statut' => 'annulee', 'date_fin' => '2026-12-20 00:00:00']);
        DB::table('departure_requests')->insert(['id_demande_sortie' => 'r1', 'etudiant_id' => 'e1', 'assignation_id' => 'a1', 'chambre_id' => 'ch1', 'date_demande' => '2026-12-01', 'date_sortie_prevue' => '2026-12-20', 'motif' => 'stage', 'statut' => 'cloturee', 'decision' => 'approuvee']);
        DB::table('etat_des_lieux')->insert(['etat_des_lieux_id' => 'edl1', 'signature_etudiant' => 'signatures/e1.png']);
        DB::table('departure_settlements')->insert(['id_decompte' => 's1', 'demande_sortie_id' => 'r1', 'etat_des_lieux_id' => 'edl1', 'etudiant_id' => 'e1', 'chambre_id' => 'ch1', 'caution_disponible' => 24000, 'caution_a_restituer' => 24000, 'created_at' => now(), 'updated_at' => now()]);
        app(RemboursementCautionService::class)->synchroniser('e1');
    }

    public function test_impayes_jusqu_au_mois_de_sortie_factures_ou_non(): void
    {
        $this->assertSame([['2026-11', 'l11', 5000.0], ['2026-12', null, 8000.0]], array_map(fn ($m) => [$m['mois'], $m['loyer_id'], $m['amount']], $this->impayes('2026-12-20')));
        // Sortie en novembre : décembre n'est pas dû.
        $this->assertSame(['2026-11'], array_column($this->impayes('2026-11-30'), 'mois'));
    }

    public function test_loyer_solde_dans_la_limite_de_la_caution(): void
    {
        app(RetenueLoyersSortie::class)->solder($this->impayes('2026-12-20'), 2000);
        $loyer = DB::table('loyers')->where('id_loyer', 'l11')->first();
        $this->assertEquals([5000, 3000, 'actif'], [$loyer->total_paye, $loyer->solde_restant, $loyer->statut]);

        app(RetenueLoyersSortie::class)->solder($this->impayes('2026-12-20'), 3000);
        $loyer = DB::table('loyers')->where('id_loyer', 'l11')->first();
        $this->assertEquals([8000, 0, 'termine'], [$loyer->total_paye, $loyer->solde_restant, $loyer->statut]);
    }

    public function test_ancien_decompte_rectifie_une_seule_fois_avec_la_commande(): void
    {
        $this->decompteAncien();
        $this->artisan('departs:recalculer-cautions')->assertSuccessful();
        $this->assertSame(24000.0, (float) DepartureSettlement::find('s1')->caution_a_restituer);
        $this->assertEquals(5000, DB::table('loyers')->where('id_loyer', 'l11')->value('solde_restant'));

        foreach ([1, 2] as $passage) {
            $this->artisan('departs:recalculer-cautions', ['--appliquer' => true])->assertSuccessful();
            $decompte = DepartureSettlement::find('s1');
            $this->assertSame([13000.0, 13000.0, 11000.0], [(float) $decompte->total_loyers, (float) $decompte->impute_caution, (float) $decompte->caution_a_restituer]);
        }
        $this->assertEquals(0, DB::table('loyers')->where('id_loyer', 'l11')->value('solde_restant'));
        $calcul = app(RemboursementCautionService::class)->calcul(RemboursementCaution::firstOrFail());
        $this->assertSame(['Loyer impayé : Novembre 2026', 'Loyer impayé : Décembre 2026'], array_column($calcul['loyers'], 'libelle'));
        $this->assertSame(11000.0, $calcul['a_rembourser']);
    }

    public function test_correction_des_retenues_justifiee_et_reversible(): void
    {
        $this->decompteAncien();
        $this->artisan('departs:recalculer-cautions', ['--appliquer' => true])->assertSuccessful();
        DB::table('departure_settlements')->update(['caution_disponible' => 10000, 'impute_caution' => 10000, 'caution_a_restituer' => 0, 'solde_debiteur' => 3000]);
        DB::table('cautions')->insert(['id_caution' => 'c1', 'resident_id' => 'e1', 'statut' => 'solde_debiteur', 'montant_retenu' => 10000]);
        $dossier = RemboursementCaution::firstOrFail();
        $dossier->update(['statut' => RemboursementCaution::SANS_OBJET]);
        $service = app(RemboursementCautionService::class);
        $corriger = fn (array $loyers) => $service->corriger($dossier, ['loyers' => $loyers], 'Reçu présenté.', 'Agent');
        $loyer = fn () => DB::table('loyers')->where('id_loyer', 'l11')->first();

        // Novembre annulé, décembre ramené à 6 000 : 4 000 à rendre, le loyer facturé redevient dû.
        $corriger([0, 6000]);
        $decompte = DepartureSettlement::find('s1');
        $this->assertSame([6000.0, 6000.0, 4000.0, 0.0], [(float) $decompte->total_loyers, (float) $decompte->impute_caution, (float) $decompte->caution_a_restituer, (float) $decompte->solde_debiteur]);
        $this->assertEquals([3000, 5000], [$loyer()->total_paye, $loyer()->solde_restant]);
        $this->assertNotSame('termine', $loyer()->statut);
        $this->assertEquals(6000, DB::table('cautions')->value('montant_retenu'));
        $this->assertSame(RemboursementCaution::A_CONFIRMER, $dossier->refresh()->statut);
        $this->assertStringContainsString('Reçu présenté.', collect($dossier->historique)->firstWhere('etape', 'correction')['commentaire']);
        $this->assertSame(['Loyer impayé : Décembre 2026'], array_column($service->calcul($dossier)['loyers'], 'libelle'));

        // Refus de l'étudiant : le montant d'origine reste le plafond, et une correction sans changement est refusée.
        $service->refuser(\App\Models\Etudiant::findOrFail('e1'), $dossier, 'Décembre aussi est payé.');
        foreach ([[5001, 6000], [0, 6000]] as $refuse) {
            try {
                $corriger($refuse);
            } catch (\Illuminate\Validation\ValidationException $e) {
                $this->assertArrayHasKey('retenues', $e->errors());

                continue;
            }
            $this->fail('Correction invalide acceptée.');
        }
        // Une correction erronée peut être reprise.
        $corriger([5000, 0]);
        $this->assertEquals([8000, 0, 'termine'], [$loyer()->total_paye, $loyer()->solde_restant, $loyer()->statut]);

        // Montant de nouveau soumis à l'étudiant : plus de correction avant sa réponse.
        $this->assertSame(RemboursementCaution::A_CONFIRMER, $dossier->refresh()->statut);
        $this->expectException(\Illuminate\Validation\ValidationException::class);
        $corriger([0, 0]);
    }

    public function test_montant_deja_valide_non_modifie(): void
    {
        $this->decompteAncien();
        RemboursementCaution::query()->update(['statut' => RemboursementCaution::VALIDE]);
        $this->artisan('departs:recalculer-cautions', ['--appliquer' => true])->assertSuccessful();
        $this->assertSame(24000.0, (float) DepartureSettlement::find('s1')->caution_a_restituer);
    }

    public function test_aucun_loyer_impaye_annonce_tant_que_l_etudiant_est_en_cite(): void
    {
        DB::table('departure_requests')->insert(['id_demande_sortie' => 'r1', 'etudiant_id' => 'e1', 'assignation_id' => 'a1', 'chambre_id' => 'ch1', 'date_demande' => '2026-12-01', 'date_sortie_prevue' => '2027-01-20', 'motif' => 'stage', 'statut' => 'en_attente', 'decision' => 'approuvee']);
        $dossier = RemboursementCaution::create(['etudiant_id' => 'e1', 'demande_sortie_id' => 'r1', 'origine' => 'etudiant', 'statut' => RemboursementCaution::DEMANDE]);

        $calcul = app(RemboursementCautionService::class)->calcul($dossier);
        $this->assertTrue($calcul['estimation']);
        $this->assertSame([24000.0, [], 0.0], [$calcul['caution'], $calcul['loyers'], $calcul['total_retenues']]);
    }
}
