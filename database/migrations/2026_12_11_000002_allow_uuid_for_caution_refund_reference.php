<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** `cautions.paiement_restitution_id` reçoit l'identifiant du paiement de restitution, un UUID (colonne entière à l'origine). */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('cautions', 'paiement_restitution_id') && DB::getDriverName() === 'mysql') {
            DB::statement("ALTER TABLE cautions MODIFY paiement_restitution_id VARCHAR(150) NULL COMMENT 'ID du paiement de restitution'");
        }
    }

    public function down(): void
    {
        // Les identifiants déjà enregistrés sont des UUID : revenir à une colonne entière les perdrait.
    }
};
