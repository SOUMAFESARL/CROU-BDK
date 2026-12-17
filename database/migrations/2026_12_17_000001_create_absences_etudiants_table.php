<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Demandes d'autorisation d'absence hors de Bondoukou des résidents (docs/notes/absences-etudiants.md).
 * La chambre et la cité sont celles de l'étudiant au moment de la demande.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('absences_etudiants')) {
            return;
        }

        Schema::create('absences_etudiants', function (Blueprint $table) {
            $table->uuid('id_absence')->primary();
            $table->string('numero', 30)->unique();
            $table->string('etudiant_id', 150)->index();
            $table->string('assignation_id', 150)->nullable();
            $table->string('chambre_id', 150)->nullable();
            $table->string('cite_id', 150)->nullable()->index();

            // courte (2 semaines au plus, gestionnaire de cité) ou longue (chef de service) : calculé depuis les dates.
            $table->string('type', 20)->index();
            $table->dateTime('date_depart')->index();
            $table->dateTime('date_retour');
            $table->text('motif');

            // en_attente, accordee, rejetee, annulee (App\Models\AbsenceEtudiant::STATUTS).
            $table->string('statut', 20)->default('en_attente')->index();
            $table->text('commentaire_decision')->nullable();
            $table->string('decide_par', 150)->nullable();
            $table->string('decideur_nom')->nullable();
            $table->dateTime('decide_at')->nullable();
            // Image de la signature apposée à l'accord (disque privé).
            $table->string('signature')->nullable();

            $table->string('supprime_par', 150)->nullable();
            $table->softDeletes();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('absences_etudiants');
    }
};
