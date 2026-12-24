<?php

namespace Tests\Feature;

use App\Models\ProcesVerbal;
use App\Models\ProcesVerbalImport;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Mockery;

/**
 * Page « Procès-verbaux » (Gestion hébergement) : import d'une liste (titre, campagne), liste globale,
 * historique et retrait d'une liste importée, droits.
 */
class ProcesVerbauxPageTest extends \Tests\Support\DossierTestCase
{
    private const ROUTE = 'admin.hebergement.proces_verbaux.';

    private const DROITS = ['hebergement.proces_verbaux.view', 'hebergement.proces_verbaux.import', 'hebergement.proces_verbaux.delete', 'hebergement.proces_verbaux.export'];

    private const ENTETES = "Matricule;Nom étudiant;Prénoms étudiant;Filière;Niveau;Rang;Moyenne;% d’UE validées;Année;Crédits validés;Civilité\n";

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        (require database_path('migrations/2026_11_30_000002_create_proces_verbaux_table.php'))->up();
        (require database_path('migrations/2026_11_30_000004_add_credits_valides_to_proces_verbaux_table.php'))->up();
        (require database_path('migrations/2026_11_30_000005_create_proces_verbaux_import_campagnes_table.php'))->up();
        (require database_path('migrations/2026_11_30_000006_add_civilite_to_proces_verbaux_table.php'))->up();
        foreach (['libelle', 'annee_campagne'] as $colonne) {
            if (! Schema::hasColumn('campagne', $colonne)) {
                Schema::table('campagne', fn (Blueprint $t) => $t->string($colonne)->nullable());
            }
        }
        if (! Schema::hasTable('users')) {
            Schema::create('users', function (Blueprint $t) {
                $t->string('id_user')->primary();
                $t->string('name')->nullable();
                $t->softDeletes();
            });
        }
        DB::table('campagne')->update(['libelle' => 'Campagne A', 'annee_campagne' => '2026-2027']);
        DB::table('campagne')->insert(['id_campagne' => 'autre', 'libelle' => 'Campagne B', 'annee_campagne' => '2025-2026']);
    }

    private function agent(array $permissions): void
    {
        $actor = Mockery::mock(User::class)->makePartial();
        $actor->fill(['id_user' => 'agent-pv', 'name' => 'Agent PV']);
        $actor->shouldReceive('hasPermission')->andReturnUsing(fn ($permission) => in_array($permission, $permissions, true));
        $this->actingAs($actor, 'admin');
    }

    /** @param  string|list<string>  $campagnes */
    private function importer(string $contenu, string $titre = 'PV L1 Informatique', string|array $campagnes = 'campaign')
    {
        return $this->from(route(self::ROUTE.'index'))->post(route(self::ROUTE.'import'), [
            'titre' => $titre,
            'campagnes' => (array) $campagnes,
            'fichier' => UploadedFile::fake()->createWithContent('pv.csv', self::ENTETES.$contenu),
        ]);
    }

    private function props(array $query = []): array
    {
        preg_match('/data-page="([^"]+)"/', $this->get(route(self::ROUTE.'index', $query))->assertOk()->getContent(), $matches);
        $page = json_decode(html_entity_decode($matches[1] ?? ''), true) ?? [];
        $this->assertSame('Admin/Hebergement/ProcesVerbaux/Index', $page['component']);

        return $page['props'];
    }

    public function test_import_d_une_liste_avec_titre_et_campagne(): void
    {
        $this->agent(self::DROITS);

        $this->importer("23001;Kouassi;Aya Marie;Informatique;Licence 1;1er;15,25;0,85;2025-2026;48/60;Mme\n"
            ."23002;Yao;Jean;Informatique;Licence 1;;11;60 %;2025/2026;30;M.\n")
            ->assertRedirect(route(self::ROUTE.'index', ['campagne' => 'campaign']))
            ->assertSessionHas('success', 'Liste « PV L1 Informatique » importée : 2 ligne(s) ajoutée(s).');

        $import = ProcesVerbalImport::firstOrFail();
        $this->assertSame(['PV L1 Informatique', ['campaign'], 'pv.csv', 'agent-pv'], [$import->titre, $import->campagnes()->pluck('id_campagne')->all(), $import->fichier, $import->importe_par]);
        $pv = ProcesVerbal::where('matricule', '23001')->firstOrFail();
        $this->assertSame([$import->id_import, 'Femme', 'Kouassi', 'Aya Marie', 1, 15.25, 85.0, 48, '2025-2026'],
            [$pv->import_id, $pv->civilite, $pv->nom, $pv->prenoms, $pv->rang, $pv->moyenne, $pv->pourcentage_ue, $pv->credits_valides, $pv->annee]);
        $this->assertSame('Homme', ProcesVerbal::where('matricule', '23002')->value('civilite'));
        $this->assertSame(30, ProcesVerbal::where('matricule', '23002')->value('credits_valides'));
        $this->assertNull(ProcesVerbal::where('matricule', '23002')->value('rang'));
    }

    public function test_titre_campagne_et_fichier_obligatoires(): void
    {
        $this->agent(self::DROITS);

        $this->from(route(self::ROUTE.'index'))->post(route(self::ROUTE.'import'), [])
            ->assertSessionHasErrors([
                'titre' => 'Donnez un titre à la liste.',
                'campagnes' => 'Choisissez au moins une campagne.',
                'fichier' => 'Choisissez un fichier .xlsx ou .csv.',
            ]);
        $this->importer("23001;Kouassi;Aya;Informatique;Licence 1;1;15;85;2025-2026;48;Homme\n", 'PV', ['campaign', 'inconnue'])
            ->assertSessionHasErrors(['campagnes' => 'Une des campagnes choisies n’existe plus.']);
        $this->importer("23001;Kouassi;Aya;Informatique;Licence 1;1;15;85;2025-2026;48;Homme\n", 'PV', ['campaign', 'campaign'])
            ->assertSessionHasErrors(['campagnes' => 'Choisissez au moins une campagne, sans doublon.']);
        $this->assertSame(0, ProcesVerbalImport::count());
    }

    public function test_lignes_invalides_et_doublons_signales_sans_bloquer_les_autres(): void
    {
        $this->agent(self::DROITS);
        $this->importer("23003;Bamba;Ali;Droit;Licence 2;1;12;85;2025-2026;48;Homme\n", 'PV Droit');

        $this->importer("23001;Kouassi;Aya;Informatique;Licence 1;1;25;85;2025-2026;48;Homme\n"
            .";Yao;;Informatique;Licence 1;2;12;85;2025;48;Homme\n"
            ."23004;Koné;Awa;Droit;Licence 2;2;12;85;2025-2026;48;Homme\n"
            ."23004;Koné;Awa;Droit;Licence 2;2;12;85;2025-2026;48;Homme\n"
            ."23005;Traoré;Moussa;Droit;Licence 2;3;11;80;2025-2026;61;Homme\n"
            ."23006;Diallo;Fanta;Droit;Licence 2;4;11;80;2025-2026;40;X\n"
            ."23007;Ouattara;Issa;Droit;Licence 2;5;11;80;2025-2026;40;\n"
            ."23003;Bamba;Ali;Droit;Licence 2;1;12;85;2025-2026;48;Homme\n", 'PV Droit bis')
            ->assertSessionHas('import_rapport');

        $rapport = session('import_rapport');
        $this->assertSame('Liste « PV Droit bis » importée : 1 ligne(s) ajoutée(s).', $rapport['message']);
        $this->assertSame([
            'Ligne 2 : La moyenne doit être un nombre compris entre 0 et 20.',
            'Ligne 3 : Le matricule est obligatoire. Renseignez les prénoms. L’année doit être une année académique au format 2025-2026.',
            'Ligne 5 : le matricule 23004 figure déjà ligne 4 pour l’année 2025-2026.',
            'Ligne 6 : Le nombre de crédits validés doit être un entier compris entre 0 et 60.',
            'Ligne 7 : La civilité doit être Homme ou Femme (M., Mme et Mlle acceptés).',
            'Ligne 8 : La civilité est obligatoire.',
            'Ligne 9 : le matricule 23003 figure déjà pour l’année 2025-2026 dans la liste « PV Droit » de cette campagne (retirez-la de l’historique pour la remplacer).',
        ], $rapport['lignes']);

        // Même étudiant pour une autre campagne : accepté.
        $this->importer("23003;Bamba;Ali;Droit;Licence 2;1;12;85;2025-2026;48;Homme\n", 'PV Droit', 'autre')->assertSessionHas('success');
        $this->assertSame(3, ProcesVerbal::count());
    }

    public function test_une_liste_pour_plusieurs_campagnes(): void
    {
        $this->agent(self::DROITS);

        $this->importer("23001;Kouassi;Aya;Informatique;Licence 1;1;15;85;2025-2026;48;Homme\n23002;Yao;Jean;Informatique;Licence 1;2;12;70;2025-2026;40;Homme\n", 'PV commun', ['campaign', 'autre'])
            ->assertRedirect(route(self::ROUTE.'index', ['campagne' => 'campaign']))
            ->assertSessionHas('success');
        $this->assertSame(1, ProcesVerbalImport::count());
        $this->assertSame(2, ProcesVerbal::count());

        // Les lignes figurent une seule fois, sous chacune des campagnes.
        foreach (['campaign', 'autre'] as $campagne) {
            $props = $this->props(['campagne' => $campagne]);
            $this->assertSame(['lignes' => 2, 'listes' => 1], $props['compteurs']);
        }
        $this->assertCount(2, $this->props(['campagne' => 'toutes'])['lignes']['data']);
        $historique = $this->props(['campagne' => 'autre', 'vue' => 'historique'])['historique']['data'];
        $this->assertSame(['Campagne A · 2026-2027', 'Campagne B · 2025-2026'], $historique[0]['campagnes']);
        $this->assertSame(route(self::ROUTE.'index', ['campagne' => 'autre', 'liste' => $historique[0]['id']]), $historique[0]['url_lignes']);

        // Doublon refusé pour la campagne commune, même dans une liste d'une seule campagne.
        $this->importer("23001;Kouassi;Aya;Informatique;Licence 1;1;15;85;2025-2026;48;Homme\n", 'PV B', 'autre')
            ->assertSessionHas('import_rapport', ['message' => 'Aucune ligne n’a été importée : la liste n’a pas été créée.', 'lignes' => [
                'Ligne 2 : le matricule 23001 figure déjà pour l’année 2025-2026 dans la liste « PV commun » de cette campagne (retirez-la de l’historique pour la remplacer).',
            ]]);

        // Retrait : la liste, ses lignes et ses rattachements disparaissent.
        $this->delete($historique[0]['url_retirer'])->assertSessionHas('success');
        $this->assertSame([0, 0, 0], [ProcesVerbalImport::count(), ProcesVerbal::count(), DB::table(ProcesVerbalImport::TABLE_CAMPAGNES)->count()]);
    }

    public function test_aucune_ligne_valide_aucune_liste_creee(): void
    {
        $this->agent(self::DROITS);

        $this->importer("23001;Kouassi;Aya;Informatique;Licence 1;1;25;85;2025-2026;48;Homme\n")
            ->assertSessionHas('import_rapport', ['message' => 'Aucune ligne n’a été importée : la liste n’a pas été créée.', 'lignes' => ['Ligne 2 : La moyenne doit être un nombre compris entre 0 et 20.']]);
        $this->assertSame(0, ProcesVerbalImport::count());
    }

    public function test_colonnes_manquantes(): void
    {
        $this->agent(self::DROITS);

        $this->from(route(self::ROUTE.'index'))->post(route(self::ROUTE.'import'), [
            'titre' => 'PV', 'campagnes' => ['campaign'],
            'fichier' => UploadedFile::fake()->createWithContent('pv.csv', "Matricule;Nom\n23001;Kouassi\n"),
        ])->assertSessionHasErrors(['fichier' => 'Colonne(s) manquante(s) : Civilité, Prénoms étudiant, Filière, Niveau, Rang, Moyenne, % d’UE validées, Crédits validés, Année. Téléchargez le modèle et conservez ses en-têtes.']);
    }

    public function test_liste_globale_historique_et_retrait_d_une_liste(): void
    {
        $this->agent(self::DROITS);
        $this->importer("23001;Kouassi;Aya;Informatique;Licence 1;1;15;85;2025-2026;48;Homme\n", 'PV Informatique');
        $this->travel(1)->minutes();
        $this->importer("23002;Yao;Jean;Droit;Licence 1;1;12;70;2025-2026;48;Homme\n23003;Bamba;Ali;Droit;Licence 1;2;11;65;2025-2026;48;Homme\n", 'PV Droit');

        // Liste globale : toutes les listes de la campagne (par défaut, la plus récente ayant des imports).
        $props = $this->props();
        $this->assertSame(['liste', 'campaign'], [$props['filters']['vue'], $props['filters']['campagne']]);
        $this->assertNull($props['historique']);
        $this->assertSame(['lignes' => 3, 'listes' => 2], $props['compteurs']);
        $this->assertEqualsCanonicalizing(['PV Informatique', 'PV Droit', 'PV Droit'], array_column($props['lignes']['data'], 'liste'));
        $this->assertSame(['Homme', 'Homme', 'Homme'], array_column($props['lignes']['data'], 'civilite'));
        $this->assertSame(['Campagne A · 2026-2027', 'Campagne B · 2025-2026'], array_column($props['options']['campagnes'], 'libelle'));

        // Historique : listes importées, retrait d'une liste et de ses lignes.
        $historique = $this->props(['vue' => 'historique'])['historique']['data'];
        $this->assertSame(['PV Droit', 'PV Informatique'], array_column($historique, 'titre'));
        $this->assertSame([2, 1], array_column($historique, 'lignes'));
        $this->assertSame(['Campagne A · 2026-2027'], $historique[0]['campagnes']);

        // Lignes d'une liste dans la liste globale (lien « Voir les lignes »).
        $this->assertSame(route(self::ROUTE.'index', ['campagne' => 'campaign', 'liste' => $historique[0]['id']]), $historique[0]['url_lignes']);
        $this->assertCount(2, $this->props(['campagne' => 'campaign', 'liste' => $historique[0]['id']])['lignes']['data']);

        $this->delete($historique[0]['url_retirer'])->assertSessionHas('success', 'Liste « PV Droit » retirée (2 ligne(s) supprimée(s)).');
        $this->assertSame(['23001'], ProcesVerbal::pluck('matricule')->all());
        $this->assertSame(['PV Informatique'], ProcesVerbalImport::pluck('titre')->all());

        // La liste retirée peut être réimportée.
        $this->importer("23002;Yao;Jean;Droit;Licence 1;1;12;70;2025-2026;48;Homme\n", 'PV Droit')->assertSessionHas('success');
    }

    public function test_recherche_dans_les_listes_importees(): void
    {
        $this->agent(self::DROITS);
        DB::table('users')->insert(['id_user' => 'agent-pv', 'name' => 'Agent PV']);
        $this->importer("23001;Kouassi;Aya;Informatique;Licence 1;1;15;85;2025-2026;48;Homme\n", 'Délibération Informatique');
        $this->importer("23002;Yao;Jean;Droit;Licence 1;1;12;70;2025-2026;48;Homme\n", 'Délibération Droit', 'autre');

        $titres = fn (string $q, string $campagne = 'toutes') => array_column($this->props(['vue' => 'historique', 'campagne' => $campagne, 'q' => $q])['historique']['data'], 'titre');
        $this->assertSame(['Délibération Droit'], $titres('droit'));
        $this->assertCount(2, $titres('pv.csv'));
        $this->assertCount(2, $titres('Agent'));
        $this->assertSame([], $titres('introuvable'));
        // La recherche reste limitée à la campagne affichée.
        $this->assertSame(['Délibération Informatique'], $titres('Délibération', 'campaign'));
    }

    public function test_droits(): void
    {
        $this->agent(self::DROITS);
        $this->importer("23001;Kouassi;Aya;Informatique;Licence 1;1;15;85;2025-2026;48;Homme\n");

        $this->agent(['hebergement.proces_verbaux.view']);
        $this->assertNull($this->props()['exports']);
        $this->get(route(self::ROUTE.'export', 'excel'))->assertForbidden();
        $props = $this->props(['vue' => 'historique']);
        $this->assertNull($props['urls']['import']);
        $this->assertNull($props['historique']['data'][0]['url_retirer']);
        $this->importer("23002;Yao;Jean;Droit;Licence 1;1;12;70;2025-2026;48;Homme\n")->assertForbidden();
        $this->delete(route(self::ROUTE.'destroy_import', ProcesVerbalImport::value('id_import')))->assertForbidden();

        $this->agent([]);
        $this->get(route(self::ROUTE.'index'))->assertForbidden();
        $this->assertSame(1, ProcesVerbal::count());
    }

    public function test_modele_excel(): void
    {
        $this->agent(self::DROITS);
        $reponse = $this->get(route(self::ROUTE.'modele'))->assertOk();
        $zip = new \ZipArchive;
        $zip->open($reponse->baseResponse->getFile()->getPathname());
        $feuille = $zip->getFromName('xl/worksheets/sheet1.xml');
        $zip->close();
        foreach (['Matricule', 'Civilité', 'Nom étudiant', 'Prénoms étudiant', 'Filière', 'Niveau', 'Rang', 'Moyenne', '% d’UE validées', 'Crédits validés', 'Année'] as $entete) {
            $this->assertStringContainsString('>'.$entete.'</t>', $feuille);
        }
    }

    public function test_export_excel_et_pdf_de_la_liste_filtree(): void
    {
        $this->agent(self::DROITS);
        $this->importer('23001;Kouassi;Aya Marie;Informatique;Licence 1;1;15,25;85;2025-2026;48;Femme
'
            .'23002;Yao;Jean;Droit;Licence 1;1;12;70;2025-2026;30;Homme
', 'PV Licence 1');

        $props = $this->props(['campagne' => 'campaign', 'filiere' => 'Informatique']);
        $this->assertNull($this->props(['vue' => 'historique'])['exports']);
        // Les liens d'export reprennent les filtres de l'écran.
        $this->assertStringContainsString('filiere=Informatique', $props['exports']['excel']);
        $this->assertStringContainsString('/export/pdf', $props['exports']['pdf']);

        $reponse = $this->get($props['exports']['excel'])->assertOk();
        $zip = new \ZipArchive;
        $zip->open($reponse->baseResponse->getFile()->getPathname());
        $feuille = $zip->getFromName('xl/worksheets/sheet1.xml');
        $zip->close();
        $this->assertStringContainsString('>Kouassi</t>', $feuille);
        $this->assertStringContainsString('<v>15.25</v>', $feuille);
        $this->assertStringNotContainsString('>Yao</t>', $feuille);

        $pdf = $this->get($props['exports']['pdf'])->assertOk();
        $this->assertSame('application/pdf', $pdf->headers->get('Content-Type'));

        $this->get(route(self::ROUTE.'export', 'csv'))->assertNotFound();
    }
}
