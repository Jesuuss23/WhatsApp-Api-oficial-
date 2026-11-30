<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AlertRule extends Model
{
    protected $fillable = ['type', 'is_active', 'roles', 'user_ids', 'channels', 'severity'];

    protected $casts = [
        'is_active' => 'boolean',
        'roles' => 'array',
        'user_ids' => 'array',
        'channels' => 'array',
    ];

    /** Regla guardada o, si no existe, la de config/alerts.php. */
    public static function for(string $type): self
    {
        $defaults = config("alerts.types.{$type}");

        return static::firstWhere('type', $type) ?? new static([
            'type' => $type,
            'is_active' => true,
            'roles' => $defaults['roles'] ?? [],
            'user_ids' => [],
            'channels' => $defaults['channels'] ?? ['panel'],
            'severity' => $defaults['severity'] ?? 'media',
        ]);
    }
}
