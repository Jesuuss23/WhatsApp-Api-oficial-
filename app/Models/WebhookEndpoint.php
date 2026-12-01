<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * URL de otro sistema que recibe avisos firmados (HMAC-SHA256) cuando pasa
 * algo en el CRM.
 */
class WebhookEndpoint extends Model
{
    public const EVENTS = [
        'message.received' => 'Llega un mensaje de un cliente',
        'contact.created' => 'Se crea un contacto',
        'conversation.closed' => 'Se cierra una conversación',
        'order.created' => 'Se registra un pedido',
        'order.status_changed' => 'Cambia el estado de un pedido',
    ];

    public const CACHE_KEY = 'webhooks:active';

    protected $fillable = ['name', 'url', 'events', 'signing_secret', 'is_active', 'last_success_at', 'last_failure_at', 'last_error', 'consecutive_failures'];

    protected $hidden = ['signing_secret'];

    protected $casts = [
        'events' => 'array',
        'signing_secret' => 'encrypted',
        'is_active' => 'boolean',
        'last_success_at' => 'datetime',
        'last_failure_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::creating(fn (self $e) => $e->signing_secret ??= self::newSecret());
        static::saved(fn () => Cache::forget(self::CACHE_KEY));
        static::deleted(fn () => Cache::forget(self::CACHE_KEY));
    }

    public static function newSecret(): string
    {
        return 'whsec_'.Str::random(40);
    }

    public function deliveries()
    {
        return $this->hasMany(WebhookDelivery::class);
    }

    public function sign(string $timestamp, string $body): string
    {
        return 'sha256='.hash_hmac('sha256', $timestamp.'.'.$body, $this->signing_secret);
    }
}
