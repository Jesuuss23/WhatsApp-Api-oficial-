<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Minishlink\WebPush\VAPID;

class AlertSetting extends Model
{
    protected $fillable = [
        'vapid_public_key', 'vapid_private_key', 'whatsapp_number', 'email',
        'webhook_silence_hours', 'health', 'last_health_at',
    ];

    protected $hidden = ['vapid_private_key'];

    protected $casts = [
        'vapid_private_key' => 'encrypted',
        'health' => 'array',
        'last_health_at' => 'datetime',
        'webhook_silence_hours' => 'integer',
    ];

    public static function current(): self
    {
        $settings = static::firstOrCreate(['id' => 1]);
        $settings = $settings->wasRecentlyCreated ? $settings->fresh() : $settings;

        // Las llaves VAPID para notificaciones push se generan solas la primera vez.
        if (! $settings->vapid_public_key) {
            try {
                $keys = VAPID::createVapidKeys();
                $settings->update([
                    'vapid_public_key' => $keys['publicKey'],
                    'vapid_private_key' => $keys['privateKey'],
                ]);
            } catch (\Throwable $e) {
                report($e);
            }
        }

        return $settings;
    }
}
