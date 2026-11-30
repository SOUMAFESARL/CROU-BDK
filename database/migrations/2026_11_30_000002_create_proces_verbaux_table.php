<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Procès-verbaux de délibération importés depuis Excel (Gestion hébergement › Procès-verbaux).
 * - `proces_verbaux_imports` : une liste importée (titre, campagne, fichier), retirée d'un bloc depuis l'historique ;
 * - `proces_verbaux` : une ligne par étudiant ; toutes les listes forment la liste globale. Un étudiant ne figure
 *   qu'une fois par campagne et par année (matricule + année uniques dans une campagne).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('proces_verbaux_imports')) {
            Schema::create('proces_verbaux_imports', function (Blueprint $t) {
                $t->string('id_import', 36)->primary();
                $t->string('titre', 150);
                $t->string('campagne_id', 36)->index();
                $t->string('fichier', 255)->nullable();
                $t->string('importe_par', 50)->nullable();
                $t->timestamps();
            });
        }

        if (! Schema::hasTable('proces_verbaux')) {
            Schema::create('proces_verbaux', function (Blueprint $t) {
                $t->string('id_proces_verbal', 36)->primary();
                $t->string('import_id', 36)->index();
                $t->string('campagne_id', 36);
                $t->string('matricule', 50);
                $t->string('nom', 100);
                $t->string('prenoms', 150);
                $t->string('filiere', 150);
                $t->string('niveau', 100);
                $t->unsignedInteger('rang')->nullable();
                $t->decimal('moyenne', 5, 2);
                $t->decimal('pourcentage_ue', 5, 2);
                $t->string('annee', 9);
                $t->timestamps();

                $t->unique(['campagne_id', 'matricule', 'annee']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('proces_verbaux');
        Schema::dropIfExists('proces_verbaux_imports');
    }
};
