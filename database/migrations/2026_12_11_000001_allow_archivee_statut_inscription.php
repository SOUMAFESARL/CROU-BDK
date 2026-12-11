<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Ajoute `archivee` à l'énumération `etudiants.statut_inscription`.
 * Ce statut est posé à la clôture du séjour (état des lieux de sortie, `DossierWorkflow`) et lu par la réadmission ;
 * absent de l'énumération du schéma d'origine, il faisait échouer l'enregistrement sous MySQL en mode strict.
 */
return new class extends Migration
{
    private const STATUTS = ['en_attente', 'en_verification', 'residents', 'demande', 'annuler'];

    public function up(): void
    {
        $this->definir([...self::STATUTS, 'archivee']);
    }

    public function down(): void
    {
        if (Schema::hasColumn('etudiants', 'statut_inscription') && DB::getDriverName() === 'mysql') {
            DB::table('etudiants')->where('statut_inscription', 'archivee')->update(['statut_inscription' => 'annuler']);
        }
        $this->definir(self::STATUTS);
    }

    /** Uniquement sous MySQL : les tests SQLite déclarent la colonne en texte libre. */
    private function definir(array $statuts): void
    {
        if (! Schema::hasColumn('etudiants', 'statut_inscription') || DB::getDriverName() !== 'mysql') {
            return;
        }

        $valeurs = implode(',', array_map(fn (string $statut) => "'{$statut}'", $statuts));
        DB::statement("ALTER TABLE etudiants MODIFY statut_inscription ENUM({$valeurs}) NULL DEFAULT 'demande'");
    }
};
