<?php

use App\Models\EquipementBase;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Catégories des équipements de base (Mobilier, Sanitaires…), enregistrées dans l'onglet « Équipements de base »
 * de la page « Types de chambre ». Elles regroupent les cases du formulaire des types de chambre.
 * La catégorie d'un équipement est facultative (`equipements_base.categorie_id`, null : sans catégorie).
 * Les équipements initiaux reçoivent une catégorie d'après leur libellé.
 *
 * Idempotente.
 */
return new class extends Migration
{
    private const CATEGORIES = [
        'Mobilier' => ['Chaise', 'Table', 'Placard'],
        'Literie' => ['Matelas'],
        'Sanitaires' => ['Douche', 'WC'],
        'Électricité et eau' => ['Courant', 'Eau', 'Prise'],
        'Climatisation et ventilation' => ['Climatiseur', 'Ventilateur'],
        'Cuisine' => ['Cuisine'],
    ];

    public function up(): void
    {
        if (! Schema::hasTable('categories_equipement_base')) {
            Schema::create('categories_equipement_base', function (Blueprint $table) {
                $table->uuid('id_categorie')->primary();
                $table->string('libelle', 100);
                $table->string('cle', 100)->unique();
                $table->string('created_by', 150)->nullable();
                $table->string('updated_by', 150)->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('equipements_base') || Schema::hasColumn('equipements_base', 'categorie_id')) {
            return;
        }
        Schema::table('equipements_base', function (Blueprint $table) {
            $table->string('categorie_id', 36)->nullable()->index()->after('libelle');
        });

        $maintenant = now();
        foreach (self::CATEGORIES as $libelle => $equipements) {
            $cle = EquipementBase::cle($libelle);
            $id = DB::table('categories_equipement_base')->where('cle', $cle)->value('id_categorie');
            if (! $id) {
                $id = (string) Str::uuid();
                DB::table('categories_equipement_base')->insert([
                    'id_categorie' => $id, 'libelle' => $libelle, 'cle' => $cle, 'created_at' => $maintenant, 'updated_at' => $maintenant,
                ]);
            }
            DB::table('equipements_base')->whereIn('cle', array_map(fn ($equipement) => EquipementBase::cle($equipement), $equipements))
                ->update(['categorie_id' => $id]);
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('equipements_base') && Schema::hasColumn('equipements_base', 'categorie_id')) {
            Schema::table('equipements_base', fn (Blueprint $table) => $table->dropColumn('categorie_id'));
        }
        Schema::dropIfExists('categories_equipement_base');
    }
};
