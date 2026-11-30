<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class WhatsAppAccount extends Model
{
    protected $table = 'whatsapp_accounts';

    protected $fillable = [
        'name', 'phone_number_id', 'business_account_id', 'app_id',
        'access_token', 'app_secret', 'verify_token', 'graph_version',
        'display_phone_number', 'verified_name', 'quality_rating', 'messaging_limit',
        'is_default', 'is_active', 'last_verified_at', 'last_error', 'last_webhook_at',
    ];

    protected $hidden = ['access_token', 'app_secret', 'verify_token'];

    protected $casts = [
        'access_token' => 'encrypted',
        'app_secret' => 'encrypted',
        'verify_token' => 'encrypted',
        'is_default' => 'boolean',
        'is_active' => 'boolean',
        'last_verified_at' => 'datetime',
        'last_webhook_at' => 'datetime',
    ];

    /**
     * Cuenta que usa el sistema para enviar y recibir.
     */
    public static function current(): ?self
    {
        return static::query()
            ->where('is_active', true)
            ->orderByDesc('is_default')
            ->orderBy('id')
            ->first();
    }

    /**
     * Muestra solo los últimos caracteres de un secreto.
     */
    public static function mask(?string $secret): ?string
    {
        if (! $secret) {
            return null;
        }

        return str_repeat('•', 8).substr($secret, -4);
    }
}
