<?php

namespace App\Events;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * Aviso a todos los que están en la sala de una auditoría:
 * «answer» cuando el asistente responde (cada navegador la lee en voz alta)
 * y «closed» cuando el supervisor cierra la sesión.
 */
class AuditRoomUpdated implements ShouldBroadcast
{
    use Dispatchable, InteractsWithSockets;

    public function __construct(public int $auditId, public string $type, public array $payload = []) {}

    public function broadcastOn(): array
    {
        return [new PrivateChannel('audit.'.$this->auditId)];
    }

    public function broadcastAs(): string
    {
        return 'room.'.$this->type;
    }

    public function broadcastWith(): array
    {
        return $this->payload;
    }
}
