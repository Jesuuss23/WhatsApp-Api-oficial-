<?php

namespace App\Events;

use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class ConversationUpdated implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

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
        // Los chats de un número personal solo llegan a quienes lo tienen asignado.
        $list = ! empty($this->conversation['personal_line_id'])
            ? new PrivateChannel('conversations.personal.' . $this->conversation['personal_line_id'])
            : new PrivateChannel('conversations');

        return [
            $list,
            new PrivateChannel('conversation.' . $this->conversation['id']),
        ];
    }

    public function broadcastAs(): string
    {
        return 'conversation.updated';
    }
}