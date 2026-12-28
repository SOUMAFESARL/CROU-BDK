<?php

namespace Tests\Feature;

use App\Http\Controllers\admin\immobilier\residents_contrat\ResidentContratControler;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Mockery;

/** Page React « Résidents & contrats » : filtres, chambre confirmée et actions selon les droits. */
class ResidentsPageTest extends \Tests\Support\DossierTestCase
{
    use \Tests\Support\EditionEtudiantTables;

    protected function setUp(): void
    {
        parent::setUp();
        Schema::table('etudiants', function (Blueprint $t) {
            $t->date('date_inscription')->nullable();
            foreach (['matricule', 'numero_etudiant', 'telephone1', 'telephone2', 'email1', 'email2', 'lieu_naissance', 'nationalite',
                'adresse', 'name_tuteur', 'telephone_tuteur', 'adresse_tuteur'] as $colonne) {
                $t->string($colonne)->nullable();
            }
            $t->date('date_naissance')->nullable();
        });
        $this->creerTablesEditionEtudiant();
        Schema::table('campagne', function (Blueprint $t) {
            $t->string('annee_campagne')->nullable();
        });
        DB::table('etudiants')->update(['statut_inscription' => 'residents']);
        DB::table('etudiants')->where('id_etudiant', 'student')->update(['name' => 'Konan Awa']);
        $this->dossier();
        DB::table('assignation_chambres')->insert([
            ['id_assignation' => 'a1', 'etudiant_id' => 'student', 'chambre_id' => 'room', 'campagne_id' => 'campaign', 'statut' => 'confirmee', 'created_at' => now()],
            ['id_assignation' => 'a2', 'etudiant_id' => 'other', 'chambre_id' => 'room', 'campagne_id' => 'campaign', 'statut' => 'annulee', 'created_at' => now()],
        ]);
    }

    private function agent(array $permissions): void
    {
        $actor = Mockery::mock(\App\Models\User::class)->makePartial();
        $actor->fill(['id_user' => 'limite', 'name' => 'Agent']);
        $actor->shouldReceive('hasPermission')->andReturnUsing(fn ($permission) => in_array($permission, $permissions, true));
        $this->actingAs($actor, 'admin');
    }

    private function page(?string $etat = null, array $query = []): array
    {
        $request = Request::create('/admin/gestion-hebergement/residents_contrat/liste', 'GET', $query);
        $request->headers->set('X-Inertia', 'true');
        $request->setUserResolver(fn ($guard = null) => auth('admin')->user());
        $this->app->instance('request', $request);

        return app()->call([app(ResidentContratControler::class), 'liste'], ['request' => $request, 'etat' => $etat])
            ->toResponse($request)->getData(true);
    }

    public function test_liste_des_residents_avec_chambre_confirmee(): void
    {
        $this->agent(['hebergement.residents.view', 'hebergement.residents.attribuer']);

        $lit = DB::table('lits')->insertGetId(['chambre_id' => 'room', 'numero' => 2]);
        DB::table('assignation_chambres')->where('id_assignation', 'a1')->update(['lit_id' => $lit]);

        $page = $this->page('residents', ['campagne' => 'toutes']);

        $this->assertSame('Admin/Hebergement/Residents/Index', $page['component']);
        $props = $page['props'];
        $this->assertSame('residents', $props['etat']);
        $this->assertSame(['residents' => 2, 'admis_a_loger' => 0], $props['stats']);
        $this->assertSame(['personnel' => false, 'historique' => false], $props['colonnes']);
        $this->assertSame(10, $props['residents']['per_page']);

        $lignes = collect($props['residents']['data'])->keyBy('id');
        $this->assertSame('room', $lignes['student']['chambre']['numero']);
        $this->assertSame(2, $lignes['student']['chambre']['lit']);
        $this->assertNull($lignes['other']['chambre']);
        $this->assertNull($lignes['student']['personnel']);

        $urls = $lignes['student']['urls'];
        $this->assertStringContainsString('/contrat', $urls['contrat']);
        $this->assertArrayNotHasKey('allouer', $urls);
        $this->assertNotNull($urls['dossier']);
        $this->assertArrayNotHasKey('traiter', $urls);
    }

