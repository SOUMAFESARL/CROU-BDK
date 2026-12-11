<?php

namespace Tests\Feature;

use App\Http\Services\Eligibilite\ConformiteDemande;
use App\Models\DemandeEtudiant;
use App\Models\Etudiant;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Critère « Loyers à jour » de la réadmission : mois payés pendant le séjour précédent, avance versée avant
 * l'attribution comprise, même si les deux campagnes portent sur la même année universitaire.
 */
class LoyersReadmissionTest extends \Tests\Support\DossierTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Schema::table('campagne', function (Blueprint $t) {
            foreach (['annee_campagne' => 'string', 'admission' => 'boolean', 'readmission' => 'boolean'] as $colonne => $type) {
                if (! Schema::hasColumn('campagne', $colonne)) {
                    $t->{$type}($colonne)->nullable();
                }
            }
        });
        Schema::dropIfExists('loyers');
        Schema::create('loyers', function (Blueprint $t) {
            $t->string('id_loyer')->primary();
            foreach (['etudiant_id', 'assignation_id', 'statut', 'annee_universitaire'] as $f) $t->string($f)->nullable();
            $t->decimal('solde_restant', 10, 2)->default(0);
            $t->integer('mois_facturation'); $t->integer('annee_facturation');
            $t->softDeletes(); $t->timestamps();
        });
        Schema::dropIfExists('paiements');
        Schema::create('paiements', function (Blueprint $t) {
            $t->string('id_paiement')->primary();
            foreach (['resident_id', 'type_paiement', 'contrat_id', 'loyer_id', 'mois', 'statut_paiement'] as $f) $t->string($f)->nullable();
            $t->decimal('montant', 15, 2)->default(0);
            $t->softDeletes(); $t->timestamps();
        });

        // Séjour de la campagne « ancienne », puis demande pour « campaign », la même année universitaire.
        DB::table('campagne')->insert(['id_campagne' => 'ancienne']);
        DB::table('campagne')->update(['annee_campagne' => '2026-2027', 'admission' => false, 'readmission' => true]);
        DB::table('demande')->insert([
            ['id_demande' => 'd1', 'etudiant_id' => 'student', 'campagne_id' => 'ancienne', 'etat_dossier' => 'cloture', 'created_at' => '2026-10-01 10:00:00'],
            ['id_demande' => 'd2', 'etudiant_id' => 'student', 'campagne_id' => 'campaign', 'etat_dossier' => 'soumis', 'created_at' => '2026-12-11 11:00:00'],
        ]);
        DB::table('assignation_chambres')->insert(['id_assignation' => 'a1', 'etudiant_id' => 'student', 'chambre_id' => 'room',
            'campagne_id' => 'ancienne', 'statut' => 'annulee', 'date_assignation' => '2026-12-10 11:35:00', 'date_fin' => '2026-12-11 00:00:00']);
    }

    private function paiement(string $id, array $valeurs): void
    {
        DB::table('paiements')->insert($valeurs + ['id_paiement' => $id, 'resident_id' => 'student', 'type_paiement' => 'avance',
            'contrat_id' => null, 'loyer_id' => null, 'statut_paiement' => 'valide', 'created_at' => '2026-12-10 11:27:00']);
    }

    private function loyer(string $id, array $valeurs): void
    {
        DB::table('loyers')->insert($valeurs + ['id_loyer' => $id, 'etudiant_id' => 'student', 'assignation_id' => 'a1', 'statut' => 'actif',
            'annee_universitaire' => '2026-2027', 'solde_restant' => 0, 'annee_facturation' => 2027]);
    }

    private function critere(): array
    {
        $regles = app(ConformiteDemande::class)->evaluer(Etudiant::findOrFail('student'), DemandeEtudiant::findOrFail('d2'), false)['regles'];
        $critere = collect($regles)->firstWhere('label', 'Loyers à jour');

        return [$critere['campagne'], $critere['etudiant'], $critere['etat']];
    }

    public function test_l_avance_versee_avant_l_attribution_compte_comme_des_loyers(): void
    {
        $this->paiement('p1', ['mois' => '["12-2026","01-2027"]']);
        $this->paiement('p2', ['type_paiement' => 'caution', 'mois' => '[]']);

        $this->assertSame(['≥ 10 mois payés (2026-2027)', '2 mois payés', 'nok'], $this->critere());
    }

    public function test_avance_et_loyers_soldes_comptes_une_seule_fois_par_mois(): void
    {
        $this->paiement('p1', ['mois' => '["12-2026","01-2027"]']);
        // Janvier couvert par l'avance et facturé ; février soldé ; mars versé en partie (non payé).
        $this->loyer('l1', ['mois_facturation' => 1, 'solde_restant' => 8000]);
        $this->loyer('l2', ['mois_facturation' => 2]);
        $this->loyer('l3', ['mois_facturation' => 3, 'solde_restant' => 3000]);
        $this->paiement('p2', ['type_paiement' => 'loyer', 'mois' => '["02-2027","03-2027"]', 'contrat_id' => 'a1']);

        $this->assertSame('3 mois payés', $this->critere()[1]);
    }

    public function test_dix_mois_payes_sont_conformes(): void
    {
        $this->paiement('p1', ['mois' => '["10-2026","11-2026","12-2026","01-2027","02-2027","03-2027","04-2027","05-2027","06-2027","07-2027"]']);

        $this->assertSame(['10 mois payés', 'ok'], array_slice($this->critere(), 1));
    }

    public function test_paiements_non_valides_ou_de_la_campagne_demandee_ignores(): void
    {
        $this->paiement('p1', ['mois' => '["12-2026"]', 'statut_paiement' => 'annule']);
        // Avance de la nouvelle campagne, versée après le dépôt de la demande de réadmission.
        $this->paiement('p2', ['mois' => '["01-2027"]', 'created_at' => '2026-12-12 09:00:00']);
        // Loyer facturé sur l'attribution de la nouvelle campagne.
        DB::table('assignation_chambres')->insert(['id_assignation' => 'a2', 'etudiant_id' => 'student', 'chambre_id' => 'room',
            'campagne_id' => 'campaign', 'statut' => 'confirmee', 'date_assignation' => '2026-12-12 10:00:00']);
        $this->loyer('l1', ['mois_facturation' => 2, 'assignation_id' => 'a2']);

        $this->assertSame('0 mois payé', $this->critere()[1]);
    }

    public function test_sans_attribution_connue_l_annee_precedente_est_controlee(): void
    {
        DB::table('assignation_chambres')->delete();
        $this->loyer('l1', ['mois_facturation' => 1, 'annee_facturation' => 2026, 'assignation_id' => null, 'annee_universitaire' => '2025-2026']);

        $this->assertSame(['≥ 10 mois payés (2025-2026)', '1 mois payé', 'nok'], $this->critere());
    }
}
