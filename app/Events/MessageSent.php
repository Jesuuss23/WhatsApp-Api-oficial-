<?php

namespace App\Events;

use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;

class MessageSent implements ShouldBroadcast
{
    use Dispatchable, InteractsWithSockets;

    public $afterCommit = true;
    public $message;

    public function __construct(array $message)
    {
        $this->message = $message;
    }

    public function broadcastOn(): array
    {
        return [
            new Channel('conversation.' . $this->message['conversation_id']),
        ];
    }

    public function broadcastAs(): string
    {
        return 'message.sent';
    }

    public function broadcastWith(): array
    {
        $data = $this->message;
        return [
            'id'              => $data['id'] ?? null,
            'conversation_id' => $data['conversation_id'] ?? null,
            'body'            => $data['texto_cuerpo'] ?? $data['body'] ?? '',
            'tipo'            => $data['tipo'] ?? 'text',
            'from'            => 'agent', // Siempre es el agente
            'time'            => isset($data['created_at']) 
                                    ? \Carbon\Carbon::parse($data['created_at'])->format('H:i') 
                                    : now()->format('H:i'),
            'attachment'      => $data['attachment'] ?? null,
            'location'        => $data['location'] ?? null,
        ];
    }
}