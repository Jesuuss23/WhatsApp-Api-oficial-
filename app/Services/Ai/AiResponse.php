<?php

namespace App\Services\Ai;

/**
 * Respuesta normalizada de cualquier proveedor.
 */
class AiResponse
{
    /**
     * @param  array<int, array{id: string, name: string, arguments: array}>  $toolCalls
     * @param  array|null  $raw  contenido original del asistente (Anthropic: bloques con el razonamiento
     *                           firmado) para devolverlo sin cambios en la siguiente vuelta del mismo turno
     */
    public function __construct(
        public readonly ?string $text,
        public readonly array $toolCalls = [],
        public readonly int $inputTokens = 0,
        public readonly int $outputTokens = 0,
        public readonly int $cacheReadTokens = 0,
        public readonly int $cacheWriteTokens = 0,
        public readonly ?array $raw = null,
        public readonly ?string $stopReason = null,
    ) {}

    public function wantsTools(): bool
    {
        return $this->toolCalls !== [];
    }
}
