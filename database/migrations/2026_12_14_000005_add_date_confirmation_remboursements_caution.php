<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Remboursement de caution : après « Valider le remboursement » par le service (statut `a_confirmer`),
 * l'étudiant valide à son tour depuis son espace ; la date de sa validation est conservée.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('remboursements_caution') || Schema::hasColumn('remboursements_caution', 'date_confirmation')) {
            return;
        }

        Schema::table('remboursements_caution', function (Blueprint $table) {
            $table->timestamp('date_confirmation')->nullable()->after('commentaire_validation');
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('remboursements_caution', 'date_confirmation')) {
            Schema::table('remboursements_caution', function (Blueprint $table) {
                $table->dropColumn('date_confirmation');
            });
        }
    }
};
