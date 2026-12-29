<?php

namespace Tests\Feature;

use App\Http\Services\CautionResident;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** Caution du décompte de sortie, calculée sur les paiements validés, et rectification des décomptes existants. */
class CautionResidentTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');
        Schema::create('paiements', function (Blueprint $t) {
            $t->string('id_paiement')->primary();
            foreach (['resident_id', 'type_paiement', 'statut_paiement'] as $champ) {
                $t->string($champ);
            }
            $t->decimal('montant', 15, 2);
            $t->timestamps();
            $t->softDeletes();
        });
        (require database_path('migrations/2026_08_10_000001_create_sanctions_tables.php'))->up();
        (require database_path('migrations/2026_08_10_000005_create_departure_requests_and_settlements.php'))->up();
        (require database_path('migrations/2026_08_31_000010_complete_departure_workflow.php'))->up();
        (require database_path('migrations/2026_12_29_000001_add_loyers_impayes_to_departure_settlements.php'))->up();
        // Séjour quitté, lu par la commande pour y chercher les loyers impayés.
        Schema::create('assignation_chambres', function (Blueprint $t) {
            $t->string('id_assignation')->primary();
            $t->timestamps();
        });
    }

    private function paiement(float $montant, array $champs = []): void
    {
        DB::table('paiements')->insert($champs + ['id_paiement' => uniqid('p', true), 'resident_id' => 'e1', 'type_paiement' => 'caution', 'statut_paiement' => 'valide', 'montant' => $montant]);
    }

    private function decompte(string $id, string $date, array $champs = []): void
    {
        DB::table('departure_settlements')->insert($champs + [
            'id_decompte' => $id, 'demande_sortie_id' => 'r-'.$id, 'etat_des_lieux_id' => 'edl-'.$id, 'etudiant_id' => 'e1', 'chambre_id' => 'ch1',
            'preavis_requis_jours' => 30, 'preavis_effectif_jours' => 0, 'total_retenues' => 0, 'impute_caution' => 0,
            'caution_disponible' => 0, 'caution_a_restituer' => 0, 'solde_debiteur' => 0, 'created_at' => $date, 'updated_at' => $date,
        ]);
    }

    public function test_seules_les_cautions_validees_du_resident_comptent(): void
    {
        $this->paiement(16000);
        $this->paiement(8000);
        $this->paiement(9000, ['type_paiement' => 'avance']);
        $this->paiement(9000, ['statut_paiement' => 'annule']);
        $this->paiement(9000, ['statut_paiement' => 'rembourse']); // restitution d'une caution
        $this->paiement(9000, ['resident_id' => 'e2']);
        $this->paiement(9000, ['deleted_at' => now()]);

        $this->assertSame(24000.0, app(CautionResident::class)->disponible('e1'));
    }

    public function test_la_caution_d_un_sejour_deja_regle_n_est_pas_restituee_deux_fois(): void
    {
        $this->paiement(24000);
        $this->decompte('s1', '2026-06-30 10:00:00', ['caution_disponible' => 24000, 'caution_a_restituer' => 24000]);
        $this->assertSame(0.0, app(CautionResident::class)->disponible('e1'));

        // Nouvelle caution versée pour un second séjour.
        $this->paiement(30000);
        $this->assertSame(30000.0, app(CautionResident::class)->disponible('e1'));
    }

    public function test_retenues_imputees_sur_la_caution_puis_a_la_charge_de_l_etudiant(): void
    {
        $cautions = app(CautionResident::class);

        $this->assertSame(['caution_disponible' => 24000.0, 'impute_caution' => 5000.0, 'caution_a_restituer' => 19000.0, 'solde_debiteur' => 0.0], $cautions->repartir(5000, 24000));
        $this->assertSame(['caution_disponible' => 24000.0, 'impute_caution' => 24000.0, 'caution_a_restituer' => 0.0, 'solde_debiteur' => 6000.0], $cautions->repartir(30000, 24000));
    }

    public function test_recalcul_des_decomptes_existants(): void
    {
        $this->paiement(24000);
        $this->decompte('s1', '2026-11-01 10:00:00', ['total_retenues' => 5000, 'solde_debiteur' => 5000]);
        $this->decompte('s2', '2026-12-01 10:00:00', ['etudiant_id' => 'e2', 'date_restitution' => '2026-12-02 10:00:00']);
        $this->paiement(10000, ['resident_id' => 'e2']);
        $montants = fn (string $id) => array_map('floatval', (array) DB::table('departure_settlements')->where('id_decompte', $id)->first(['impute_caution', 'caution_a_restituer', 'solde_debiteur']));

        // Aperçu seul : rien n'est enregistré.
        $this->artisan('departs:recalculer-cautions')->assertSuccessful();
        $this->assertSame(['impute_caution' => 0.0, 'caution_a_restituer' => 0.0, 'solde_debiteur' => 5000.0], $montants('s1'));

        $this->artisan('departs:recalculer-cautions', ['--appliquer' => true])->assertSuccessful();
        $this->assertSame(['impute_caution' => 5000.0, 'caution_a_restituer' => 19000.0, 'solde_debiteur' => 0.0], $montants('s1'));
        // Caution déjà restituée : signalée, jamais modifiée.
        $this->assertSame(0.0, $montants('s2')['caution_a_restituer']);
    }
}
