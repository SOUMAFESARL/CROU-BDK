<?php

use Illuminate\Database\Migrations\Migration;

/**
 * Sans effet : elle transmettait au service Accueil et Logements les permutations « en attente d'accord » quand
 * l'accord du second étudiant avait été supprimé. Cet accord est de nouveau exigé (docs/notes/reaffectations.md) :
 * les permutations qui l'attendent doivent rester en attente de sa réponse.
 */
return new class extends Migration
{
    public function up(): void
    {
        //
    }

    public function down(): void
    {
        //
    }
};
