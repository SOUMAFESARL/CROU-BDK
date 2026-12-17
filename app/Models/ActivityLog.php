<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class ActivityLog extends Model
{
    protected $guarded = [];
    protected $casts = ['context' => 'array', 'success' => 'boolean'];
    protected $keyType = 'string';
    public $incrementing = false;

    protected static function booted(): void
    {
        static::creating(function (ActivityLog $log) {
            $log->id ??= (string) Str::uuid();
        });
    }

    /**
     * Opération réussie ? Les lignes antérieures à la colonne `success` sont déduites du code HTTP
     * et, pour une connexion, de la présence d'un utilisateur identifié.
     */
    public function estReussie(): ?bool
    {
        if ($this->success !== null || !$this->status_code) {
            return $this->success;
        }

        return $this->status_code < 400 && !($this->action === 'login' && !$this->actor_id);
    }
}
