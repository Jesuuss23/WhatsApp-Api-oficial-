<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AiSetting extends Model
{
    use \App\Models\Concerns\SingleRow;

    public const PROVIDERS = ['openai', 'anthropic', 'gemini'];

    public const DEFAULT_MODELS = [
        'openai' => 'gpt-4o-mini',
        'anthropic' => 'claude-sonnet-5-5',
        'gemini' => 'gemini-3.5-flash',
    ];

    /**
     * Precios de lista en US$ por millón de tokens: [entrada, salida, lectura de caché].
     * Escribir en la caché cuesta 1.25 veces la entrada. Se usan si el panel no fija otro precio.
     */
    public const MODEL_PRICES = [
        'claude-sonnet-5-5' => [2.0, 10.0, 0.10],
        'claude-opus-5-5' => [4.0, 20.0, 0.20],
        'claude-haiku-5-5' => [0.10, 0.50, 0.01],
        'gpt-4o-mini' => [0.15, 0.60, 0.075],
        'gpt-4o' => [2.50, 10.0, 1.25],
        'gemini-3.5-flash' => [1.50, 9.0, 0.15],
        'gemini-3.1-flash-lite' => [0.25, 1.50, 0.025],
        'gemini-3.1-pro-preview' => [2.0, 12.0, 0.20],
    ];

    /** Modelos sugeridos en el panel por proveedor. */
    public const MODEL_OPTIONS = [
        'anthropic' => [
            ['value' => 'claude-sonnet-5-5', 'label' => 'Claude Sonnet 5.5 (recomendado)'],
            ['value' => 'claude-opus-5-5', 'label' => 'Claude Opus 5.5 (más capaz, el doble de caro)'],
            ['value' => 'claude-haiku-5-5', 'label' => 'Claude Haiku 5.5 (muy barato, menos preciso)'],
        ],
        'openai' => [
            ['value' => 'gpt-4o-mini', 'label' => 'GPT-4o mini'],
            ['value' => 'gpt-4o', 'label' => 'GPT-4o'],
        ],
        'gemini' => [
            ['value' => 'gemini-3.5-flash', 'label' => 'Gemini 3.5 Flash (recomendado)'],
            ['value' => 'gemini-3.1-flash-lite', 'label' => 'Gemini 3.1 Flash-Lite (muy barato, menos preciso)'],
            ['value' => 'gemini-3.1-pro-preview', 'label' => 'Gemini 3.1 Pro (más capaz, en vista previa)'],
        ],
    ];

    public const EFFORTS = ['low' => 'Bajo (rápido y barato)', 'medium' => 'Medio', 'high' => 'Alto (piensa más, cuesta más)'];

    public const BUDGET_ACTIONS = ['alert' => 'Solo avisar', 'pause' => 'Avisar y pasar los chats a asesores'];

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
        'ai_effort',
        'history_messages',
        'debounce_seconds',
        'max_ai_replies',
        'price_input_per_million',
        'price_output_per_million',
        'price_cache_read_per_million',
        'price_cache_write_per_million',
        'monthly_budget',
        'budget_alert_percent',
        'budget_action',
        'budget_alerts',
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
        'price_cache_read_per_million' => 'float',
        'price_cache_write_per_million' => 'float',
        'monthly_budget' => 'float',
        'budget_alert_percent' => 'integer',
        'budget_alerts' => 'array',
        'system_messages' => 'array',
    ];

    public static function current(): self
    {
        return static::singleRow();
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

        return self::envApiKey((string) $this->provider);
    }

    /** Llave de respaldo del .env para un proveedor. */
    public static function envApiKey(string $provider): ?string
    {
        return config('services.'.(in_array($provider, self::PROVIDERS, true) ? $provider : 'openai').'.api_key');
    }

    /**
     * Llaves para transcribir audios, en el orden en que se intentan:
     * Groq (si la llave de audios empieza con gsk_), OpenAI Whisper y Gemini.
     * La llave de audios del panel se reconoce por su prefijo; las demás
     * salen de la llave del motor (si es de ese proveedor) o del .env.
     *
     * @return array<string, string> proveedor => llave
     */
    public function transcriptionKeys(): array
    {
        $own = (string) $this->transcription_api_key;
        $ownProvider = self::transcriptionProviderFor($own);
        $engine = fn (string $provider) => $this->provider === $provider && $this->api_key ? $this->api_key : null;

        return array_filter([
            'groq' => ($ownProvider === 'groq' ? $own : null) ?: config('services.groq.api_key'),
            'openai' => ($ownProvider === 'openai' ? $own : null) ?: $engine('openai') ?: config('services.openai.api_key'),
            'gemini' => ($ownProvider === 'gemini' ? $own : null) ?: $engine('gemini') ?: config('services.gemini.api_key'),
        ], fn ($key) => filled($key));
    }

    /** groq (gsk_…), gemini (AIza…) u openai (sk-… y cualquier otra). */
    public static function transcriptionProviderFor(?string $key): ?string
    {
        return match (true) {
            blank($key) => null,
            str_starts_with($key, 'gsk_') => 'groq',
            str_starts_with($key, 'AIza') => 'gemini',
            default => 'openai',
        };
    }

    /** Se puede transcribir si hay al menos una llave de OpenAI, Groq o Gemini. */
    public function canTranscribe(): bool
    {
        return $this->transcriptionKeys() !== [];
    }

    /** Primera llave con la que se intentará transcribir (null si no hay ninguna). */
    public function resolvedTranscriptionKey(): ?string
    {
        return array_values($this->transcriptionKeys())[0] ?? null;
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

    /**
     * Precios efectivos (US$ por millón): los del panel si se fijaron; si no, los de lista del modelo.
     *
     * @return array{input: float, output: float, cache_read: float, cache_write: float}
     */
    public function prices(): array
    {
        $list = self::MODEL_PRICES[$this->resolvedModel()] ?? null;
        $custom = $this->price_input_per_million > 0 || $this->price_output_per_million > 0;
        $input = $custom ? (float) $this->price_input_per_million : (float) ($list[0] ?? 0);
        $output = $custom ? (float) $this->price_output_per_million : (float) ($list[1] ?? 0);

        return array_map(fn ($v) => round($v, 6), [
            'input' => $input,
            'output' => $output,
            'cache_read' => $this->price_cache_read_per_million !== null
                ? (float) $this->price_cache_read_per_million
                : ($custom || ! $list ? $input * 0.1 : (float) $list[2]),
            'cache_write' => $this->price_cache_write_per_million !== null
                ? (float) $this->price_cache_write_per_million
                : $input * 1.25,
        ]);
    }

    public function costFor(int $inputTokens, int $outputTokens, int $cacheReadTokens = 0, int $cacheWriteTokens = 0): float
    {
        $p = $this->prices();

        return round(
            ($inputTokens * $p['input']
            + $outputTokens * $p['output']
            + $cacheReadTokens * $p['cache_read']
            + $cacheWriteTokens * $p['cache_write']) / 1_000_000,
            6
        );
    }
}
