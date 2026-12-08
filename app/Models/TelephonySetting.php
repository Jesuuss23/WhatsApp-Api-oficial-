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

    public const TIMEZONE = 'America/Lima';

    /** Música de espera pública de Twilio (sirve también para Telnyx). */
    public const DEFAULT_HOLD_MUSIC = 'http://com.twilio.music.classical.s3.amazonaws.com/BusyStrings.mp3';

    public const DEFAULT_HOLD = 'Todos nuestros asesores están ocupados. Por favor espera en línea, en breve te atendemos.';

    public const DEFAULT_AFTER_HOURS = 'Gracias por llamar. En este momento estamos fuera de nuestro horario de atención.';

    public const DEFAULT_VOICEMAIL = 'Déjanos tu mensaje después del tono y te devolveremos la llamada.';

    /** Lunes a viernes de 9 a 18 y sábado de 9 a 13. */
    public const DEFAULT_HOURS = [
        '1' => [['open' => '09:00', 'close' => '18:00']],
        '2' => [['open' => '09:00', 'close' => '18:00']],
        '3' => [['open' => '09:00', 'close' => '18:00']],
        '4' => [['open' => '09:00', 'close' => '18:00']],
        '5' => [['open' => '09:00', 'close' => '18:00']],
        '6' => [['open' => '09:00', 'close' => '13:00']],
        '7' => [],
    ];

    public const DEFAULT_RECORDING_NOTICE = 'Esta llamada puede ser grabada para mejorar nuestra atención.';

    public const DEFAULT_GREETING = 'Gracias por llamar. En un momento te atendemos.';

    public const DEFAULT_UNAVAILABLE = 'En este momento no podemos atenderte. Escríbenos por WhatsApp a este mismo número y te respondemos pronto.';

    protected $fillable = [
        'is_enabled', 'provider', 'account_sid', 'auth_token', 'twilio_api_key_sid', 'twilio_api_key_secret', 'telnyx_credential_connection_id', 'telnyx_api_key', 'telnyx_public_key', 'telnyx_texml_app_id', 'account_name', 'webhook_token',
        'inbound_mode', 'forward_to', 'ring_seconds', 'greeting', 'unavailable_message', 'rates',
        'last_verified_at', 'last_error', 'last_webhook_at',
        'business_hours_enabled', 'business_hours', 'after_hours_message', 'queue_enabled', 'queue_max_wait',
        'hold_music_url', 'hold_message', 'voicemail_enabled', 'voicemail_message',
        'record_calls', 'recording_notice', 'recording_notice_text', 'recording_delete_remote',
        'recording_retention_days', 'recording_transcribe', 'recording_summarize',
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
        'business_hours_enabled' => 'boolean',
        'business_hours' => 'array',
        'queue_enabled' => 'boolean',
        'queue_max_wait' => 'integer',
        'voicemail_enabled' => 'boolean',
        'record_calls' => 'boolean',
        'recording_notice' => 'boolean',
        'recording_delete_remote' => 'boolean',
        'recording_retention_days' => 'integer',
        'recording_transcribe' => 'boolean',
        'recording_summarize' => 'boolean',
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

    /** ¿Está dentro del horario de atención? Sin horario activado, siempre. */
    public function isOpen(?\DateTimeInterface $at = null): bool
    {
        if (! $this->business_hours_enabled) {
            return true;
        }

        $now = \Illuminate\Support\Carbon::instance($at ?? now())->timezone(self::TIMEZONE);
        $hours = $this->business_hours ?? self::DEFAULT_HOURS;
        $time = $now->format('H:i');

        foreach ($hours[(string) $now->dayOfWeekIso] ?? [] as $range) {
            $open = $range['open'] ?? null;
            $close = $range['close'] ?? null;
            if ($open && $close && $time >= $open && $time < $close) {
                return true;
            }
        }

        return false;
    }

    public function holdMusic(): string
    {
        return filled($this->hold_music_url) ? $this->hold_music_url : self::DEFAULT_HOLD_MUSIC;
    }

    public function holdText(): string
    {
        return filled($this->hold_message) ? $this->hold_message : self::DEFAULT_HOLD;
    }

    public function afterHoursText(): string
    {
        return filled($this->after_hours_message) ? $this->after_hours_message : self::DEFAULT_AFTER_HOURS;
    }

    public function voicemailText(): string
    {
        return filled($this->voicemail_message) ? $this->voicemail_message : self::DEFAULT_VOICEMAIL;
    }

    /** Aviso que escucha el cliente antes de conectar una llamada que se graba. */
    public function recordingNoticeText(): ?string
    {
        if (! $this->record_calls || ! $this->recording_notice) {
            return null;
        }

        return filled($this->recording_notice_text) ? $this->recording_notice_text : self::DEFAULT_RECORDING_NOTICE;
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
