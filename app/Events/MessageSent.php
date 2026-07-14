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
            'from'            => 'agent', 
            'time'            => $createdAt->format('H:i'),
            'date'            => $createdAt->format('Y-m-d'),
            'date_label'      => $createdAt->format('d/m/Y'),
            'attachment'      => $data['attachment'] ?? null,
            'location'        => $data['location'] ?? null,
        ];
    }
}