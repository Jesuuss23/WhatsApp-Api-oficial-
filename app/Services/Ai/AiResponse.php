<?php

namespace App\Services\Ai;

/**
 * Respuesta normalizada de cualquier proveedor.
 */
class AiResponse
{
    /**
     * @param  array<int, array{id: string, name: string, arguments: array}>  $toolCalls
     */
    public function __construct(
        public readonly ?string $text,
        public readonly array $toolCalls = [],
        public readonly int $inputTokens = 0,
        public readonly int $outputTokens = 0,
    ) {}

    public function wantsTools(): bool
    {
        return $this->toolCalls !== [];
    }
}
