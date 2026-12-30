<?php

namespace Tests\Feature;

use App\Models\AssignationChambre;
use App\Models\Batiment;
use App\Models\Campagne;
use App\Models\Chambre;
use App\Models\Cite;
use App\Models\DemandeEtudiant;
use App\Models\Etudiant;
use App\Models\Lit;
use App\Models\User;
use App\Services\EtudiantDashboard;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** Tableau de bord React de l'espace étudiant (Etudiant/TableauDeBord) et réponse à la proposition de chambre. */
class StudentDashboardTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');
        $settings = new \App\Models\ConfigApp(['app_name' => 'Residence test']);
        $settings->setRelation('region', null)->setRelation('ville', null);
        $this->mock(\App\Repositories\Interfaces\ConfigAppRepositoryInterface::class)
            ->shouldReceive('getConfig')->andReturn($settings);
        $this->withoutMiddleware([\App\Http\Middleware\EnforceSystemSecurity::class, \App\Http\Middleware\LogUserActivity::class]);
        Schema::create('assignation_chambres', function (Blueprint $t) {
            $t->string('id_assignation')->primary();
            $t->string('chambre_id')->nullable();
            $t->timestamp('date_fin')->nullable();
        });
    }

    private function etudiant(DemandeEtudiant $demande, array $assignations = []): Etudiant
    {
        $etudiant = new Etudiant(['id_etudiant' => 'student', 'name' => 'Étudiant test']);
        $etudiant->setRelation('derniereDemande', $demande)
            ->setRelation('demandes', collect([$demande]))
            ->setRelation('assignationsChambre', collect($assignations))
            ->setRelation('assignationActive', null);

        return $etudiant;
    }

    public function test_resident_view_shows_room_rent_and_unpaid_balance(): void
    {
        $demande = (new DemandeEtudiant(['id_demande' => 'request', 'campagne_id' => 'campaign', 'statut_demande' => 'Acceptée']))
            ->setRelation('documents', collect());
        $chambre = (new Chambre(['id_chambre' => 'room', 'numero_chambre' => 'B12']))
            ->setRelation('batiment', new Batiment(['name' => 'Bâtiment B']))
            ->setRelation('typeChambre', null)
            ->setRelation('cite', null);
        $assignation = (new AssignationChambre(['id_assignation' => 'stay', 'campagne_id' => 'campaign', 'statut' => 'confirmee', 'date_assignation' => '2026-09-01']))
            ->setRelation('chambre', $chambre)
            ->setRelation('lit', new Lit(['numero' => 2]));

        $props = app(EtudiantDashboard::class)->props(
            $this->etudiant($demande, [$assignation]),
            new Campagne(['annee_campagne' => '2026-2027']),
            ['stats' => ['total_impayes' => 30000, 'nb_impayes' => 2], 'paiements' => collect(), 'prochainPaiement' => ['libelle' => 'Novembre 2026']],
            collect(),
        );

        $this->assertNull($props['demande']);
        $this->assertSame([], $props['resident']['infos']['services']);
        $this->assertSame([], $props['resident']['infos']['telephones']);
        $this->assertSame(['code' => 'Acceptée', 'libelle' => 'Acceptée', 'ton' => 'green'], $props['statut']);
        $this->assertSame('B12', $props['resident']['chambre']);
        $this->assertSame('Lit 2', $props['resident']['lit']);
        $this->assertSame('Bâtiment B', $props['resident']['batiment']);
        $this->assertSame(2, $props['resident']['nbImpayes']);
        $this->assertStringContainsString('30 000', $props['resident']['resteAPayer']);
        $this->assertSame('Attribution de la chambre B12', $props['resident']['activites'][0]['texte']);
        $this->assertSame(route('etudiants.dashboard', ['section' => 'paiements']), $props['resident']['urls']['paiements']);
    }

    public function test_former_resident_sees_the_readmission_instead_of_the_resident_view(): void
    {
        Schema::create('departure_requests', function (Blueprint $t) {
            $t->string('id_demande_sortie')->primary();
            foreach (['etudiant_id', 'assignation_id', 'chambre_id', 'motif', 'statut'] as $champ) $t->string($champ)->nullable();
            $t->date('date_sortie_prevue')->nullable();
            $t->timestamps();
        });
        Schema::create('departure_settlements', function (Blueprint $t) {
            $t->string('id_decompte')->primary();
            foreach (['demande_sortie_id', 'etat_des_lieux_id'] as $champ) $t->string($champ)->nullable();
            foreach (['caution_a_restituer', 'solde_debiteur'] as $champ) $t->decimal($champ, 12, 2)->default(0);
            $t->timestamp('date_restitution')->nullable();
            $t->timestamps();
        });
        Schema::create('campagne', function (Blueprint $t) {
            $t->string('id_campagne')->primary();
            foreach (['libelle', 'annee_campagne', 'statut'] as $champ) $t->string($champ)->nullable();
            $t->boolean('readmission')->nullable();
            $t->date('date_echeance_demande')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('chambre', function (Blueprint $t) {
            $t->string('id_chambre')->primary();
            $t->softDeletes();
        });
        DB::table('departure_requests')->insert(['id_demande_sortie' => 'depart', 'etudiant_id' => 'student', 'assignation_id' => 'stay', 'motif' => 'fin_etudes', 'statut' => 'cloturee', 'date_sortie_prevue' => '2026-12-10']);
        DB::table('departure_settlements')->insert(['id_decompte' => 'decompte', 'demande_sortie_id' => 'depart', 'caution_a_restituer' => 24000]);
        // Seule la campagne ouverte aux réadmissions est proposée.
        DB::table('campagne')->insert([
            ['id_campagne' => 'adm', 'libelle' => 'Nouvelles admissions', 'annee_campagne' => '2027-2028', 'statut' => 'active', 'readmission' => false],
            ['id_campagne' => 'readm', 'libelle' => 'Réadmission', 'annee_campagne' => '2027-2028', 'statut' => 'active', 'readmission' => true],
        ]);
        $this->mock(\App\Http\Services\ReadmissionService::class)->shouldReceive('ensureCanApply')->andReturnUsing(function ($etudiant, $campagne) {
            if ($campagne->statut !== 'active') throw \Illuminate\Validation\ValidationException::withMessages(['campagne_id' => 'Réadmission refusée.']);
        });

        $demande = (new DemandeEtudiant(['id_demande' => 'request', 'campagne_id' => 'campaign', 'statut_demande' => 'Acceptée', 'etat_dossier' => 'cloture']))
            ->setRelation('documents', collect());
        $sejour = (new AssignationChambre(['id_assignation' => 'stay', 'campagne_id' => 'campaign', 'statut' => 'annulee', 'date_assignation' => '2026-09-01', 'date_fin' => '2026-12-11']))
            ->setRelation('chambre', (new Chambre(['id_chambre' => 'room', 'numero_chambre' => 'B12']))->setRelation('batiment', null)->setRelation('cite', null));
        $props = fn () => app(EtudiantDashboard::class)->props($this->etudiant($demande, [$sejour]), new Campagne(['annee_campagne' => '2026-2027']), [], collect());

        $resultat = $props();
        $this->assertNull($resultat['resident']);
        $this->assertNull($resultat['demande']);
        $ancien = $resultat['ancienResident'];
        $this->assertSame(['B12', '11 décembre 2026', 'Fin des études'], [$ancien['chambre'], $ancien['sortieLe'], $ancien['motif']]);
        $this->assertTrue($ancien['cautionARestituer']);
        $this->assertFalse($ancien['cautionConservee']);
        $this->assertSame([['libelle' => 'Réadmission – 2027-2028', 'dateLimite' => null]], $ancien['readmission']['campagnes']);
        $this->assertSame(route('etudiants.remboursement-caution.decompte', 'depart'), $ancien['urls']['decompte']);

        // Plus de campagne : le message remplace le bouton.
        DB::table('campagne')->where('id_campagne', 'readm')->update(['statut' => 'terminer']);
        $this->assertSame([], $props()['ancienResident']['readmission']['campagnes']);
        $this->assertStringContainsString('Aucune campagne de réadmission', $props()['ancienResident']['readmission']['message']);

        // Réadmission déposée, même sur la campagne de l'ancien séjour : suivi de la demande, jamais la vue résident.
        $demande->etat_dossier = 'soumis';
        $resultat = $props();
        $this->assertNull($resultat['resident']);
        $this->assertNull($resultat['ancienResident']);
        $this->assertNotNull($resultat['demande']);
    }

    public function test_practical_information_uses_the_current_residence_and_its_own_contact_details(): void
    {
        $responsable = new User([
            'name' => 'Responsable cité',
            'telephone_principal' => '0777889900',
            'email' => 'responsable@example.test',
        ]);
        $residence = (new Cite([
            'name' => 'Cité B',
            'adresse' => 'Boulevard du campus',
            'telephone1' => '0700000001',
            'telephone2' => '0500000002',
            'telephone3' => '0100000003',
            'wifi_gratuit' => true,
            'salle_etude' => false,
            'infirmerie' => true,
            'restaurant' => true,
        ]))->setRelation('responsable', $responsable);
        $batiment = (new Batiment(['name' => 'Bâtiment B']))
            ->setRelation('cite', $residence);
        $chambre = (new Chambre(['numero_chambre' => 'B12']))
            ->setRelation('cite', null)
            ->setRelation('batiment', $batiment);

        $infos = app(EtudiantDashboard::class)->informationsPratiques($chambre);

        $this->assertSame([
            'residence' => 'Cité B',
            'adresse' => 'Boulevard du campus',
            'chambre' => 'Chambre B12',
            'responsable' => 'Responsable cité',
            'telephoneResponsable' => '0777889900',
            'emailResponsable' => 'responsable@example.test',
            'telephones' => ['0700000001', '0500000002', '0100000003'],
            'services' => ['Wi-Fi gratuit', 'Infirmerie', 'Restaurant'],
        ], $infos);

        $residence->telephone2 = '+225 07 00 00 00 01';
        $this->assertSame(['0700000001', '0100000003'],
            app(EtudiantDashboard::class)->informationsPratiques($chambre)['telephones']);
    }

    public function test_request_view_offers_a_decision_only_for_a_pre_allocated_request(): void
    {
        $campagne = new Campagne(['annee_campagne' => '2026-2027', 'date_echeance_demande' => '2026-11-30']);
        $demande = (new DemandeEtudiant(['id_demande' => 'request', 'campagne_id' => 'campaign', 'statut_demande' => 'En_attente',
            'etat_dossier' => 'pre_attribue', 'assignation_id' => 'offer']))
            ->setRelation('documents', collect([
                new \App\Models\DocumentEtudiant(['id_document' => 1, 'type_document' => 'Bulletin', 'statut' => 'valide']),
                new \App\Models\DocumentEtudiant(['id_document' => 2, 'type_document' => 'Certificat', 'statut' => 'en_verification']),
            ]));

        $props = app(EtudiantDashboard::class)->props($this->etudiant($demande), $campagne, [], collect());

        $this->assertNull($props['resident']);
        $this->assertSame('amber', $props['statut']['ton']);
        // Pré-attribué : une chambre est proposée (encadré de réponse), plus d'attente d'attribution ; documents à 50 %.
        $this->assertFalse($props['demande']['enAttenteAttribution']);
        $this->assertSame(50, $props['demande']['documentsPourcentage']);
        $this->assertSame(['valide', 'en_attente'], array_column($props['demande']['documents'], 'statut'));
        $this->assertSame('offer', $props['demande']['decision']['assignationId']);
        $this->assertSame(route('etudiants.validation-demande', ['idDemande' => 'request']), $props['demande']['decision']['url']);
        $this->assertStringStartsWith('2026-11-30T23:59:59', $props['demande']['echeanceIso']);

        // Dossier recevable ou admis à loger : aucune réponse attendue de l'étudiant.
        foreach (['eligible', 'confirme'] as $etat) {
            $demande->etat_dossier = $etat;
            $props = app(EtudiantDashboard::class)->props($this->etudiant($demande), $campagne, [], collect());
            $this->assertNull($props['demande']['decision']);
            // Pas encore de chambre : l'étudiant voit « En attente d'attribution de chambre ».
            $this->assertTrue($props['demande']['enAttenteAttribution']);
        }

        // Dossier refusé : plus d'attente d'attribution.
        $demande->etat_dossier = 'refuse';
        $this->assertFalse(app(EtudiantDashboard::class)->props($this->etudiant($demande), $campagne, [], collect())['demande']['enAttenteAttribution']);
    }

    public function test_refusal_without_reason_returns_a_field_error(): void
    {
        $this->actingAs(new Etudiant(['id_etudiant' => 'student', 'name' => 'Étudiant test']), 'etudiant');

        $this->from(route('etudiants.dashboard'))
            ->post(route('etudiants.validation-demande', ['idDemande' => 'request']), ['action' => 'refuser', 'assignation_id' => 'offer'])
            ->assertRedirect(route('etudiants.dashboard'))
            ->assertSessionHasErrors(['motif_refus' => 'Indiquez le motif du refus.']);
    }
}
