<?php

namespace App\Events;

use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;

class ConversationUpdated implements ShouldBroadcast
{
    use Dispatchable, InteractsWithSockets;

    public $conversation;

    /**
     * @param array $conversation Datos de la conversación para el frontend
     */
    public function __construct(array $conversation)
    {
        $this->conversation = $conversation;
    }

    public function broadcastOn(): array
    {
        return [
            new Channel('conversations'), 
            new PrivateChannel('conversation.' . $this->conversation['id']), 
        ];
    }

    public function broadcastAs(): string
    {
        return 'conversation.updated';
    }
}