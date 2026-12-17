<?php

namespace App\Support;

use Illuminate\Database\Eloquent\Model;

/**
 * Retient, le temps d'une requête suivie par le journal d'activité, les modèles créés
 * et les noms des colonnes modifiées (jamais leurs valeurs).
 */
class ModificationsRequete
{
    private const IGNOREES = ['created_at', 'updated_at', 'deleted_at', 'created_by', 'updated_by', 'deleted_by', 'remember_token', 'date_mise_a_jour'];

    private bool $active = false;

    /** @var list<array{table: string, id: string}> */
    private array $crees = [];

    /** @var list<array{table: string, id: string, champs: list<string>}> */
    private array $modifies = [];

    public function demarrer(): void
    {
        $this->active = true;
        $this->crees = $this->modifies = [];
    }

    public function arreter(): void
    {
        $this->active = false;
    }

    public function creation(Model $model): void
    {
        if ($this->active) {
            $this->crees[] = ['table' => $model->getTable(), 'id' => (string) $model->getKey()];
        }
    }

    public function modification(Model $model): void
    {
        if ($this->active && $champs = array_values(array_diff(array_keys($model->getChanges()), self::IGNOREES))) {
            $this->modifies[] = ['table' => $model->getTable(), 'id' => (string) $model->getKey(), 'champs' => $champs];
        }
    }

    /** Identifiant du premier élément créé dans cette table. */
    public function cree(string $table): ?string
    {
        return collect($this->crees)->firstWhere('table', $table)['id'] ?? null;
    }

    /**
     * Colonnes modifiées sur cet élément ; sans table, sur tous les modèles modifiés.
     *
     * @return list<string>
     */
    public function champs(?string $table, ?string $id): array
    {
        return collect($this->modifies)
            ->when($table !== null, fn ($lignes) => $lignes->where('table', $table)->where('id', $id))
            ->flatMap(fn (array $ligne) => $ligne['champs'])->unique()->values()->all();
    }
}