    public function test_actions_masquees_sans_droits_et_filtre_inconnu(): void
    {
        $this->agent(['hebergement.residents.view']);

        $props = $this->page('nimporte')['props'];

        $this->assertSame('residents', $props['etat']);
        $urls = collect($props['residents']['data'])->firstWhere('id', 'student')['urls'];
        $this->assertArrayNotHasKey('allouer', $urls);
        $this->assertNotNull($urls['contrat']);
        $this->assertArrayNotHasKey('attributions', $props['urls']);
        $this->assertNull($props['urls']['admissionDirecte']);
    }

    public function test_modification_des_informations_d_un_etudiant(): void
    {
        $this->agent(['hebergement.residents.view', 'hebergement.residents.update', 'hebergement.admissions.create']);
        DB::table('etudiants')->where('id_etudiant', 'other')->update(['matricule' => 'M-002', 'telephone1' => '0700000002']);

        $props = $this->page('residents')['props'];
        $ligne = collect($props['residents']['data'])->firstWhere('id', 'student');
        // Modification plus proposée dans la liste, même avec le droit : ni action, ni valeurs, ni référentiels.
        $this->assertArrayNotHasKey('modifier', $ligne['urls']);
        $this->assertArrayNotHasKey('edition', $ligne);
        $this->assertArrayNotHasKey('options', $props);
        $this->assertNotNull($props['urls']['admissionDirecte']);

        $donnees = ['nom' => 'Konan', 'prenoms' => 'Awa Marie', 'genre_id' => 2, 'matricule' => 'M-001', 'telephone1' => '0700000001',
            'email1' => 'awa@example.com', 'date_naissance' => '2003-05-12', 'lieu_naissance' => 'Bondoukou'];
        $this->put(route('admin.hebergement.residents_contrat.update_etudiant', ['etudiant' => 'student']), $donnees)
            ->assertSessionHasNoErrors()->assertSessionHas('success');

        $etudiant = DB::table('etudiants')->where('id_etudiant', 'student')->first();
        $this->assertSame('Konan Awa Marie', $etudiant->name);
        $this->assertSame('awa@example.com', $etudiant->email1);
        $this->assertSame('Bondoukou', $etudiant->lieu_naissance);
        $this->assertSame('residents', $etudiant->statut_inscription);

        // Matricule et téléphone déjà utilisés par un autre étudiant : refusés.
        $this->put(route('admin.hebergement.residents_contrat.update_etudiant', ['etudiant' => 'student']),
            ['matricule' => 'M-002', 'telephone1' => '0700000002'] + $donnees)
            ->assertSessionHasErrors(['matricule', 'telephone1']);
    }

