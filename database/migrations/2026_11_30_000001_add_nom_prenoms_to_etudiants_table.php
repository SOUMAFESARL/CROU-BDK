<?php

use App\Support\NomEtudiant;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Nom et prénoms de l'étudiant saisis séparément (formulaires de demande, admission directe, fiche étudiant).
 * `name` reste rempli avec « NOM Prénoms » (Etudiant::synchroniserNomPrenoms) pour l'API mobile, les e-mails et les PDF.
 * Les fiches existantes sont reprises depuis `name` : premier mot = nom, le reste = prénoms (à corriger au besoin
 * depuis la fiche de l'étudiant pour un nom composé). Idempotente.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('etudiants')) {
            return;
        }

        Schema::table('etudiants', function (Blueprint $t) {
            if (! Schema::hasColumn('etudiants', 'nom')) {
                $t->string('nom', 100)->nullable()->after('name');
            }
            if (! Schema::hasColumn('etudiants', 'prenoms')) {
                $t->string('prenoms', 150)->nullable()->after('nom');
            }
        });

        DB::table('etudiants')->whereNull('nom')->whereNotNull('name')->orderBy('id_etudiant')
            ->select(['id_etudiant', 'name'])
            ->chunk(500, function ($etudiants) {
                foreach ($etudiants as $etudiant) {
                    $parties = NomEtudiant::separer($etudiant->name);
                    if ($parties['nom'] === '') {
                        continue;
                    }
                    DB::table('etudiants')->where('id_etudiant', $etudiant->id_etudiant)
                        ->update(['nom' => mb_substr($parties['nom'], 0, 100), 'prenoms' => mb_substr($parties['prenoms'], 0, 150) ?: null]);
                }
            });
    }

    public function down(): void
    {
        if (! Schema::hasTable('etudiants')) {
            return;
        }
        Schema::table('etudiants', function (Blueprint $t) {
            foreach (['prenoms', 'nom'] as $colonne) {
                if (Schema::hasColumn('etudiants', $colonne)) {
                    $t->dropColumn($colonne);
                }
            }
        });
    }
};
