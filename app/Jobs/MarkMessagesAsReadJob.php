<?php

namespace App\Jobs;

use App\Models\Conversation;
use App\Services\WhatsAppService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class MarkMessagesAsReadJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public $tries = 1;

    public function __construct(public int $conversationId)
    {
    }

    public function handle(): void
    {
        $conversation = Conversation::find($this->conversationId);
        if (!$conversation) {
            return;
        }

        $unreadIncoming = $conversation->messages()
            ->where('direccion', 'incoming')
            ->where('estado', '!=', 'read')
            ->whereNotNull('meta_message_id')
            ->get();

        if ($unreadIncoming->isEmpty()) {
            return;
        }

        $whatsappService = new WhatsAppService();

        foreach ($unreadIncoming as $msg) {
            try {
                $whatsappService->markAsRead($msg->meta_message_id);
                $msg->update(['estado' => 'read']);
            } catch (\Exception $e) {
                Log::warning('Error marcando mensaje individual como leído en WhatsApp', [
                    'message_id' => $msg->id,
                    'error'      => $e->getMessage(),
                ]);
            }
        }
    }
}