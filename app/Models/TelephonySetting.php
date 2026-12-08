<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * Conexión con el proveedor de telefonía (Twilio o Telnyx). Las credenciales son del
 * cliente: sus minutos y números se cobran en su propia cuenta.
 */
class TelephonySetting extends Model
{
    use \App\Models\Concerns\SingleRow;

    /** Tarifas de referencia en USD (Twilio, números locales). El cliente las ajusta a su país. */
    public const DEFAULT_RATES = [
        'currency' => 'USD',
        'number_monthly' => 1.15,
        'inbound_per_min' => 0.0085,
        'outbound_per_min' => 0.014,
        'browser_per_min' => 0.004,
        'recording_per_min' => 0.0025,
    ];

    public const DEFAULT_GREETING = 'Gracias por llamar. En un momento te atendemos.';

    public const DEFAULT_UNAVAILABLE = 'En este momento no podemos atenderte. Escríbenos por WhatsApp a este mismo número y te respondemos pronto.';

    protected $fillable = [
        'is_enabled', 'provider', 'account_sid', 'auth_token', 'twilio_api_key_sid', 'twilio_api_key_secret', 'telnyx_credential_connection_id', 'telnyx_api_key', 'telnyx_public_key', 'telnyx_texml_app_id', 'account_name', 'webhook_token',
        'inbound_mode', 'forward_to', 'ring_seconds', 'greeting', 'unavailable_message', 'rates',
        'last_verified_at', 'last_error', 'last_webhook_at',
    ];

    protected $hidden = ['auth_token', 'twilio_api_key_secret', 'telnyx_api_key', 'telnyx_public_key', 'webhook_token'];

    protected $casts = [
        'is_enabled' => 'boolean',
        'auth_token' => 'encrypted',
        'twilio_api_key_secret' => 'encrypted',
        'telnyx_api_key' => 'encrypted',
        'telnyx_public_key' => 'encrypted',
        'rates' => 'array',
        'ring_seconds' => 'integer',
        'last_verified_at' => 'datetime',
        'last_webhook_at' => 'datetime',
    ];

    public static function current(): self
    {
        return static::singleRow(['webhook_token' => Str::random(48)]);
    }

    public static function enabled(): bool
    {
        return rescue(fn () => static::query()->where('is_enabled', true)->exists(), false, false);
    }

    public function hasCredentials(?string $provider = null): bool
    {
        return match ($provider ?? $this->provider) {
            'telnyx' => filled($this->telnyx_api_key) && filled($this->telnyx_public_key),
            default => filled($this->account_sid) && filled($this->auth_token),
        };
    }

    public function isReady(): bool
    {
        return $this->is_enabled && $this->hasCredentials();
    }

    /** @return array<string, mixed> */
    public function effectiveRates(): array
    {
        return array_merge(self::DEFAULT_RATES, array_filter($this->rates ?? [], fn ($v) => $v !== null && $v !== ''));
    }

    /** Las llamadas entrantes timbran en el navegador de los agentes. */
    public function answersInBrowser(): bool
    {
        return $this->isReady() && $this->inbound_mode === 'browser';
    }

    public function greetingText(): string
    {
        return filled($this->greeting) ? $this->greeting : self::DEFAULT_GREETING;
    }

    public function unavailableText(): string
    {
        return filled($this->unavailable_message) ? $this->unavailable_message : self::DEFAULT_UNAVAILABLE;
    }
}
