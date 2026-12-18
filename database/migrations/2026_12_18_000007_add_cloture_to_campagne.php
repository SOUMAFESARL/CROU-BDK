<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Clôture d'une campagne depuis la liste des campagnes (bouton « Clôturer » du menu « Gérer ») : fin des séjours de
 * la campagne (libération des chambres), avec un motif obligatoire. La campagne est clôturée dès cet instant, même
 * avant l'échéance des contrats.
 *
 * Idempotente.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('campagne') || Schema::hasColumn('campagne', 'cloturee_at')) {
            return;
        }

        Schema::table('campagne', function (Blueprint $table) {
            $table->dateTime('cloturee_at')->nullable();
            $table->string('motif_cloture', 100)->nullable();
            $table->string('cloturee_par', 36)->nullable();
            // Libérations de chambre enregistrées à la clôture (résidents en séjour à cet instant).
            $table->unsignedInteger('sejours_clotures')->nullable();
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('campagne') && Schema::hasColumn('campagne', 'cloturee_at')) {
            Schema::table('campagne', function (Blueprint $table) {
                $table->dropColumn(['cloturee_at', 'motif_cloture', 'cloturee_par', 'sejours_clotures']);
            });
        }
    }
};
