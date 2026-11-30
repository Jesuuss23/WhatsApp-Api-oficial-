<?php

namespace App\Events;

use App\Models\InternalMessage;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class InternalMessageSent implements ShouldBroadcast
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public $message;

    public function __construct(InternalMessage $message)
    {
        $this->message = $message->load('sender');
    }

    public function broadcastOn(): array
    {
        return [new PrivateChannel('internal-conversation.' . $this->message->internal_conversation_id)];
    }

    public function broadcastAs(): string
    {
        return 'message.sent';
    }

    public function broadcastWith(): array
    {
        $data = $this->message;
        return [
            'id'              => $data->id,
            'body'            => $data->body,
            'sender_id'       => $data->sender_id,
            'sender_name'     => $data->sender->name,
            'time'            => $data->created_at->format('H:i'),
            'attachment_url'  => $data->attachment_path ? asset('storage/' . $data->attachment_path) : null,
            'mime_type'       => $data->mime_type,
        ];
    }
}