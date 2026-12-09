<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * La base importée du dump de production contient des tables `cache` (une seule colonne `key`) et `sessions`
 * (id entier, MyISAM) héritées de l'ancienne application, tandis que les migrations de base sont marquées comme
 * exécutées. Avec CACHE_STORE=database, toute écriture du cache échoue : 500 sur les connexions (limitation des
 * tentatives) et le mot de passe oublié (throttle). Leur contenu est jetable : on recrée seulement les tables
 * qui n'ont pas le format Laravel. La migration peut être relancée sans effet.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!$this->conforme('cache', ['key', 'value', 'expiration'])) {
            Schema::dropIfExists('cache');
            Schema::create('cache', function (Blueprint $table) {
                $this->innodb($table);
                $table->string('key')->primary();
                $table->mediumText('value');
                $table->integer('expiration')->index();
            });
        }

        if (!$this->conforme('cache_locks', ['key', 'owner', 'expiration'])) {
            Schema::dropIfExists('cache_locks');
            Schema::create('cache_locks', function (Blueprint $table) {
                $this->innodb($table);
                $table->string('key')->primary();
                $table->string('owner');
                $table->integer('expiration')->index();
            });
        }

        $idTexte = Schema::hasTable('sessions')
            && in_array(strtolower(Schema::getColumnType('sessions', 'id')), ['varchar', 'string', 'char', 'text'], true);
        if (!$idTexte || !$this->conforme('sessions', ['id', 'user_id', 'ip_address', 'user_agent', 'payload', 'last_activity'])) {
            Schema::dropIfExists('sessions');
            Schema::create('sessions', function (Blueprint $table) {
                $this->innodb($table);
                $table->string('id')->primary();
                $table->string('user_id')->nullable()->index();
                $table->string('ip_address', 45)->nullable();
                $table->text('user_agent')->nullable();
                $table->longText('payload');
                $table->integer('last_activity')->index();
            });
        }
    }

    public function down(): void
    {
        // Rien à restaurer : les anciennes tables étaient inutilisables.
    }

    private function conforme(string $table, array $colonnes): bool
    {
        return Schema::hasTable($table) && Schema::hasColumns($table, $colonnes);
    }

    private function innodb(Blueprint $table): void
    {
        if (Schema::getConnection()->getDriverName() === 'mysql') {
            $table->engine('InnoDB');
        }
    }
};
