<?php

namespace App\Events;

use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;
use Carbon\Carbon;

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
            new PrivateChannel('conversation.' . $this->message['conversation_id']),
        ];
    }

    public function broadcastAs(): string
    {
        return 'message.sent';
    }

    public function broadcastWith(): array
    {
        $data = $this->message;

        $createdAt = isset($data['created_at']) ? Carbon::parse($data['created_at']) : null;
        $fallbackAt = $createdAt ?? now();
        return [
            'id'              => $data['id'] ?? null,
            'conversation_id' => $data['conversation_id'] ?? null,
            'body'            => $data['texto_cuerpo'] ?? $data['body'] ?? '',
            'tipo'            => $data['tipo'] ?? 'text',
            'from'            => 'agent', 
            'time'            => $data['time'] ?? $fallbackAt->format('H:i'),
            'date'            => $data['date'] ?? $fallbackAt->format('Y-m-d'),
            'date_label'      => $data['date_label'] ?? $fallbackAt->format('d/m/Y'),
            'attachment'      => $data['attachment'] ?? null,
            'location'        => $data['location'] ?? null,
            'reply_to'        => $data['reply_to'] ?? null,
            'urls'            => $data['urls'] ?? [],
            'client_id'       => $data['client_id'] ?? null,
            'status'          => $data['status'] ?? $data['estado'] ?? 'sent',
            'error'           => $data['error'] ?? null,
            'can_retry'       => $data['can_retry'] ?? false,
            'sender'          => $data['sender'] ?? null,
        ];
    }
}