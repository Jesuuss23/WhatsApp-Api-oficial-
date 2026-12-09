<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Ajustes de los resúmenes diarios y de la auditoría interna. */
class AuditSetting extends Model
{
    use \App\Models\Concerns\SingleRow;

    protected $fillable = [
        'summaries_enabled', 'summary_model', 'assistant_model', 'assistant_name', 'chats_per_request', 'max_chars_per_chat',
        'period_summaries_enabled', 'last_run_at', 'last_run_date', 'last_error',
    ];

    protected $casts = [
        'summaries_enabled' => 'boolean',
        'period_summaries_enabled' => 'boolean',
        'chats_per_request' => 'integer',
        'max_chars_per_chat' => 'integer',
        'last_run_at' => 'datetime',
    ];

    public static function current(): self
    {
        return static::singleRow();
    }

    /** Nombre con el que se llama al asistente («Oye Jesy»). */
    public function assistantName(): string
    {
        return trim((string) $this->assistant_name) ?: 'Jesy';
    }

    /**
     * Ajustes de IA para resumir: los mismos de Ajustes de IA (proveedor y llave),
     * con el modelo económico elegido aquí y su precio de lista para contar el gasto.
     */
    public function aiSettings(): AiSetting
    {
        return self::withModel($this->summary_model);
    }

    /** Ajustes de IA para el asistente de auditoría (por defecto, el modelo principal). */
    public function assistantAiSettings(): AiSetting
    {
        return self::withModel($this->assistant_model);
    }

    private static function withModel(?string $model): AiSetting
    {
        $ai = AiSetting::current();
        if (! $model || $model === $ai->resolvedModel()) {
            return $ai;
        }

        $copy = $ai->replicate();
        $copy->forceFill([
            'model' => $model,
            'price_input_per_million' => 0,
            'price_output_per_million' => 0,
            'price_cache_read_per_million' => null,
            'price_cache_write_per_million' => null,
        ]);

        return $copy;
    }
}
