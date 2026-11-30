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

    private const DROITS = ['hebergement.proces_verbaux.view', 'hebergement.proces_verbaux.import', 'hebergement.proces_verbaux.delete'];

    private const ENTETES = "Matricule;Nom étudiant;Prénoms étudiant;Filière;Niveau;Rang;Moyenne;% d’UE validées;Année\n";

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        (require database_path('migrations/2026_11_30_000002_create_proces_verbaux_table.php'))->up();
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

    private function importer(string $contenu, string $titre = 'PV L1 Informatique', string $campagne = 'campaign')
    {
        return $this->from(route(self::ROUTE.'index'))->post(route(self::ROUTE.'import'), [
            'titre' => $titre,
            'campagne_id' => $campagne,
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

        $this->importer("23001;Kouassi;Aya Marie;Informatique;Licence 1;1er;15,25;0,85;2025-2026\n"
            ."23002;Yao;Jean;Informatique;Licence 1;;11;60 %;2025/2026\n")
            ->assertRedirect(route(self::ROUTE.'index', ['campagne' => 'campaign']))
            ->assertSessionHas('success', 'Liste « PV L1 Informatique » importée : 2 ligne(s) ajoutée(s).');

        $import = ProcesVerbalImport::firstOrFail();
        $this->assertSame(['PV L1 Informatique', 'campaign', 'pv.csv', 'agent-pv'], [$import->titre, $import->campagne_id, $import->fichier, $import->importe_par]);
        $pv = ProcesVerbal::where('matricule', '23001')->firstOrFail();
        $this->assertSame([$import->id_import, 'campaign', 'Kouassi', 'Aya Marie', 1, 15.25, 85.0, '2025-2026'],
            [$pv->import_id, $pv->campagne_id, $pv->nom, $pv->prenoms, $pv->rang, $pv->moyenne, $pv->pourcentage_ue, $pv->annee]);
        $this->assertNull(ProcesVerbal::where('matricule', '23002')->value('rang'));
    }

    public function test_titre_campagne_et_fichier_obligatoires(): void
    {
        $this->agent(self::DROITS);

        $this->from(route(self::ROUTE.'index'))->post(route(self::ROUTE.'import'), [])
            ->assertSessionHasErrors([
                'titre' => 'Donnez un titre à la liste.',
                'campagne_id' => 'Choisissez la campagne concernée.',
                'fichier' => 'Choisissez un fichier .xlsx ou .csv.',
            ]);
        $this->importer("23001;Kouassi;Aya;Informatique;Licence 1;1;15;85;2025-2026\n", 'PV', 'inconnue')
            ->assertSessionHasErrors(['campagne_id' => 'Cette campagne n’existe plus.']);
        $this->assertSame(0, ProcesVerbalImport::count());
    }

    public function test_lignes_invalides_et_doublons_signales_sans_bloquer_les_autres(): void
    {
        $this->agent(self::DROITS);
        $this->importer("23003;Bamba;Ali;Droit;Licence 2;1;12;85;2025-2026\n", 'PV Droit');

        $this->importer("23001;Kouassi;Aya;Informatique;Licence 1;1;25;85;2025-2026\n"
            .";Yao;;Informatique;Licence 1;2;12;85;2025\n"
            ."23004;Koné;Awa;Droit;Licence 2;2;12;85;2025-2026\n"
            ."23004;Koné;Awa;Droit;Licence 2;2;12;85;2025-2026\n"
            ."23003;Bamba;Ali;Droit;Licence 2;1;12;85;2025-2026\n", 'PV Droit bis')
            ->assertSessionHas('import_rapport');

        $rapport = session('import_rapport');
        $this->assertSame('Liste « PV Droit bis » importée : 1 ligne(s) ajoutée(s).', $rapport['message']);
        $this->assertSame([
            'Ligne 2 : La moyenne doit être un nombre compris entre 0 et 20.',
            'Ligne 3 : Le matricule est obligatoire. Renseignez les prénoms. L’année doit être une année académique au format 2025-2026.',
            'Ligne 5 : le matricule 23004 figure déjà ligne 4 pour l’année 2025-2026.',
            'Ligne 6 : le matricule 23003 figure déjà pour l’année 2025-2026 dans la liste « PV Droit » de cette campagne (retirez-la de l’historique pour la remplacer).',
        ], $rapport['lignes']);

        // Même étudiant pour une autre campagne : accepté.
        $this->importer("23003;Bamba;Ali;Droit;Licence 2;1;12;85;2025-2026\n", 'PV Droit', 'autre')->assertSessionHas('success');
        $this->assertSame(3, ProcesVerbal::count());
    }

    public function test_aucune_ligne_valide_aucune_liste_creee(): void
    {
        $this->agent(self::DROITS);

        $this->importer("23001;Kouassi;Aya;Informatique;Licence 1;1;25;85;2025-2026\n")
            ->assertSessionHas('import_rapport', ['message' => 'Aucune ligne n’a été importée : la liste n’a pas été créée.', 'lignes' => ['Ligne 2 : La moyenne doit être un nombre compris entre 0 et 20.']]);
        $this->assertSame(0, ProcesVerbalImport::count());
    }

    public function test_colonnes_manquantes(): void
    {
        $this->agent(self::DROITS);

        $this->from(route(self::ROUTE.'index'))->post(route(self::ROUTE.'import'), [
            'titre' => 'PV', 'campagne_id' => 'campaign',
            'fichier' => UploadedFile::fake()->createWithContent('pv.csv', "Matricule;Nom\n23001;Kouassi\n"),
        ])->assertSessionHasErrors(['fichier' => 'Colonne(s) manquante(s) : Prénoms étudiant, Filière, Niveau, Rang, Moyenne, % d’UE validées, Année. Téléchargez le modèle et conservez ses en-têtes.']);
    }

    public function test_liste_globale_historique_et_retrait_d_une_liste(): void
    {
        $this->agent(self::DROITS);
        $this->importer("23001;Kouassi;Aya;Informatique;Licence 1;1;15;85;2025-2026\n", 'PV Informatique');
        $this->travel(1)->minutes();
        $this->importer("23002;Yao;Jean;Droit;Licence 1;1;12;70;2025-2026\n23003;Bamba;Ali;Droit;Licence 1;2;11;65;2025-2026\n", 'PV Droit');

        // Liste globale : toutes les listes de la campagne (par défaut, la plus récente ayant des imports).
        $props = $this->props();
        $this->assertSame(['liste', 'campaign'], [$props['filters']['vue'], $props['filters']['campagne']]);
        $this->assertNull($props['historique']);
        $this->assertSame(['lignes' => 3, 'listes' => 2], $props['compteurs']);
        $this->assertEqualsCanonicalizing(['PV Informatique', 'PV Droit', 'PV Droit'], array_column($props['lignes']['data'], 'liste'));
        $this->assertSame(['Campagne A · 2026-2027', 'Campagne B · 2025-2026'], array_column($props['options']['campagnes'], 'libelle'));

        // Historique : listes importées, retrait d'une liste et de ses lignes.
        $historique = $this->props(['vue' => 'historique'])['historique']['data'];
        $this->assertSame(['PV Droit', 'PV Informatique'], array_column($historique, 'titre'));
        $this->assertSame([2, 1], array_column($historique, 'lignes'));
        $this->assertSame('Campagne A · 2026-2027', $historique[0]['campagne']);

        // Lignes d'une liste dans la liste globale (lien « Voir les lignes »).
        $this->assertSame(route(self::ROUTE.'index', ['campagne' => 'campaign', 'liste' => $historique[0]['id']]), $historique[0]['url_lignes']);
        $this->assertCount(2, $this->props(['campagne' => 'campaign', 'liste' => $historique[0]['id']])['lignes']['data']);

        $this->delete($historique[0]['url_retirer'])->assertSessionHas('success', 'Liste « PV Droit » retirée (2 ligne(s) supprimée(s)).');
        $this->assertSame(['23001'], ProcesVerbal::pluck('matricule')->all());
        $this->assertSame(['PV Informatique'], ProcesVerbalImport::pluck('titre')->all());

        // La liste retirée peut être réimportée.
        $this->importer("23002;Yao;Jean;Droit;Licence 1;1;12;70;2025-2026\n", 'PV Droit')->assertSessionHas('success');
    }

    public function test_droits(): void
    {
        $this->agent(self::DROITS);
        $this->importer("23001;Kouassi;Aya;Informatique;Licence 1;1;15;85;2025-2026\n");

        $this->agent(['hebergement.proces_verbaux.view']);
        $props = $this->props(['vue' => 'historique']);
        $this->assertNull($props['urls']['import']);
        $this->assertNull($props['historique']['data'][0]['url_retirer']);
        $this->importer("23002;Yao;Jean;Droit;Licence 1;1;12;70;2025-2026\n")->assertForbidden();
        $this->delete(route(self::ROUTE.'destroy_import', ProcesVerbalImport::value('id_import')))->assertForbidden();

        $this->agent([]);
        $this->get(route(self::ROUTE.'index'))->assertForbidden();
        $this->assertSame(1, ProcesVerbal::count());
    }

    public function test_modele_excel(): void
    {
        $this->agent(self::DROITS);
        $reponse = $this->get(route(self::ROUTE.'modele'))->assertOk();
        $zip = new \ZipArchive();
        $zip->open($reponse->baseResponse->getFile()->getPathname());
        $feuille = $zip->getFromName('xl/worksheets/sheet1.xml');
        $zip->close();
        foreach (['Matricule', 'Nom étudiant', 'Prénoms étudiant', 'Filière', 'Niveau', 'Rang', 'Moyenne', '% d’UE validées', 'Année'] as $entete) {
            $this->assertStringContainsString('>'.$entete.'</t>', $feuille);
        }
    }
}
