<?php

namespace Tests\Feature;

use App\Http\Services\DemandeParDerogation;
use App\Http\Services\Eligibilite\ResultatsAdmission;
use App\Models\Campagne;
use App\Models\DemandeEtudiant;
use App\Models\Etudiant;
use App\Models\LienDemandeDerogation;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/** Demande par dérogation (docs/notes/demande-par-derogation.md) : niveaux du volet, placement de la demande, liens temporaires. */
class DemandeParDerogationTest extends \Tests\Support\DossierTestCase
{
    use \Tests\Support\EditionEtudiantTables;

    private DemandeParDerogation $derogations;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Schema::table('etudiants', function (Blueprint $t) {
            $t->string('matricule')->nullable();
            $t->date('date_inscription')->nullable();
        });
        $this->creerTablesEditionEtudiant();
        Schema::table('campagne', function (Blueprint $t) {
            foreach (['libelle', 'annee_campagne', 'periode_debut', 'periode_fin', 'date_echeance_demande'] as $colonne) {
                $t->string($colonne)->nullable();
            }
            $t->timestamp('terminee_at')->nullable();
            $t->boolean('admission')->default(true);
            $t->boolean('readmission')->default(false);
        });
        Schema::table('admission_derogations', function (Blueprint $t) {
            foreach (['etudiant_id', 'campagne_id', 'requested_by', 'requester_name', 'decider_name'] as $colonne) {
                $t->string($colonne)->nullable();
            }
            $t->text('reason')->nullable();
            $t->text('decision_reason')->nullable();
            $t->timestamps();
        });
        // Référentiels du formulaire d'admission (AdmissionFormulaire).
        if (! Schema::hasTable('document_campagne')) {
            Schema::create('document_campagne', function (Blueprint $t) {
                $t->string('id_document_campagne')->primary();
                $t->string('id_campagne');
                $t->string('document_id');
                $t->timestamps();
            });
        }
        if (! Schema::hasTable('document')) {
            Schema::create('document', function (Blueprint $t) {
                $t->string('id_document')->primary();
                $t->string('name');
                $t->string('slug');
                $t->string('format_accepte')->nullable();
                $t->boolean('champs_requis')->default(false);
                $t->integer('ordre_affiche')->default(0);
                $t->timestamps();
            });
        }
        foreach (['2026_11_20_000001_add_approbation_commission_to_demande.php', '2026_11_20_000002_add_attente_commission_to_demande.php',
            '2026_11_20_000003_add_liste_approbation_commission_to_demande.php', '2026_11_20_000004_create_publication_liste_definitive_table.php',
            '2026_11_25_000002_create_resultats_admission_table.php', '2026_11_25_000003_create_resultats_visibilite_table.php',
            '2026_12_18_000002_create_demandes_par_derogation.php', '2026_12_18_000003_add_beneficiaires_to_liens_demande_derogation.php'] as $migration) {
            (require database_path('migrations/'.$migration))->up();
        }
        // Dépôts clos depuis hier : la liste provisoire n'est pas encore approuvée.
        DB::table('campagne')->update(['libelle' => 'Campagne test', 'annee_campagne' => '2026-2027',
            'periode_debut' => today()->subMonth()->toDateString(), 'periode_fin' => today()->subDay()->toDateString()]);
        DB::table('etudiants')->where('id_etudiant', 'student')->update(['name' => 'KONÉ Awa', 'statut_inscription' => 'demande']);
        $this->rattacherPv();
        $this->derogations = app(DemandeParDerogation::class);
    }

    /** Page Inertia : composant et props lus dans data-page (un middleware global reconstruit la réponse). */
    private function page(string $url): array
    {
        $html = $this->get($url)->assertOk()->getContent();
        preg_match('/data-page="([^"]+)"/', $html, $matches);

        return json_decode(html_entity_decode($matches[1] ?? ''), true) ?? [];
    }

    private function campagne(): Campagne
    {
        return Campagne::findOrFail('campaign');
    }

    private function origine(?LienDemandeDerogation $lien = null, ?\App\Models\BeneficiaireLienDerogation $beneficiaire = null): array
    {
        return ['campagne' => $this->campagne(), 'motif' => 'Décision du directeur.', 'auteur_id' => 'agent', 'auteur_nom' => 'Agent', 'lien' => $lien, 'beneficiaire' => $beneficiaire];
    }

    private function jeton(array $cree): string
    {
        return basename(parse_url($cree['url'], PHP_URL_PATH));
    }

    /** Erreur de validation attendue (clé et extrait du message). */
    private function refus(callable $action, string $cle, string $extrait): void
    {
        try {
            $action();
            $this->fail('Accepté alors que « '.$extrait.' » était attendu.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString($extrait, $e->errors()[$cle][0] ?? '');
        }
    }

    /** Liste des demandes validées (admission) approuvée en commission : « other » validé et approuvé. */
    private function approuverListe(): void
    {
        $this->dossier('other');
        $this->workflow->admin($this->workflow->current('other', 'campaign')->getKey(), 'eligible');
        DB::table('demande')->where('etudiant_id', 'other')->update(['date_approbation_commission' => now()->subMinute(), 'liste_approbation_commission' => 'validees']);
    }

    private function publier(): void
    {
        DB::table('publication_liste_definitive')->insert(['id' => 'pub', 'campagne_id' => 'campaign', 'liste' => 'validees', 'volet' => 'admission', 'date_publication' => now()->subMinute()]);
    }

    /** Demande déposée pour « student » puis dérogée (dépôt fait par le formulaire). */
    private function integrer(): string
    {
        $demande = $this->dossier();

        return DB::transaction(fn () => $this->derogations->integrer($demande, $this->campagne(), $this->origine()));
    }

    public function test_niveau_du_volet_selon_le_calendrier_la_commission_et_la_publication(): void
    {
        // Dépôts encore ouverts : pas de demande par dérogation.
        DB::table('campagne')->update(['periode_fin' => today()->addDays(5)->toDateString()]);
        $this->assertSame(DemandeParDerogation::OUVERTE, $this->derogations->etape($this->campagne(), 'admission'));
        $this->assertFalse($this->derogations->disponible($this->campagne()));
        $this->assertNull($this->derogations->contexte($this->campagne(), auth('admin')->user()));

        DB::table('campagne')->update(['periode_fin' => today()->subDay()->toDateString()]);
        $this->assertSame(DemandeParDerogation::PROVISOIRE, $this->derogations->etape($this->campagne(), 'admission'));
        $this->approuverListe();
        $this->assertSame(DemandeParDerogation::COMMISSION, $this->derogations->etape($this->campagne(), 'admission'));
        $this->publier();
        $this->assertSame(DemandeParDerogation::PUBLIEE, $this->derogations->etape($this->campagne(), 'admission'));
        // Publiée : possible même pour une campagne terminée ; une campagne annulée n'accepte rien.
        DB::table('campagne')->update(['statut' => 'terminee']);
        $this->assertSame(DemandeParDerogation::PUBLIEE, $this->derogations->etape($this->campagne(), 'admission'));
        DB::table('campagne')->update(['statut' => 'annulee']);
        $this->assertSame(DemandeParDerogation::INDISPONIBLE, $this->derogations->etape($this->campagne(), 'admission'));
    }

    public function test_liste_provisoire_la_demande_reste_soumise_et_derogee(): void
    {
        $this->assertSame(DemandeParDerogation::PROVISOIRE, $this->integrer());

        $this->assertSame('soumis', DB::table('demande')->where('etudiant_id', 'student')->value('etat_dossier'));
        $derogation = DB::table('admission_derogations')->first();
        $this->assertSame(['integration', 'provisoire', 'approved', 'Décision du directeur.'], [$derogation->type, $derogation->etape, $derogation->status, $derogation->reason]);
        // « Toutes les demandes » : la demande porte le badge « Par dérogation ».
        $ligne = $this->page(route('admin.hebergement.campagnes_admission.admission', ['etat' => 'toutes']))['props']['dossiers']['data'][0];
        $this->assertSame(['student', true], [$ligne['id'], $ligne['par_derogation']]);
        // Indicateur « Demandes par dérogation » : nombre, puis liste restreinte à ces demandes.
        $this->dossier('other');
        $page = $this->page(route('admin.hebergement.campagnes_admission.admission', ['etat' => 'toutes']));
        $this->assertSame([1, 2], [$page['props']['stats']['derogation'], $page['props']['dossiers']['total']]);
        $this->assertStringContainsString('derogation=1', $page['props']['urls']['filtres']['derogation']);
        $filtree = $this->page($page['props']['urls']['filtres']['derogation'])['props'];
        $this->assertSame([true, ['student']], [$filtree['filters']['derogation'], array_column($filtree['dossiers']['data'], 'id')]);
        // Recevable quels que soient ses critères : en tête de la liste provisoire.
        $this->assertContains('student', app(\App\Http\Services\Eligibilite\RecevabiliteDemandes::class)
            ->classer(Etudiant::with('derniereDemande.campagne')->get())['recevables']);
    }

    public function test_apres_l_approbation_la_demande_va_dans_la_liste_definitive(): void
    {
        $this->approuverListe();
        $this->assertSame(DemandeParDerogation::COMMISSION, $this->integrer());

        $demande = DB::table('demande')->where('etudiant_id', 'student')->first();
        $this->assertSame(['eligible', 'validees'], [$demande->etat_dossier, $demande->liste_approbation_commission]);
        $this->assertContains('student', app(\App\Http\Services\Eligibilite\RecevabiliteDemandes::class)
            ->classer(Etudiant::with('derniereDemande.campagne')->get())['definitives']);
        $this->assertSame(0, DB::table(ResultatsAdmission::TABLE)->count());
        // L'historique trace la dérogation.
        $this->assertSame('Dérogation : Décision du directeur.', DB::table('dossier_transitions')->where('demande_id', $demande->id_demande)->orderByDesc('id')->value('motif'));
    }

    public function test_apres_la_publication_l_etudiant_est_admis_a_loger_meme_campagne_terminee(): void
    {
        $this->approuverListe();
        $this->publier();
        DB::table('campagne')->update(['statut' => 'terminee']);
        $this->assertSame(DemandeParDerogation::PUBLIEE, $this->integrer());

        $this->assertSame('confirme', DB::table('demande')->where('etudiant_id', 'student')->value('etat_dossier'));
        $this->assertSame('en_verification', DB::table('etudiants')->where('id_etudiant', 'student')->value('statut_inscription'));
        $resultat = DB::table(ResultatsAdmission::TABLE)->where('etudiant_id', 'student')->first();
        $this->assertSame([ResultatsAdmission::ADMIS, 'admission'], [$resultat->resultat, $resultat->volet]);
    }

    public function test_dossier_ou_chambre_existants_et_depots_ouverts_bloquent(): void
    {
        $this->dossier();
        try {
            $this->derogations->verifierEtudiant(Etudiant::findOrFail('student'), $this->campagne(), 'admission');
            $this->fail('Demande existante non détectée');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('Déroger', $e->errors()['etudiant'][0]);
        }

        DB::table('campagne')->update(['periode_fin' => today()->addDays(5)->toDateString()]);
        $this->expectException(ValidationException::class);
        DB::transaction(fn () => $this->derogations->integrer(DemandeEtudiant::where('etudiant_id', 'student')->firstOrFail(), $this->campagne(), $this->origine()));
    }

    public function test_lien_pour_un_etudiant_identifie_par_son_numero(): void
    {
        $agent = auth('admin')->user();
        $cree = $this->derogations->creerLien($agent, $this->campagne(), 'admission', [' 22etu 0145 '], 'Cas social.', 48);
        $jeton = $this->jeton($cree);
        $lien = $cree['lien'];
        // Seule l'empreinte du jeton est enregistrée ; le numéro est normalisé.
        $this->assertNotSame($jeton, $lien->jeton);
        $this->assertSame(LienDemandeDerogation::empreinte($jeton), $lien->jeton);
        $this->assertSame(['22ETU0145'], $cree['identifiants']);
        $this->assertFalse((bool) $lien->fresh()->plusieurs);
        $this->assertSame(['22ETU0145'], $this->derogations->contexte($this->campagne(), $agent)['liens'][0]['identifiants']);

        // Page publique : le numéro est demandé avant le formulaire.
        $url = route('etudiant.demande_derogation', ['jeton' => $jeton]);
        $this->assertSame('identification', $this->page($url)['props']['etat']);
        $this->post(route('etudiant.demande_derogation.identifier', ['jeton' => $jeton]), ['identifiant' => 'AUTRE01'])->assertSessionHasErrors('identifiant');
        $this->assertSame('identification', $this->page($url)['props']['etat']);
        // Sans identification, l'envoi du formulaire ramène à la page du lien.
        $this->post(route('etudiant.demande_derogation.store', ['jeton' => $jeton]), [])->assertRedirect($url)->assertSessionHas('error');
        $this->post(route('etudiant.demande_derogation.identifier', ['jeton' => $jeton]), ['identifiant' => '22etu0145'])->assertRedirect($url);
        $page = $this->page($url);
        $this->assertSame('Etudiant/Auth/DemandeDerogation', $page['component']);
        $this->assertSame(['formulaire', 'admission', 'campaign', '22ETU0145'], [$page['props']['etat'], $page['props']['volet'], $page['props']['admission']['campagne']['id'], $page['props']['identifiant']]);

        // Admission : le matricule ou le numéro de table du formulaire doit être celui du lien.
        $beneficiaire = $lien->beneficiaires()->firstOrFail();
        $formulaire = \App\Http\Requests\DemandeDerogationAdmissionRequest::create('/', 'POST', ['matricule' => 'AUTRE01']);
        $this->refus(fn () => $this->derogations->deposerAdmission($formulaire, $this->origine($lien, $beneficiaire)), 'matricule', '22ETU0145');

        // Utilisé : il ne sert plus ; la demande reçoit le motif de l'agent.
        $demande = $this->dossier();
        DB::transaction(fn () => $this->derogations->integrer($demande, $this->campagne(), $this->origine($this->derogations->lienUtilisable($jeton), $beneficiaire)));
        $this->assertSame('utilise', $lien->fresh()->statut());
        $this->assertSame((string) $demande->getKey(), $beneficiaire->fresh()->demande_id);
        $page = $this->page($url);
        $this->assertSame('invalide', $page['props']['etat']);
        $this->assertStringContainsString('déjà servi', $page['props']['erreur']);

        // Révoqué, expiré, inconnu.
        $autre = $this->derogations->creerLien($agent, $this->campagne(), 'admission', ['YAO01'], 'Motif.', 2);
        $this->derogations->revoquer($agent, $autre['lien']->getKey());
        $this->assertSame('revoque', $autre['lien']->fresh()->statut());
        $expire = $this->derogations->creerLien($agent, $this->campagne(), 'admission', ['BAMBA01'], 'Motif.', 2);
        $expire['lien']->update(['expire_at' => now()->subMinute()]);
        foreach ([$this->jeton($autre) => 'annulé', $this->jeton($expire) => 'expiré', 'inconnu' => 'pas valide'] as $cle => $raison) {
            $this->refus(fn () => $this->derogations->lienUtilisable($cle), 'lien', $raison);
        }
    }

    public function test_lien_pour_plusieurs_etudiants_une_demande_par_numero(): void
    {
        $agent = auth('admin')->user();
        $this->refus(fn () => $this->derogations->creerLien($agent, $this->campagne(), 'admission', ['A1', '#?'], 'Motif.', 24), 'identifiants', 'non valide');
        $this->refus(fn () => $this->derogations->creerLien($agent, $this->campagne(), 'admission', [' '], 'Motif.', 24), 'identifiants', 'Saisissez');
        // Admission : un numéro d'étudiant qui a déjà une demande pour la campagne est refusé.
        DB::table('etudiants')->where('id_etudiant', 'other')->update(['matricule' => 'MAT 77']);
        $this->dossier('other');
        $this->refus(fn () => $this->derogations->creerLien($agent, $this->campagne(), 'admission', ['A1', 'mat77'], 'Motif.', 24), 'identifiants', 'MAT77');

        $cree = $this->derogations->creerLien($agent, $this->campagne(), 'admission', ['A1', 'b2', 'a1'], 'Motif.', 24);
        $lien = $cree['lien']->fresh();
        $this->assertSame(['A1', 'B2'], $cree['identifiants']);
        $this->assertTrue((bool) $lien->plusieurs);

        // Premier étudiant : le lien reste en attente pour le second ; son numéro ne sert plus.
        $premier = $this->derogations->identifier($lien, 'a1');
        $this->assertSame($premier->getKey(), $this->derogations->beneficiaireIdentifie($lien)?->getKey());
        DB::transaction(fn () => $this->derogations->integrer($this->dossier(), $this->campagne(), $this->origine($lien, $premier)));
        $this->assertSame('en_attente', $lien->fresh()->statut());
        $this->assertNull($this->derogations->beneficiaireIdentifie($lien));
        $this->refus(fn () => $this->derogations->identifier($lien, 'A1'), 'identifiant', 'déjà été déposée');
        $liste = $this->derogations->contexte($this->campagne(), $agent)['liens'][0];
        $this->assertSame([['A1', 'B2'], 1], [$liste['identifiants'], $liste['deposees']]);

        // Second : le lien est utilisé.
        DB::table('demande')->where('etudiant_id', 'student')->delete();
        $second = $this->derogations->identifier($lien, 'B2');
        DB::transaction(fn () => $this->derogations->integrer($this->dossier(), $this->campagne(), $this->origine($lien, $second)));
        $this->assertSame('utilise', $lien->fresh()->statut());
    }

    public function test_lien_de_readmission_retrouve_l_ancien_resident_par_son_numero(): void
    {
        DB::table('campagne')->update(['readmission' => true]);
        DB::table('etudiants')->where('id_etudiant', 'other')->update(['matricule' => 'OLD9', 'statut_inscription' => 'archivee']);
        $agent = auth('admin')->user();
        $this->refus(fn () => $this->derogations->creerLien($agent, $this->campagne(), 'readmission', ['INCONNU1'], 'Motif.', 24), 'identifiants', 'INCONNU1');

        $cree = $this->derogations->creerLien($agent, $this->campagne(), 'readmission', ['old9'], 'Motif.', 24);
        $this->assertSame('other', $cree['lien']->beneficiaires()->value('etudiant_id'));
    }

    public function test_reponse_de_la_page_et_des_actions_d_administration(): void
    {
        $this->assertNotNull($contexte = $this->derogations->contexte($this->campagne(), auth('admin')->user()));
        $this->assertSame([['admission', DemandeParDerogation::PROVISOIRE]], collect($contexte['volets'])->map(fn ($v) => [$v['value'], $v['etape']])->all());

        // Bouton de « Toutes les demandes » (le rôle 1 a tous les droits).
        $liste = $this->page(route('admin.hebergement.campagnes_admission.admission', ['etat' => 'toutes']));
        $this->assertSame('campaign', $liste['props']['derogation']['campagne']['id'] ?? null);
        $this->assertNull($this->page(route('admin.hebergement.campagnes_admission.admission', ['etat' => 'recevables']))['props']['derogation'] ?? null);

        // « Saisir la demande » : motif obligatoire, puis le formulaire s'ouvre.
        $this->post(route('admin.hebergement.campagnes_admission.demandes_derogation.preparer'), ['campagne' => 'campaign', 'volet' => 'admission', 'motif' => ' '])
            ->assertSessionHasErrors('motif');
        $reponse = $this->post(route('admin.hebergement.campagnes_admission.demandes_derogation.preparer'), ['campagne' => 'campaign', 'volet' => 'admission', 'motif' => 'Cas social.']);
        $reponse->assertRedirect();
        $page = $this->page($reponse->headers->get('Location'));
        $this->assertSame('Admin/Hebergement/Admissions/DemandeDerogation', $page['component']);
        $this->assertSame(['admission', 'Cas social.'], [$page['props']['volet'], $page['props']['contexte']['motif']]);

        // Lien : numéros obligatoires ; créé puis montré une fois ; annulation.
        $this->post(route('admin.hebergement.campagnes_admission.demandes_derogation.liens.store'), [
            'campagne' => 'campaign', 'volet' => 'admission', 'motif' => 'Cas social.', 'duree' => 24,
        ])->assertSessionHasErrors('identifiants');
        $this->post(route('admin.hebergement.campagnes_admission.demandes_derogation.liens.store'), [
            'campagne' => 'campaign', 'volet' => 'admission', 'motif' => 'Cas social.', 'identifiants' => ['22ETU0145'], 'duree' => 24,
        ])->assertSessionHasNoErrors()->assertSessionHas('lienDerogation', fn ($flash) => $flash['identifiants'] === ['22ETU0145']);
        $lien = LienDemandeDerogation::firstOrFail();
        $this->assertSame('Agent', $lien->cree_par_nom);
        $this->delete(route('admin.hebergement.campagnes_admission.demandes_derogation.liens.destroy', $lien->getKey()))->assertSessionHas('success');
        $this->assertSame('revoque', $lien->fresh()->statut());

        // Réadmission : saisie, l'ancien résident est obligatoire ; lien, chaque numéro doit en désigner un.
        DB::table('campagne')->update(['readmission' => true]);
        $this->post(route('admin.hebergement.campagnes_admission.demandes_derogation.preparer'), [
            'campagne' => 'campaign', 'volet' => 'readmission', 'motif' => 'Cas social.',
        ])->assertSessionHasErrors('etudiant');
        $this->post(route('admin.hebergement.campagnes_admission.demandes_derogation.liens.store'), [
            'campagne' => 'campaign', 'volet' => 'readmission', 'motif' => 'Cas social.', 'identifiants' => ['INCONNU1'], 'duree' => 24,
        ])->assertSessionHasErrors('identifiants');
    }

    /** Agent (rôle 2) qui n'a que les droits donnés. */
    private function agent(array $permissions): void
    {
        $agent = \Mockery::mock(\App\Models\User::class)->makePartial();
        $agent->fill(['id_user' => 'limite', 'name' => 'Agent limité', 'role_id' => 2]);
        $agent->shouldReceive('hasPermission')->andReturnUsing(fn ($permission) => in_array($permission, $permissions, true));
        $this->actingAs($agent, 'admin');
    }

    public function test_chaque_bouton_suit_les_droits_de_l_agent(): void
    {
        DB::table('campagne')->update(['readmission' => true]);
        $this->derogations->creerLien(auth('admin')->user(), $this->campagne(), 'admission', ['AYA01'], 'Motif.', 24);

        // Saisie seulement : ni envoi de lien ni liste des liens.
        $this->agent(['hebergement.admissions.derogations.demande']);
        $contexte = $this->derogations->contexte($this->campagne(), auth('admin')->user());
        $this->assertNotNull($contexte['urls']['preparer']);
        $this->assertNotNull($contexte['urls']['etudiants']);
        $this->assertNull($contexte['urls']['lien']);
        $this->assertSame([], $contexte['liens']);
        $this->post(route('admin.hebergement.campagnes_admission.demandes_derogation.liens.store'), [])->assertForbidden();

        // Liens seulement : ni saisie ; liens listés avec leur annulation.
        $this->agent(['hebergement.admissions.derogations.lien']);
        $contexte = $this->derogations->contexte($this->campagne(), auth('admin')->user());
        $this->assertNull($contexte['urls']['preparer']);
        $this->assertNotNull($contexte['urls']['lien']);
        $this->assertNotNull($contexte['liens'][0]['url_revoquer']);
        $this->post(route('admin.hebergement.campagnes_admission.demandes_derogation.preparer'), [])->assertForbidden();

        // Aucun des deux droits (même « Déroger ») : pas de bouton.
        $this->agent(['hebergement.admissions.derogations.deroger']);
        $this->assertNull($this->derogations->contexte($this->campagne(), auth('admin')->user()));
        $this->get(route('admin.hebergement.campagnes_admission.demandes_derogation.etudiants', ['campagne' => 'campaign']))->assertForbidden();
    }
}
