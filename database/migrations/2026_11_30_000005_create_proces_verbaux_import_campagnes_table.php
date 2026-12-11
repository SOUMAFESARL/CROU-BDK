<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Procès-verbaux : une liste importée peut concerner plusieurs campagnes (docs/notes/proces-verbaux.md).
 * - `proces_verbaux_import_campagnes` relie une liste à ses campagnes (reprise de `proces_verbaux_imports.campagne_id`) ;
 * - `campagne_id` est retiré des listes et des lignes : la campagne d'une ligne est celle(s) de sa liste. L'unicité
 *   « un étudiant une fois par campagne et par année » est contrôlée à l'import (ImportProcesVerbaux).
 */
return new class extends Migration
{
    private const PIVOT = 'proces_verbaux_import_campagnes';

    public function up(): void
    {
        if (! Schema::hasTable(self::PIVOT)) {
            Schema::create(self::PIVOT, function (Blueprint $t) {
                $t->string('import_id', 36);
                $t->string('campagne_id', 36)->index();
                $t->primary(['import_id', 'campagne_id']);
            });
        }

        if (Schema::hasColumn('proces_verbaux_imports', 'campagne_id')) {
            DB::table(self::PIVOT)->insertUsing(['import_id', 'campagne_id'],
                DB::table('proces_verbaux_imports')->whereNotNull('campagne_id')->select('id_import', 'campagne_id'));
            Schema::table('proces_verbaux_imports', function (Blueprint $t) {
                $t->dropIndex(['campagne_id']);
                $t->dropColumn('campagne_id');
            });
        }

        if (Schema::hasColumn('proces_verbaux', 'campagne_id')) {
            Schema::table('proces_verbaux', function (Blueprint $t) {
                $t->dropUnique(['campagne_id', 'matricule', 'annee']);
                $t->dropColumn('campagne_id');
            });
            Schema::table('proces_verbaux', function (Blueprint $t) {
                $t->unique(['import_id', 'matricule', 'annee']);
                $t->index(['matricule', 'annee']);
            });
        }
    }

    /** Retour à une campagne par liste : la première campagne liée est conservée. */
    public function down(): void
    {
        Schema::table('proces_verbaux_imports', fn (Blueprint $t) => $t->string('campagne_id', 36)->nullable()->index());
        Schema::table('proces_verbaux', function (Blueprint $t) {
            $t->dropUnique(['import_id', 'matricule', 'annee']);
            $t->dropIndex(['matricule', 'annee']);
            $t->string('campagne_id', 36)->nullable();
        });
        foreach (DB::table(self::PIVOT)->orderBy('campagne_id')->get()->groupBy('import_id') as $import => $liens) {
            DB::table('proces_verbaux_imports')->where('id_import', $import)->update(['campagne_id' => $liens->first()->campagne_id]);
            DB::table('proces_verbaux')->where('import_id', $import)->update(['campagne_id' => $liens->first()->campagne_id]);
        }
        Schema::dropIfExists(self::PIVOT);
    }
};
