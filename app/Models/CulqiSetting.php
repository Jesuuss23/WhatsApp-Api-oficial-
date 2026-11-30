<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class CulqiSetting extends Model
{
    /** Métodos que muestra el Checkout de Culqi (claves de paymentMethods). */
    public const METHODS = [
        'tarjeta' => 'Tarjeta de crédito o débito',
        'yape' => 'Yape',
        'billetera' => 'Billeteras móviles (Plin y otras)',
        'bancaMovil' => 'Banca móvil (PagoEfectivo)',
        'agente' => 'Agentes y bodegas (PagoEfectivo)',
        'cuotealo' => 'Cuotéalo BCP',
    ];

    protected $fillable = [
        'is_enabled', 'mode', 'public_key_test', 'secret_key_test', 'public_key_live', 'secret_key_live',
        'rsa_id', 'rsa_public_key', 'webhook_token', 'enabled_methods', 'link_expiration_hours',
        'last_verified_at', 'last_error', 'last_webhook_at',
    ];

    protected $hidden = ['secret_key_test', 'secret_key_live', 'webhook_token'];

    protected $casts = [
        'is_enabled' => 'boolean',
        'secret_key_test' => 'encrypted',
        'secret_key_live' => 'encrypted',
        'enabled_methods' => 'array',
        'link_expiration_hours' => 'integer',
        'last_verified_at' => 'datetime',
        'last_webhook_at' => 'datetime',
    ];

    public static function current(): self
    {
        $settings = static::firstOrCreate(['id' => 1], [
            'webhook_token' => Str::random(48),
            'enabled_methods' => ['tarjeta', 'yape'],
        ]);

        return $settings->wasRecentlyCreated ? $settings->fresh() : $settings;
    }

    public function publicKey(): ?string
    {
        return $this->mode === 'live' ? $this->public_key_live : $this->public_key_test;
    }

    public function secretKey(): ?string
    {
        return $this->mode === 'live' ? $this->secret_key_live : $this->secret_key_test;
    }

    public function isReady(): bool
    {
        return $this->is_enabled && filled($this->publicKey()) && filled($this->secretKey());
    }

    /** @return array<string, bool> */
    public function checkoutMethods(): array
    {
        $enabled = $this->enabled_methods ?: ['tarjeta'];
        $methods = [];
        foreach (array_keys(self::METHODS) as $key) {
            $methods[$key] = in_array($key, $enabled, true);
        }

        return $methods;
    }

    /** Yape, billeteras, PagoEfectivo y Cuotéalo necesitan una orden creada en Culqi. */
    public function needsCulqiOrder(): bool
    {
        return (bool) array_diff($this->enabled_methods ?: [], ['tarjeta']);
    }

    public static function mask(?string $value): ?string
    {
        if (! $value) {
            return null;
        }

        return strlen($value) <= 16
            ? substr($value, 0, 8).'••••'
            : Str::mask($value, '•', 8, strlen($value) - 12);
    }
}
