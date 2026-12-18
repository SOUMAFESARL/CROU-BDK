<?php

use App\Models\EquipementBase;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Équipements de base proposés dans le formulaire des types de chambre (page « Types de chambre », onglet
 * « Équipements de base ») ; ils remplacent la liste écrite dans `TypeChambreController`.
 * `cle` (libellé sans casse, accents ni apostrophes) évite les doublons. Un type de chambre garde ses équipements
 * cochés sous forme de libellés (`type_chambre.equipement`, JSON) : supprimer un équipement de base ne les retire pas.
 *
 * Idempotente.
 */
return new class extends Migration
{
    /** Liste proposée jusqu'ici dans le formulaire des types de chambre. */
    private const INITIAUX = ['Chaise', 'Table', 'Courant', 'Eau', 'Cuisine', 'Placard', 'Matelas', 'Prise', 'Douche', 'WC', 'Climatiseur', 'Ventilateur'];

    public function up(): void
    {
        if (Schema::hasTable('equipements_base')) {
            return;
        }

        Schema::create('equipements_base', function (Blueprint $table) {
            $table->uuid('id_equipement_base')->primary();
            $table->string('libelle', 100);
            $table->string('cle', 100)->unique();
            $table->string('created_by', 150)->nullable();
            $table->string('updated_by', 150)->nullable();
            $table->timestamps();
        });

        $maintenant = now();
        DB::table('equipements_base')->insert(collect(self::INITIAUX)->map(fn (string $libelle) => [
            'id_equipement_base' => (string) Str::uuid(),
            'libelle' => $libelle,
            'cle' => EquipementBase::cle($libelle),
            'created_at' => $maintenant,
            'updated_at' => $maintenant,
        ])->all());
    }

    public function down(): void
    {
        Schema::dropIfExists('equipements_base');
    }
};
