<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AiSetting extends Model
{
    public const PROVIDERS = ['openai', 'anthropic'];

    public const DEFAULT_MODELS = [
        'openai' => 'gpt-4o-mini',
        'anthropic' => 'claude-haiku-5-5',
    ];

    /** Mensajes fijos que envía el sistema (editables en el panel). */
    public const DEFAULT_SYSTEM_MESSAGES = [
        'handoff' => 'Te comunico con un asesor 🙋 En breve te atenderá una persona de nuestro equipo.',
        'fallback' => 'Disculpa, tuve un inconveniente para responderte. Un asesor te atenderá en breve 🙏',
        'payment_received' => '¡Pago recibido! ✅ Confirmamos tu pago de S/ {monto} del pedido #{pedido}. Ya estamos preparando tu envío.',
        'payment_link' => 'Aquí tienes tu link de pago seguro por S/ {monto} (vence en {horas} h): {link}',
    ];

    protected $fillable = [
        'business_name',
        'bot_name',
        'bot_role',
        'tone',
        'is_global_active',
        'handoff_keywords',
        'read_audio_enabled',
        'read_images_enabled',
        'provider',
        'model',
        'api_key',
        'transcription_api_key',
        'temperature',
        'max_output_tokens',
        'history_messages',
        'debounce_seconds',
        'max_ai_replies',
        'price_input_per_million',
        'price_output_per_million',
        'system_messages',
        'active_prompt_version_id',
    ];

    protected $hidden = ['api_key', 'transcription_api_key'];

    protected $casts = [
        'is_global_active' => 'boolean',
        'handoff_keywords' => 'array',
        'read_audio_enabled' => 'boolean',
        'read_images_enabled' => 'boolean',
        'api_key' => 'encrypted',
        'transcription_api_key' => 'encrypted',
        'temperature' => 'float',
        'max_output_tokens' => 'integer',
        'history_messages' => 'integer',
        'debounce_seconds' => 'integer',
        'max_ai_replies' => 'integer',
        'price_input_per_million' => 'float',
        'price_output_per_million' => 'float',
        'system_messages' => 'array',
    ];

    public static function current(): self
    {
        $settings = static::firstOrCreate(['id' => 1]);

        // Recién creada: se recargan los valores por defecto de la base de datos.
        return $settings->wasRecentlyCreated ? $settings->fresh() : $settings;
    }

    public function activePrompt()
    {
        return $this->belongsTo(AiPromptVersion::class, 'active_prompt_version_id');
    }

    public function resolvedModel(): string
    {
        return $this->model ?: (self::DEFAULT_MODELS[$this->provider] ?? 'gpt-4o-mini');
    }

    /** Llave del proveedor; si no hay una guardada se usa la del .env. */
    public function resolvedApiKey(): ?string
    {
        if ($this->api_key) {
            return $this->api_key;
        }

        return $this->provider === 'anthropic'
            ? config('services.anthropic.api_key')
            : config('services.openai.api_key');
    }

    /** Llave de OpenAI para transcribir audios (Whisper). */
    public function resolvedTranscriptionKey(): ?string
    {
        return $this->transcription_api_key
            ?: ($this->provider === 'openai' && $this->api_key ? $this->api_key : null)
            ?: config('services.openai.api_key');
    }

    public function systemMessage(string $key): string
    {
        $custom = $this->system_messages[$key] ?? null;

        return filled($custom) ? $custom : (self::DEFAULT_SYSTEM_MESSAGES[$key] ?? '');
    }

    public function handoffKeywords(): array
    {
        return $this->handoff_keywords ?: ['asesor', 'humano', 'persona', 'reclamo', 'queja', 'denuncia', 'gerente'];
    }

    public function costFor(int $inputTokens, int $outputTokens): float
    {
        return round(
            $inputTokens / 1_000_000 * $this->price_input_per_million
            + $outputTokens / 1_000_000 * $this->price_output_per_million,
            6
        );
    }
}
