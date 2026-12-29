<?php

use App\Models\TypeChambre;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Nombre de lits défini par le type de chambre (il était saisi à la création de chaque chambre). */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('type_chambre', 'nb_lits')) {
            Schema::table('type_chambre', fn (Blueprint $t) => $t->unsignedTinyInteger('nb_lits')->default(1));
        }

        // Types existants : nombre de lits repris du nom (« Double », « Chambre double »…), à corriger au besoin dans le paramétrage.
        foreach (DB::table('type_chambre')->get(['id_type_chambre', 'name']) as $type) {
            DB::table('type_chambre')->where('id_type_chambre', $type->id_type_chambre)
                ->update(['nb_lits' => TypeChambre::litsSelonNom($type->name)]);
        }
    }

    public function down(): void
    {
        Schema::table('type_chambre', fn (Blueprint $t) => $t->dropColumn('nb_lits'));
    }
};
