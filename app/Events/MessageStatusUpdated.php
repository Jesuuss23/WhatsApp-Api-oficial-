<?php

namespace App\Events;

use App\Models\Message;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * Cambio de estado de un mensaje saliente (pendiente, enviado, entregado, leído, fallido).
 */
class MessageStatusUpdated implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets;

    public array $data;

    public function __construct(Message $message)
    {
        $this->data = [
            'id' => $message->id,
            'client_id' => $message->client_id,
            'conversation_id' => $message->conversation_id,
            'status' => $message->estado,
            'error' => $message->error_message,
            'can_retry' => $message->estado === 'failed' && $message->outbound_payload !== null,
        ];
    }

    public function broadcastOn(): array
    {
        return [new PrivateChannel('conversation.'.$this->data['conversation_id'])];
    }

    public function broadcastAs(): string
    {
        return 'message.status';
    }

    public function broadcastWith(): array
    {
        return $this->data;
    }
}
