<?php

namespace Tests\Feature;

use App\Models\Etudiant;
use App\Services\EtudiantEtatDesLieux;
use App\Services\EtudiantMenu;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** Page React « État des lieux » de l'espace étudiant (Etudiant/EtatDesLieux). */
class StudentInventoryPageTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');

        Schema::create('assignation_chambres', function (Blueprint $t) {
            $t->string('id_assignation')->primary();
            $t->string('etudiant_id');
            $t->string('chambre_id');
            $t->string('lit_id')->nullable();
            $t->string('statut');
            $t->dateTime('date_assignation');
            $t->dateTime('date_fin')->nullable();
            $t->timestamps();
        });
        Schema::create('chambre', function (Blueprint $t) {
            $t->string('id_chambre')->primary();
            $t->string('numero_chambre');
            $t->string('code_chambre')->nullable();
            foreach (['cite_id', 'batiment_id', 'campus_id', 'type_chambre_id'] as $f) {
                $t->string($f)->nullable();
            }
            $t->softDeletes();
        });
        foreach (['cite' => 'id_cite', 'batiment' => 'id_batiment'] as $table => $key) {
            Schema::create($table, function (Blueprint $t) use ($key) {
                $t->string($key)->primary();
                $t->string('name');
                $t->softDeletes();
            });
        }
        Schema::create('etat_des_lieux', function (Blueprint $t) {
            $t->string('etat_des_lieux_id')->primary();
            foreach (['id_cite', 'id_batiment', 'id_chambre', 'id_etudiant', 'type_etat', 'observation_generale', 'signature_crou', 'signature_etudiant', 'created_by', 'updated_by'] as $f) {
                $t->string($f)->nullable();
            }
            $t->dateTime('date_etat')->nullable();
            $t->integer('nbre_cle_recus')->nullable();
            $t->timestamps();
        });
        Schema::create('edl_piece', function (Blueprint $t) {
            $t->string('edl_piece_id')->primary();
            $t->string('id_etat_des_lieux');
            $t->string('name_piece');
            $t->integer('ordre');
            $t->string('created_by')->nullable();
            $t->string('updated_by')->nullable();
            $t->timestamps();
        });
        Schema::create('edl_element', function (Blueprint $t) {
            $t->string('edl_element_id')->primary();
            $t->string('id_edl_piece');
            $t->string('name_element');
            $t->string('etat');
            $t->text('observation')->nullable();
            $t->string('photo')->nullable();
            $t->integer('ordre');
            $t->string('created_by')->nullable();
            $t->string('updated_by')->nullable();
            $t->timestamps();
        });
        Schema::create('edl_image', function (Blueprint $t) {
            $t->string('edl_image_id')->primary();
            $t->string('id_edl_piece');
            $t->string('chemin_fichier');
            $t->string('created_by')->nullable();
            $t->string('updated_by')->nullable();
            $t->timestamps();
        });

        DB::table('cite')->insert(['id_cite' => 'cite', 'name' => 'Cité Nord']);
        DB::table('batiment')->insert(['id_batiment' => 'bat', 'name' => 'Bâtiment B']);
        DB::table('chambre')->insert(['id_chambre' => 'room', 'numero_chambre' => 'B-12', 'cite_id' => 'cite', 'batiment_id' => 'bat']);
        DB::table('assignation_chambres')->insert(['id_assignation' => 'stay', 'etudiant_id' => 'student', 'chambre_id' => 'room',
            'statut' => 'confirmee', 'date_assignation' => now()->subMonth(), 'created_at' => now()->subMonth()]);
    }

    private function constat(string $id, string $type, array $extra = []): void
    {
        DB::table('etat_des_lieux')->insert($extra + [
            'etat_des_lieux_id' => $id, 'id_cite' => 'cite', 'id_batiment' => 'bat', 'id_chambre' => 'room', 'id_etudiant' => 'student',
            'type_etat' => $type, 'date_etat' => '2026-09-01 10:00:00', 'nbre_cle_recus' => 2,
        ]);
        DB::table('edl_piece')->insert(['edl_piece_id' => $id.'-p', 'id_etat_des_lieux' => $id, 'name_piece' => 'Chambre', 'ordre' => 1]);
        DB::table('edl_element')->insert([
            ['edl_element_id' => $id.'-e2', 'id_edl_piece' => $id.'-p', 'name_element' => 'Porte', 'etat' => $type === 'sortie' ? 'mauvais' : 'bon',
                'observation' => $type === 'sortie' ? 'Serrure cassée' : null, 'photo' => null, 'ordre' => 2],
            ['edl_element_id' => $id.'-e1', 'id_edl_piece' => $id.'-p', 'name_element' => 'Sol', 'etat' => 'moyen',
                'observation' => 'Rayures', 'photo' => 'edl/photos/sol.jpg', 'ordre' => 1],
        ]);
        DB::table('edl_image')->insert(['edl_image_id' => $id.'-i', 'id_edl_piece' => $id.'-p', 'chemin_fichier' => 'edl/photos/vue.jpg']);
    }

    private function props(): array
    {
        return app(EtudiantEtatDesLieux::class)->props(new Etudiant(['id_etudiant' => 'student', 'name' => 'Awa Koné']));
    }

    public function test_room_and_entry_inventory_are_exposed_for_editing(): void
    {
        $this->constat('in', 'entree', ['observation_generale' => 'RAS', 'signature_etudiant' => 'signatures/etu.png']);
        // Constat d'un autre étudiant sur la même chambre : jamais exposé.
        DB::table('etat_des_lieux')->insert(['etat_des_lieux_id' => 'other', 'id_chambre' => 'room', 'id_etudiant' => 'mate', 'type_etat' => 'sortie', 'date_etat' => now()]);

        $props = $this->props();

        $this->assertSame(['idCite' => 'cite', 'idBatiment' => 'bat', 'idChambre' => 'room', 'cite' => 'Cité Nord', 'batiment' => 'Bâtiment B', 'numero' => 'B-12'], $props['chambre']);
        $this->assertNull($props['sortie']);
        $entree = $props['entree'];
        $this->assertSame(['in', '2026-09-01', '01/09/2026', 2, 'RAS'], [$entree['id'], $entree['date'], $entree['dateAffichee'], $entree['cles'], $entree['observation']]);
        $this->assertNull($entree['signatureCrou']);
        $this->assertStringEndsWith('/signatures/etu.png', $entree['signatureEtudiant']);
        // Éléments dans l'ordre de saisie, photos avec chemin (renvoyé tel quel à l'enregistrement) et URL d'affichage.
        $piece = $entree['pieces'][0];
        $this->assertSame(['Sol', 'Porte'], array_column($piece['elements'], 'nom'));
        $this->assertSame('edl/photos/sol.jpg', $piece['elements'][0]['photo']['chemin']);
        $this->assertStringEndsWith('/edl/photos/sol.jpg', $piece['elements'][0]['photo']['url']);
        $this->assertNull($piece['elements'][1]['photo']);
        $this->assertSame('edl/photos/vue.jpg', $piece['photos'][0]['chemin']);
        $this->assertSame(route('etudiants.update_eld', 'in'), $entree['modifier']);
        $this->assertSame(route('etudiants.documents.inventory', 'in'), $entree['pdf']);
    }

    public function test_exit_inventory_is_exposed_for_signature(): void
    {
        $this->constat('in', 'entree', ['signature_crou' => 'signatures/crou.png']);
        $this->constat('out', 'sortie', ['signature_crou' => 'signatures/crou2.png']);

        $props = $this->props();

        $this->assertNotNull($props['entree']['signatureCrou']);
        $this->assertSame('out', $props['sortie']['id']);
        $this->assertNull($props['sortie']['signatureEtudiant']);
        $this->assertSame(['etat' => 'mauvais', 'observation' => 'Serrure cassée'], array_intersect_key($props['sortie']['pieces'][0]['elements'][1], ['etat' => 1, 'observation' => 1]));
        $this->assertSame(['idCite' => 'cite', 'idBatiment' => 'bat', 'idChambre' => 'room'], $props['sortie']['lieu']);
    }

    public function test_student_without_room_has_nothing_to_fill(): void
    {
        DB::table('assignation_chambres')->delete();

        $props = $this->props();

        $this->assertNull($props['chambre']);
        $this->assertNull($props['entree']);
        $this->assertNull($props['sortie']);
    }

    public function test_all_inventories_are_listed_with_their_room(): void
    {
        // Sortie d'une ancienne chambre (sans chambre actuelle concernée) et entrée de la chambre actuelle : du plus récent au plus ancien.
        $this->constat('old-out', 'sortie', ['date_etat' => '2026-06-30 10:00:00']);
        $this->constat('in', 'entree');

        $historique = $this->props()['historique'];

        $this->assertSame([['in', 'entree'], ['old-out', 'sortie']], array_map(fn ($c) => [$c['id'], $c['type']], $historique));
        $this->assertSame(['cite' => 'Cité Nord', 'batiment' => 'Bâtiment B', 'numero' => 'B-12'], $historique[0]['logement']);
        $this->assertSame(route('etudiants.documents.inventory', 'old-out'), $historique[1]['pdf']);
    }

    public function test_signature_files_are_sent_as_images(): void
    {
        // La signature enregistrée sur le disque public est envoyée elle-même (data URL), sans dépendre de l'adresse
        // publique du stockage (celle de la production).
        \Illuminate\Support\Facades\Storage::fake('public');
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==');
        \Illuminate\Support\Facades\Storage::disk('public')->put('signatures/crou.png', $png);
        $this->constat('in', 'entree', ['signature_crou' => 'signatures/crou.png', 'signature_etudiant' => 'data:image/png;base64,AAAA']);

        $entree = $this->props()['entree'];

        $this->assertSame('data:image/png;base64,'.base64_encode($png), $entree['signatureCrou']);
        $this->assertSame('data:image/png;base64,AAAA', $entree['signatureEtudiant']);
    }

    /** Type de chambre « Double » avec ses équipements de base cochés, rangés ou non dans une catégorie. */
    private function typeAvecEquipements(): void
    {
        Schema::create('type_chambre', function (Blueprint $t) {
            $t->string('id_type_chambre')->primary();
            $t->string('name');
            $t->text('equipement')->nullable();
        });
        (require base_path('database/migrations/2026_12_18_000008_create_equipements_base_table.php'))->up();
        (require base_path('database/migrations/2026_12_18_000009_create_categories_equipement_base.php'))->up();
        DB::table('equipements_base')->insert(['id_equipement_base' => 'lampe', 'libelle' => 'Lampe de bureau', 'cle' => 'lampe de bureau']);
        DB::table('type_chambre')->insert(['id_type_chambre' => 'double', 'name' => 'Double',
            // Décoché (false) : ignoré ; « wc » en doublon de « WC » ; « Lampe de bureau » sans catégorie.
            'equipement' => json_encode(['WC' => 'WC', 'Table' => 'Table', 'Lampe de bureau' => 'Lampe de bureau', 'Chaise' => 'Chaise', 'Douche' => false, 'wc' => 'wc'])]);
        DB::table('chambre')->where('id_chambre', 'room')->update(['type_chambre_id' => 'double']);
    }

    public function test_base_equipment_of_room_type_structures_the_entry_form(): void
    {
        $this->typeAvecEquipements();

        $this->assertSame([
            ['libelle' => 'Chaise', 'categorie' => 'Mobilier'],
            ['libelle' => 'Table', 'categorie' => 'Mobilier'],
            ['libelle' => 'WC', 'categorie' => 'Sanitaires'],
            ['libelle' => 'Lampe de bureau', 'categorie' => null],
        ], $this->props()['equipements']);
    }

    /** Équipements du stock affectés à la chambre après coup (`equipement_affectations`). */
    private function affectations(array $affectations): void
    {
        Schema::create('equipement', function (Blueprint $t) {
            $t->string('equipement_id')->primary();
            $t->string('name');
        });
        (require database_path('migrations/2026_09_28_000002_create_equipement_affectations.php'))->up();
        DB::table('equipement')->insert([
            ['equipement_id' => 'fan', 'name' => 'ventilateur'],
            ['equipement_id' => 'chair', 'name' => 'chaise'],
            ['equipement_id' => 'fridge', 'name' => 'Réfrigérateur'],
            ['equipement_id' => 'kettle', 'name' => 'bouilloire'],
        ]);
        foreach ($affectations as $equipement => $retour) {
            DB::table('equipement_affectations')->insert([
                'id' => (string) \Illuminate\Support\Str::uuid(), 'equipement_id' => $equipement, 'cite_id' => 'cite', 'batiment_id' => 'building',
                'chambre_id' => 'room', 'quantite' => 1, 'etat' => 'bon', 'returned_at' => $retour, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    public function test_equipment_allocated_to_the_room_joins_the_entry_form(): void
    {
        $this->typeAvecEquipements();
        // « chaise » est déjà un équipement de base (pas de doublon) ; le réfrigérateur a été réintégré au stock ;
        // le ventilateur reprend la catégorie de l'équipement de base de même libellé, la bouilloire n'en a pas.
        $this->affectations(['fan' => null, 'chair' => null, 'fridge' => now(), 'kettle' => null]);

        $this->assertSame([
            ['libelle' => 'Ventilateur', 'categorie' => 'Climatisation et ventilation'],
            ['libelle' => 'Chaise', 'categorie' => 'Mobilier'],
            ['libelle' => 'Table', 'categorie' => 'Mobilier'],
            ['libelle' => 'WC', 'categorie' => 'Sanitaires'],
            ['libelle' => 'Bouilloire', 'categorie' => null],
            ['libelle' => 'Lampe de bureau', 'categorie' => null],
        ], $this->props()['equipements']);

        $pieces = [['name_piece' => 'Équipements', 'elements' => array_map(fn ($n) => ['name_element' => $n], ['Chaise', 'Table', 'WC', 'Lampe de bureau'])]];
        $this->assertSame(['Ventilateur', 'Bouilloire'], app(\App\Services\EquipementsChambreEdl::class)->manquants(\App\Models\Chambre::find('room'), $pieces));
    }

    public function test_room_without_type_but_with_allocated_equipment(): void
    {
        $this->affectations(['fan' => null]);

        $this->assertSame([['libelle' => 'Ventilateur', 'categorie' => null]], $this->props()['equipements']);
    }

    public function test_room_without_type_or_equipment_keeps_default_form(): void
    {
        $this->assertSame([], $this->props()['equipements']);
    }

    public function test_every_base_equipment_must_be_inspected(): void
    {
        $this->typeAvecEquipements();
        $service = app(\App\Services\EquipementsChambreEdl::class);
        $chambre = \App\Models\Chambre::find('room');
        $pieces = [['name_piece' => 'Mobilier', 'elements' => [['name_element' => 'chaise'], ['name_element' => 'Table']]]];

        // Comparaison sans casse ni accents ; les équipements absents sont signalés.
        $this->assertSame(['WC', 'Lampe de bureau'], $service->manquants($chambre, $pieces));
        $pieces[] = ['name_piece' => 'Chambre', 'elements' => [['name_element' => 'Lampe  de bureau'], ['name_element' => 'WC']]];
        $this->assertSame([], $service->manquants($chambre, $pieces));
    }

    public function test_section_is_served_by_react(): void
    {
        $this->assertContains('etat-lieux', EtudiantMenu::SECTIONS_REACT);
    }
}