    public function test_modification_de_toutes_les_informations_et_de_la_demande(): void
    {
        $this->agent(['hebergement.residents.view', 'hebergement.residents.update']);
        $etatAvant = DB::table('demande')->where('etudiant_id', 'student')->value('etat_dossier');

        $donnees = ['nom' => 'Konan', 'prenoms' => 'Awa', 'genre_id' => 2, 'matricule' => 'M-001', 'telephone1' => '0700000001',
            'groupe_sanguin_id' => 1, 'type_piece_id' => 1, 'numero_piece' => 'CI0001', 'date_expiration' => '2034-01-10',
            'regions_id' => 1, 'ville_id' => 10, 'distance' => 120, 'boursier' => true,
            'niveau_etude_precedent_code' => 'L1', 'niveau_etude_actuel_code' => 'L2',
            'filiere_code' => '1', 'moyenne' => '13.5', 'credit_valider' => 45];
        $this->put(route('admin.hebergement.residents_contrat.update_etudiant', ['etudiant' => 'student']), $donnees)
            ->assertSessionHasNoErrors();

        $etudiant = DB::table('etudiants')->where('id_etudiant', 'student')->first();
        $this->assertSame('CI0001', $etudiant->numero_piece);
        $this->assertSame(10, (int) $etudiant->ville_id);
        $this->assertSame(1, (int) $etudiant->boursier);
        $demande = DB::table('demande')->where('etudiant_id', 'student')->first();
        $this->assertSame('L2', $demande->niveau_etude_actuel_code);
        $this->assertSame('1', (string) $demande->filiere_code);
        $this->assertEquals(13.5, (float) $demande->moyenne);
        $this->assertSame(45, (int) $demande->credit_valider);
        $this->assertSame(1, (int) $demande->boursier);
        // L'état du dossier n'est jamais modifié par ce formulaire.
        $this->assertSame($etatAvant, $demande->etat_dossier);

        // Ville hors de la région, date d'expiration invalide, niveau inconnu : refusés.
        $this->put(route('admin.hebergement.residents_contrat.update_etudiant', ['etudiant' => 'student']),
            ['ville_id' => 20, 'date_expiration' => 'pas-une-date', 'niveau_etude_actuel_code' => 'X'] + $donnees)
            ->assertSessionHasErrors(['ville_id', 'date_expiration', 'niveau_etude_actuel_code']);

        // Informations absentes du formulaire de demande initiale : ignorées.
        $this->put(route('admin.hebergement.residents_contrat.update_etudiant', ['etudiant' => 'student']),
            ['allergies' => true, 'name_tuteur' => 'Konan Yao', 'telephone2' => '0700000009'] + $donnees)
            ->assertSessionHasNoErrors();
        $etudiant = DB::table('etudiants')->where('id_etudiant', 'student')->first();
        $this->assertSame(0, (int) $etudiant->allergies);
        $this->assertNull($etudiant->name_tuteur);
        $this->assertNull($etudiant->telephone2);

        // Plus boursier : le type de bourse est effacé.
        DB::table('etudiants')->where('id_etudiant', 'student')->update(['type_bourse' => 'Nationale']);
        $this->put(route('admin.hebergement.residents_contrat.update_etudiant', ['etudiant' => 'student']), ['boursier' => false] + $donnees)
            ->assertSessionHasNoErrors();
        $this->assertNull(DB::table('etudiants')->where('id_etudiant', 'student')->value('type_bourse'));
    }

    public function test_modification_refusee_sans_droit(): void
    {
        $this->agent(['hebergement.residents.view']);

        $this->put(route('admin.hebergement.residents_contrat.update_etudiant', ['etudiant' => 'student']), ['name' => 'Pirate'])
            ->assertForbidden();
        $this->assertSame('Konan Awa', DB::table('etudiants')->where('id_etudiant', 'student')->value('name'));
    }

    public function test_liste_des_admis_a_loger_sans_chambre_ni_contrat(): void
    {
        $this->agent(['hebergement.residents.view', 'hebergement.admissions.history']);
        DB::table('etudiants')->where('id_etudiant', 'other')->update(['statut_inscription' => 'en_verification']);

        $props = $this->page('admis_a_loger', ['campagne' => 'toutes'])['props'];
        $this->assertSame(['admis_a_loger', 1], [$props['etat'], $props['stats']['admis_a_loger']]);

        $this->assertSame(1, $props['residents']['total']);
        // Nombre de demandes et contrat : résidents logés seulement ; suivi du dossier conservé.
        $ligne = $props['residents']['data'][0];
        $this->assertNull($ligne['demandes']);
        $this->assertNull($ligne['urls']['contrat']);
        $this->assertNotNull($ligne['urls']['dossier']);
        // Ancienne adresse : redirigée, avec la campagne choisie.
        $this->get('/admin/gestion-hebergement/residents_contrat/liste/en_verification?campagne=toutes')
            ->assertRedirect(route('admin.hebergement.residents_contrat.admission', ['etat' => 'admis_a_loger', 'campagne' => 'toutes']));
        // Pas encore admis à loger (liste définitive non publiée) : pas d'attribution.
        $this->assertNull($props['residents']['data'][0]['urls']['attribuer']);
    }

