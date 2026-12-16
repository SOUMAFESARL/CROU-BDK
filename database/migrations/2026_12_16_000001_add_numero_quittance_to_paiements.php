<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * « Nouveau paiement » : numéro de la quittance remise à l'étudiant, saisi par l'agent et propre à chaque paiement.
 * Index simple et non unique : les types cochés ensemble (un paiement par type, même `encaissement_id`) portent le même
 * numéro ; l'unicité entre paiements est contrôlée par `PaiementService::creerPaiements`.
 * Vide pour les paiements déjà enregistrés et ceux créés hors de ce formulaire (paiement en ligne, remboursement…).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('paiements') || Schema::hasColumn('paiements', 'numero_quittance')) {
            return;
        }

        Schema::table('paiements', function (Blueprint $table) {
            $table->string('numero_quittance', 50)->nullable()->index();
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('paiements') && Schema::hasColumn('paiements', 'numero_quittance')) {
            Schema::table('paiements', function (Blueprint $table) {
                $table->dropIndex(['numero_quittance']);
                $table->dropColumn('numero_quittance');
            });
        }
    }
};
