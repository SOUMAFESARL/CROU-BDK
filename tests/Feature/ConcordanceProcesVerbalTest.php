<?php

namespace Tests\Feature;

use App\Http\Services\Eligibilite\ConformiteDemande;
use App\Http\Services\Eligibilite\RecevabiliteDemandes;
use App\Http\Services\ProcesVerbaux\ConcordanceProcesVerbal;
use App\Models\DemandeEtudiant;
use App\Models\Etudiant;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Concordance d'une demande avec le procès-verbal (croisement par matricule) : un écart entre les valeurs saisies par
 * l'étudiant et sa ligne du PV rend la demande irrecevable ; pas de contrôle sans matricule, pour un étudiant venant de
 * la Terminale ou absent des PV de la campagne.
 */
class ConcordanceProcesVerbalTest extends \Tests\Support\DossierTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        (require database_path('migrations/2026_11_30_000002_create_proces_verbaux_table.php'))->up();
        (require database_path('migrations/2026_11_30_000004_add_credits_valides_to_proces_verbaux_table.php'))->up();
        (require database_path('migrations/2026_11_30_000005_create_proces_verbaux_import_campagnes_table.php'))->up();
        (require database_path('migrations/2026_11_30_000006_add_civilite_to_proces_verbaux_table.php'))->up();
        Schema::table('etudiants', fn (Blueprint $t) => $t->string('matricule')->nullable());
        Schema::table('niveau_etude', fn (Blueprint $t) => $t->string('abreviation')->nullable());
        Schema::table('demande', function (Blueprint $t) {
            $t->string('annee_academique_precedent')->nullable();
            $t->string('niveau_etude_precedent_code')->nullable();
            $t->string('filiere_code')->nullable();
            $t->decimal('moyenne', 10, 2)->default(0);
            $t->integer('credit_valider')->nullable();
            $t->boolean('boursier')->default(false);
        });
        Schema::create('filiere', function (Blueprint $t) {
            $t->increments('id_filiere');
            $t->string('code_filiere');
            $t->string('name')->nullable();
            $t->timestamps();
        });
        DB::table('filiere')->insert(['id_filiere' => 1, 'code_filiere' => 'INFO', 'name' => 'Informatique']);
        DB::table('niveau_etude')->insert([
            ['id_niveau_etude' => 'l1', 'name' => 'Licence 1', 'abreviation' => 'L1'],
            ['id_niveau_etude' => 'tle', 'name' => 'Terminale', 'abreviation' => 'Tle'],
        ]);
        DB::table('etudiants')->where('id_etudiant', 'student')->update(['nom' => 'KOUASSI', 'prenoms' => 'Ama Élise', 'name' => 'KOUASSI Ama Élise', 'matricule' => 'ci 2025 0001']);

        DB::table('proces_verbaux_imports')->insert(['id_import' => 'pv-l1', 'titre' => 'PV L1 Informatique', 'fichier' => 'pv.csv', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('proces_verbaux_import_campagnes')->insert(['import_id' => 'pv-l1', 'campagne_id' => 'campaign']);
        DB::table('proces_verbaux')->insert([
            'id_proces_verbal' => 'ligne-1', 'import_id' => 'pv-l1', 'matricule' => 'CI20250001', 'civilite' => 'Homme',
            'nom' => 'Kouassi', 'prenoms' => 'Ama Elise', 'filiere' => 'INFORMATIQUE', 'niveau' => 'L1', 'rang' => 3,
            'moyenne' => 12.5, 'pourcentage_ue' => 80, 'credits_valides' => 48, 'annee' => '2025-2026',
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function demande(array $valeurs = []): DemandeEtudiant
    {
        DB::table('demande')->insert($valeurs + [
            'id_demande' => 'demande-1', 'etudiant_id' => 'student', 'campagne_id' => 'campaign', 'etat_dossier' => 'soumis',
            'annee_academique_precedent' => '2025-2026', 'niveau_etude_precedent_code' => 'l1', 'filiere_code' => '1',
            'moyenne' => 12.5, 'credit_valider' => 48, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return DemandeEtudiant::findOrFail($valeurs['id_demande'] ?? 'demande-1');
    }

    private function comparer(DemandeEtudiant $demande): ?array
    {
        return app(ConcordanceProcesVerbal::class)->comparer(Etudiant::findOrFail('student'), $demande);
    }

    public function test_valeurs_conformes_au_pv(): void
    {
        // Matricule saisi avec des espaces et en minuscules, nom sans accents, filière en majuscules, niveau en sigle.
        $resultat = $this->comparer($this->demande());

        $this->assertSame([], $resultat['ecarts']);
        $this->assertSame('PV L1 Informatique', $resultat['import']);
    }

    public function test_ecarts_avec_le_pv(): void
    {
        DB::table('etudiants')->where('id_etudiant', 'student')->update(['genre_id' => 2]);
        $resultat = $this->comparer($this->demande(['moyenne' => 14, 'credit_valider' => 54, 'niveau_etude_precedent_code' => null]));

        $this->assertSame(['Civilité', 'Niveau', 'Moyenne', 'Crédits validés'], array_column($resultat['ecarts'], 'champ'));
        $this->assertSame(['champ' => 'Moyenne', 'etudiant' => '14/20', 'pv' => '12,5/20'], $resultat['ecarts'][2]);
        $this->assertSame('non renseigné', $resultat['ecarts'][1]['etudiant']);
    }

    public function test_pas_de_controle_sans_matricule_apres_la_terminale_ou_hors_pv(): void
    {
        $this->assertNull($this->comparer($this->demande(['niveau_etude_precedent_code' => 'tle', 'moyenne' => 15])));

        DB::table('etudiants')->where('id_etudiant', 'student')->update(['matricule' => null]);
        $this->assertNull($this->comparer($this->demande(['id_demande' => 'demande-2', 'moyenne' => 15])));

        DB::table('etudiants')->where('id_etudiant', 'student')->update(['matricule' => 'AUTRE']);
        $this->assertNull($this->comparer($this->demande(['id_demande' => 'demande-3', 'moyenne' => 15])));

        // PV rattaché à une autre campagne : pas de contrôle.
        DB::table('etudiants')->where('id_etudiant', 'student')->update(['matricule' => 'CI20250001']);
        DB::table('proces_verbaux_import_campagnes')->update(['campagne_id' => 'autre']);
        $this->assertNull(app(ConcordanceProcesVerbal::class)->comparer(Etudiant::findOrFail('student'), DemandeEtudiant::findOrFail('demande-3')));
    }

    public function test_c2_retient_les_n_premiers_candidats_au_rang_du_pv(): void
    {
        // Modèle CROU : C2 actif, 5 premiers par filière et niveau. Le 1er du PV (ligne-1, « student ») n'a pas de demande.
        $volets = [];
        $lignes = [];
        foreach (['r2' => 2, 'r3' => 3, 'r4' => 4, 'r5' => 5, 'r6' => 6, 'r7' => 7, 'autre-filiere' => 9, 'sans-pv' => null] as $id => $rang) {
            DB::table('etudiants')->insert(['id_etudiant' => $id, 'genre_id' => 1, 'name' => $id, 'matricule' => 'M-'.$id]);
            DB::table('demande')->insert([
                'id_demande' => 'd-'.$id, 'etudiant_id' => $id, 'campagne_id' => 'campaign', 'etat_dossier' => 'soumis',
                'annee_academique_precedent' => '2025-2026', 'niveau_etude_precedent_code' => 'l1',
                'filiere_code' => $id === 'autre-filiere' ? '2' : '1', 'moyenne' => $rang === null ? 19 : 20 - $rang,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            if ($rang !== null) {
                $lignes[] = [
                    'id_proces_verbal' => 'l-'.$id, 'import_id' => 'pv-l1', 'matricule' => 'M-'.$id, 'nom' => $id, 'prenoms' => '',
                    'filiere' => 'Informatique', 'niveau' => 'L1', 'rang' => $rang, 'moyenne' => 20 - $rang, 'pourcentage_ue' => 80,
                    'annee' => '2025-2026', 'created_at' => now(), 'updated_at' => now(),
                ];
            }
            $volets[$id] = 'readmission';
        }
        DB::table('proces_verbaux')->insert($lignes);

        $etudiants = Etudiant::with('derniereDemande.campagne')->whereIn('id_etudiant', array_keys($volets))->get();
        $classement = app(\App\Http\Services\Eligibilite\ClassementProvisoire::class)
            ->classer($etudiants, \App\Models\Campagne::findOrFail('campaign'), $volets)['readmission'];

        $resume = collect($classement)->map(fn (array $ligne) => [(string) $ligne['etudiant']->getKey(), $ligne['categorie']['code'], $ligne['rang_pv']])->all();
        $this->assertSame([
            ['r2', 'C2', 2], ['r3', 'C2', 3], ['r4', 'C2', 4], ['r5', 'C2', 5], ['r6', 'C2', 6],
            ['autre-filiere', 'C2', 9],
            // Au-delà des 5 premiers candidats du groupe, ou sans ligne au PV : places restantes, à la moyenne.
            ['sans-pv', 'C6', null], ['r7', 'C6', null],
        ], $resume);
    }

    public function test_un_ecart_rend_la_demande_irrecevable(): void
    {
        $demande = $this->demande(['moyenne' => 14]);
        $regle = collect(app(ConformiteDemande::class)->evaluer(Etudiant::findOrFail('student'), $demande, true)['regles'])
            ->firstWhere('label', 'Concordance avec le PV');

        $this->assertSame('nok', $regle['etat']);
        $this->assertSame('Valeurs du PV « PV L1 Informatique » (2025-2026)', $regle['campagne']);
        $this->assertStringContainsString('Moyenne : 14/20 (PV : 12,5/20)', $regle['etudiant']);

        $etudiant = Etudiant::with('derniereDemande.campagne')->findOrFail('student');
        $this->assertContains('student', app(RecevabiliteDemandes::class)->classer([$etudiant])['rejetees']);
    }
}