    public function test_dossier_admis_a_loger_propose_l_attribution_de_chambre(): void
    {
        $dossier = $this->dossier('other');
        $this->workflow->admin($dossier->getKey(), 'eligible');
        $this->confirm('other');
        $this->assertSame('en_verification', DB::table('etudiants')->where('id_etudiant', 'other')->value('statut_inscription'));

        $this->agent(['hebergement.residents.view', 'hebergement.residents.attribuer']);
        $urls = $this->page('admis_a_loger')['props']['residents']['data'][0]['urls'];
        $this->assertSame(route('admin.hebergement.residents_contrat.attribution', ['campagneId' => 'campaign', 'etudiant_id' => 'other']), $urls['attribuer']);

        // Sans le droit d'attribuer : pas d'icône.
        $this->agent(['hebergement.residents.view']);
        $this->assertNull($this->page('admis_a_loger')['props']['residents']['data'][0]['urls']['attribuer']);
    }

    public function test_attribution_proposee_une_fois_caution_et_avance_payees(): void
    {
        $dossier = $this->dossier('other');
        $this->workflow->admin($dossier->getKey(), 'eligible');
        $this->confirm('other');
        Schema::create('type_chambre', function (Blueprint $t) {
            $t->string('id_type_chambre')->primary();
            $t->string('name');
            $t->decimal('montant', 12, 2)->default(0);
            $t->timestamps();
        });
        DB::table('type_chambre')->insert(['id_type_chambre' => 't1', 'name' => 'Double', 'montant' => 8000]);
        Schema::create('paiements', function (Blueprint $t) {
            $t->string('id_paiement')->primary();
            foreach (['resident_id', 'chambre_id', 'type_paiement', 'statut_paiement'] as $champ) {
                $t->string($champ)->nullable();
            }
            $t->decimal('montant', 12, 2)->default(0);
            $t->timestamps();
            $t->softDeletes();
        });
        $payer = fn (string $type, int $montant) => DB::table('paiements')->insert(['id_paiement' => $type, 'resident_id' => 'other',
            'type_paiement' => $type, 'statut_paiement' => 'valide', 'montant' => $montant, 'created_at' => now()->addMinute()]);
        $this->agent(['hebergement.residents.view', 'hebergement.residents.update', 'hebergement.residents.attribuer',
            'hebergement.residents.export', 'hebergement.paiements.view']);
        $ligne = fn () => $this->page('admis_a_loger')['props']['residents']['data'][0];

        // Nouvelle admission : 3 mois de caution et 2 mois d'avance.
        $avant = $ligne();
        $this->assertSame([false, ['caution' => 'non_paye', 'avance' => 'non_paye']], [$avant['paiement']['readmission'], array_column($avant['paiement']['types'], 'statut', 'type')]);
        $this->assertNull($avant['urls']['attribuer']);

        $payer('caution', 24000);
        $payer('avance', 8000);
        $this->assertSame(['caution' => 'paye', 'avance' => 'partiel'], array_column($ligne()['paiement']['types'], 'statut', 'type'));
        $this->assertNull($ligne()['urls']['attribuer']);

        // Filtre « Paiement » : un versement partiel n'est pas un paiement effectué.
        $total = fn (string $paiement, string $etat = 'admis_a_loger') => $this->page($etat, ['paiement' => $paiement])['props']['residents']['total'];
        $this->assertSame([0, 1], [$total('effectue'), $total('non_effectue')]);

        DB::table('paiements')->where('id_paiement', 'avance')->update(['montant' => 16000]);
        $this->assertNotNull($ligne()['urls']['attribuer']);
        $this->assertSame([1, 0], [$total('effectue'), $total('non_effectue')]);
        $this->assertStringContainsString('paiement=effectue', $this->page('admis_a_loger', ['paiement' => 'effectue'])['props']['exports']['excel']);
        // Filtre ignoré pour les résidents logés.
        $this->assertSame('', $this->page('residents', ['paiement' => 'effectue'])['props']['filters']['paiement']);

        // Sans le droit de consulter les paiements : statut sans montants.
        $this->agent(['hebergement.residents.view']);
        $this->assertNull($ligne()['paiement']['types'][0]['verse']);
    }

