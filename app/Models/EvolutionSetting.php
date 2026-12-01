<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Servidor de Evolution API (una sola fila). La API key va cifrada. */
class EvolutionSetting extends Model
{
    protected $fillable = ['base_url', 'api_key', 'last_checked_at', 'last_error'];

    protected $hidden = ['api_key'];

    protected $casts = ['api_key' => 'encrypted', 'last_checked_at' => 'datetime'];

    public static function current(): self
    {
        return static::query()->first() ?? new static;
    }

    public function isConfigured(): bool
    {
        return filled($this->base_url) && filled($this->api_key);
    }
}
