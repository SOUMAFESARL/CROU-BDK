<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Réaffectations et permutations de chambre (docs/notes/reaffectations.md) :
 * - `reaffectations` : une demande (initiée par l'étudiant ou par le service Accueil et Logements),
 *   avec la chambre de départ, la chambre d'arrivée et la décision ;
 * - `reaffectation_etapes` : trace de chaque étape (dépôt, accord du second étudiant, décision, exécution).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('reaffectations')) {
            Schema::create('reaffectations', function (Blueprint $table) {
                $table->uuid('id_reaffectation')->primary();
                $table->string('numero', 30)->unique();
                // reaffectation : nouvelle chambre ; permutation : échange avec un autre résident.
                $table->string('type', 20)->index();
                // etudiant : demande depuis l'espace étudiant ; admin : décision directe du service.
                $table->string('origine', 20)->default('etudiant');
                // sante, conflit, autre (App\Models\Reaffectation::MOTIFS).
                $table->string('motif', 30)->index();
                $table->text('details')->nullable();
                $table->string('statut', 30)->default('en_attente')->index();

                // Demandeur et sa chambre au moment de la demande.
                $table->string('etudiant_id', 150)->index();
                $table->string('assignation_id', 150)->nullable()->index();
                $table->string('chambre_origine_id', 150)->nullable()->index();
                $table->unsignedBigInteger('lit_origine_id')->nullable();
                $table->string('cite_origine_id', 150)->nullable()->index();

                // Permutation : second étudiant et sa chambre.
                $table->string('etudiant_tiers_id', 150)->nullable()->index();
                $table->string('assignation_tiers_id', 150)->nullable();
                $table->string('chambre_tiers_id', 150)->nullable();
                $table->unsignedBigInteger('lit_tiers_id')->nullable();
                $table->timestamp('reponse_tiers_at')->nullable();

                // Chambre et lit d'arrivée du demandeur, connus à l'exécution.
                $table->string('chambre_destination_id', 150)->nullable()->index();
                $table->unsignedBigInteger('lit_destination_id')->nullable();
                $table->string('cite_destination_id', 150)->nullable();

                $table->text('commentaire_decision')->nullable();
                $table->string('traite_par', 150)->nullable();
                $table->timestamp('traite_at')->nullable();
                $table->timestamp('execute_at')->nullable()->index();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('reaffectation_etapes')) {
            Schema::create('reaffectation_etapes', function (Blueprint $table) {
                $table->id();
                $table->string('reaffectation_id', 150)->index();
                $table->string('statut', 30);
                $table->string('libelle', 150);
                // etudiant, tiers (second étudiant), admin.
                $table->string('acteur_type', 20);
                $table->string('acteur_id', 150)->nullable();
                $table->string('auteur_nom')->nullable();
                $table->text('commentaire')->nullable();
                $table->timestamp('created_at')->nullable();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('reaffectation_etapes');
        Schema::dropIfExists('reaffectations');
    }
};