    public function test_choix_de_la_campagne(): void
    {
        $this->agent(['hebergement.residents.view']);
        DB::table('campagne')->insert(['id_campagne' => 'ancienne', 'annee_campagne' => '2024-2025', 'statut' => 'cloturee', 'created_at' => now()->subYear()]);

        // Par défaut : campagne active ; « student » y a une affectation confirmée, « other » non.
        $props = $this->page('residents')['props'];
        $this->assertSame('campaign', $props['filters']['campagne']);
        $this->assertSame('campaign', $props['campagneActive']['id']);
        $this->assertArrayNotHasKey('campagnes', $props);
        $this->assertSame(['student'], collect($props['residents']['data'])->pluck('id')->all());
        $this->assertSame(1, $props['stats']['residents']);
        $this->assertStringNotContainsString('campagne=', $props['urls']['filtres']['residents']);

        // Autre campagne : liste et indicateurs vides, choix conservé par les liens des indicateurs.
        $props = $this->page('residents', ['campagne' => 'ancienne'])['props'];
        $this->assertSame(0, $props['residents']['total']);
        $this->assertSame(['residents' => 0, 'admis_a_loger' => 0], $props['stats']);
        $this->assertStringContainsString('campagne=ancienne', $props['urls']['filtres']['admis_a_loger']);

        // Toutes les campagnes : aucun filtre.
        $props = $this->page('residents', ['campagne' => 'toutes'])['props'];
        $this->assertNull($props['campagneActive']);
        $this->assertSame(2, $props['residents']['total']);
        $this->assertStringContainsString('campagne=toutes', $props['urls']['filtres']['residents']);
    }

    public function test_filtres_et_choix_proposes(): void
    {
        $this->agent(['hebergement.residents.view']);
        DB::table('etudiants')->where('id_etudiant', 'other')->update(['genre_id' => 2]);
        DB::table('demande')->where('etudiant_id', 'student')->update(['filiere_code' => '1', 'niveau_etude_actuel_code' => 'L2']);
        DB::table('cite')->insert(['id_cite' => 'cite2', 'name' => 'Cité 2', 'statut' => 'actif', 'type_cite_id' => 'mixte']);
        DB::table('batiment')->insert(['id_batiment' => 'b2', 'name' => 'Bâtiment 2', 'cite_id' => 'cite2', 'statut' => 'actif']);
        $this->room('room2', ['cite_id' => 'cite2', 'batiment_id' => 'b2']);
        $ids = fn (array $query, string $etat = 'residents') => collect($this->page($etat, ['campagne' => 'toutes'] + $query)['props']['residents']['data'])->pluck('id')->sort()->values()->all();

        // Une seule cité occupée : ses bâtiments sont proposés d'emblée ; la cité sans résident ne l'est pas.
        $options = $this->page('residents', ['campagne' => 'toutes'])['props']['choixFiltres'];
        $this->assertSame([['cite'], ['building']], [array_column($options['cites'], 'id'), array_column($options['batiments'], 'id')]);
        $this->assertSame([['1'], ['L2']], [array_column($options['filieres'], 'id'), array_column($options['niveaux'], 'id')]);

        $this->assertSame(['student'], $ids(['cite' => 'cite']));
        $this->assertSame(['student'], $ids(['genre' => '1']));
        $this->assertSame(['other'], $ids(['genre' => '2']));
        $this->assertSame(['student'], $ids(['filiere' => '1', 'niveau' => 'L2']));
        // Valeur inconnue : filtre abandonné.
        $this->assertSame(['other', 'student'], $ids(['filiere' => 'inconnue']));

        // Seule la chambre affichée (dernière affectation confirmée) compte.
        DB::table('assignation_chambres')->insert(['id_assignation' => 'a3', 'etudiant_id' => 'student', 'chambre_id' => 'room2',
            'campagne_id' => 'campaign', 'statut' => 'confirmee', 'created_at' => now()->addMinute()]);
        $this->assertSame([], $ids(['cite' => 'cite']));
        $this->assertSame(['student'], $ids(['cite' => 'cite2', 'batiment' => 'b2']));

        // Admis à loger : ni cité ni bâtiment.
        $options = $this->page('admis_a_loger', ['campagne' => 'toutes'])['props']['choixFiltres'];
        $this->assertSame([[], []], [$options['cites'], $options['batiments']]);
    }

