<?php

namespace App\Services\Ai;

use App\Models\Conversation;

/**
 * Estado de un turno de la IA: a quién responde, qué imagen recibió y qué
 * acciones dejó pendientes de enviar después del texto.
 */
class TurnContext
{
    /** @var array<int, array{type: string, path?: string, text?: string, filename?: ?string, label: string}> */
    public array $outbound = [];

    /** Descripción de cada acción con efecto (pedido, alerta, derivación). */
    public array $events = [];

    public bool $handedOff = false;

    public ?int $orderId = null;

    /** Consultas a fuentes de información en este turno. */
    public int $infoCalls = 0;

    public function __construct(
        public readonly ?Conversation $conversation,
        public readonly bool $simulation = false,
        public readonly ?string $contactName = null,
        public readonly ?string $contactPhone = null,
        public readonly ?string $latestImagePath = null,
        public readonly ?string $latestCustomerText = null,
        public readonly ?array $referral = null,
    ) {}

    public function queueFile(string $type, string $path, ?string $filename, string $label): void
    {
        $this->outbound[] = compact('type', 'path', 'filename', 'label');
    }

    public function queueText(string $text, string $label): void
    {
        $this->outbound[] = ['type' => 'text', 'text' => $text, 'label' => $label];
    }

    public function event(string $description): void
    {
        $this->events[] = $description;
    }
}
