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

    /** Líneas que reciben y envían, la principal primero. */
    public static function lines()
    {
        return static::query()->where('is_active', true)->orderByDesc('is_default')->orderBy('id')->get();
    }

    /**
     * Líneas que se muestran en la bandeja: activas y sin error de configuración.
     * La principal siempre está (los chats sin línea guardada van por ella).
     */
    public static function inboxLines()
    {
        return static::lines()->filter(fn (self $a) => $a->is_default || blank($a->last_error))->values();
    }

    /** Línea activa que corresponde al phone_number_id que Meta manda en el webhook. */
    public static function byPhoneNumberId(?string $phoneNumberId): ?self
    {
        return filled($phoneNumberId)
            ? static::query()->where('phone_number_id', $phoneNumberId)->where('is_active', true)->first()
            : null;
    }

    /** «Principal · +51 987 654 321» para la bandeja. */
    public function label(): string
    {
        return $this->display_phone_number ? "{$this->name} · {$this->display_phone_number}" : $this->name;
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