    public function test_export_de_la_liste_filtree(): void
    {
        // Consulter la liste ne suffit pas pour l'exporter.
        $this->agent(['hebergement.residents.view']);
        $this->assertNull($this->page('residents', ['campagne' => 'toutes'])['props']['exports']);
        $this->get(route('admin.hebergement.residents_contrat.export', ['etat' => 'residents', 'format' => 'excel']))->assertForbidden();

        $this->agent(['hebergement.residents.view', 'hebergement.residents.export']);
        DB::table('etudiants')->where('id_etudiant', 'other')->update(['name' => 'Yao Jean', 'genre_id' => 2]);
        DB::table('etudiants')->update(['telephone1' => '0700000001']);
        $feuille = function (string $url): string {
            $reponse = $this->get($url)->assertOk();
            $zip = new \ZipArchive;
            $zip->open($reponse->baseResponse->getFile()->getPathname());
            $contenu = $zip->getFromName('xl/worksheets/sheet1.xml');
            $zip->close();

            return $contenu;
        };

        $exports = $this->page('residents', ['campagne' => 'toutes', 'genre' => '1', 'q' => 'konan'])['props']['exports'];
        $this->assertStringContainsString('genre=1', $exports['excel']);
        $this->assertStringContainsString('q=konan', $exports['pdf']);
        $contenu = $feuille($exports['excel']);
        $this->assertStringContainsString('Konan', $contenu);
        $this->assertStringContainsString('room', $contenu);
        $this->assertStringNotContainsString('Yao', $contenu);
        // Sans le droit de voir les données personnelles : pas de téléphone.
        $this->assertStringNotContainsString('0700000001', $contenu);
        $this->assertStringNotContainsString('Téléphone', $contenu);
        $this->assertStringStartsWith('%PDF', $this->get($exports['pdf'])->assertOk()->getContent());

        // Admis à loger : paiements exigés à la place de la chambre.
        DB::table('etudiants')->where('id_etudiant', 'other')->update(['statut_inscription' => 'en_verification']);
        $exports = $this->page('admis_a_loger', ['campagne' => 'toutes'])['props']['exports'];
        $contenu = $feuille($exports['excel']);
        $this->assertStringContainsString('Yao', $contenu);
        $this->assertStringContainsString('Caution', $contenu);
        $this->assertStringNotContainsString('Konan', $contenu);
        $this->assertStringStartsWith('%PDF', $this->get($exports['pdf'])->assertOk()->getContent());

        $this->get('/admin/gestion-hebergement/residents_contrat/export/autre/excel')->assertNotFound();
        $this->agent([]);
        $this->get(route('admin.hebergement.residents_contrat.export', ['etat' => 'residents', 'format' => 'excel']))->assertForbidden();
    }

    public function test_recherche_par_nom_ou_numero_de_chambre(): void
    {
        $this->agent(['hebergement.residents.view']);

        $props = $this->page('residents', ['q' => 'konan'])['props'];
        $this->assertSame(['q' => 'konan', 'campagne' => 'campaign', 'cite' => '', 'batiment' => '', 'genre' => '', 'filiere' => '', 'niveau' => '', 'paiement' => ''], $props['filters']);
        $this->assertSame(['student'], collect($props['residents']['data'])->pluck('id')->all());

        // Chambre « room » : seule l'affectation confirmée compte (celle de « other » est annulée).
        $parChambre = $this->page('residents', ['q' => 'room'])['props']['residents']['data'];
        $this->assertSame(['student'], collect($parChambre)->pluck('id')->all());

        $this->assertSame(0, $this->page('residents', ['q' => 'introuvable'])['props']['residents']['total']);
    }
}
