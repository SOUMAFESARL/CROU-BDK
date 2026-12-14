<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Dossiers de remboursement de caution (Paiements › « Remboursement de caution ») : un dossier par sortie de chambre,
 * de la demande (étudiant ou administration) au versement. Les montants viennent du décompte de sortie
 * (`departure_settlements`), seul le montant versé est enregistré ici.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('remboursements_caution')) {
            return;
        }

        Schema::create('remboursements_caution', function (Blueprint $table) {
            $table->uuid('id_remboursement')->primary();
            $table->string('reference', 30)->unique();
            $table->string('etudiant_id', 150)->index();
            $table->string('demande_sortie_id', 150)->unique();
            $table->string('decompte_id', 150)->nullable()->index();
            $table->string('origine', 20)->default('etudiant');
            $table->string('statut', 30)->default('demande')->index();

            // Coordonnées de versement indiquées par l'étudiant (ou par l'administration à la création du dossier).
            $table->string('mode_versement', 30)->nullable();
            $table->string('telephone_versement', 20)->nullable();
            $table->string('titulaire', 150)->nullable();
            $table->string('banque', 150)->nullable();
            $table->string('rib', 40)->nullable();
            $table->text('observations')->nullable();

            $table->timestamp('date_demande')->nullable();
            $table->timestamp('date_calcul')->nullable();
            $table->timestamp('date_validation')->nullable();
            $table->string('valide_par', 150)->nullable();
            $table->text('commentaire_validation')->nullable();
            $table->timestamp('date_rejet')->nullable();
            $table->string('rejete_par', 150)->nullable();
            $table->text('motif_rejet')->nullable();

            $table->decimal('montant_verse', 12, 2)->nullable();
            $table->string('mode_reglement', 30)->nullable();
            $table->string('reference_versement', 100)->nullable();
            $table->timestamp('date_versement')->nullable();
            $table->string('verse_par', 150)->nullable();
            $table->string('paiement_id', 150)->nullable();

            $table->json('historique')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('remboursements_caution');
    }
};
