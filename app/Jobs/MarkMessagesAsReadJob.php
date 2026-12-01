<?php

namespace App\Jobs;

use App\Models\Conversation;
use App\Models\Message;
use App\Services\WhatsAppService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Avisa a WhatsApp que el equipo leyó los mensajes del cliente (doble check azul
 * en su teléfono). Basta con marcar el último: Meta marca también los anteriores.
 */
class MarkMessagesAsReadJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 2;

    public function __construct(public int $conversationId) {}

    public function handle(): void
    {
        $conversation = Conversation::find($this->conversationId);
        if (! $conversation) {
            return;
        }

        $unread = $conversation->messages()
            ->where('direccion', 'incoming')
            ->where('estado', '!=', 'read');

        $latest = (clone $unread)->whereNotNull('meta_message_id')->latest('id')->first();

        if (! $latest) {
            return;
        }

        $contact = $conversation->contact;
        if ($contact && ! $contact->isWhatsApp()) {
            if ($conversation->metaPage?->is_active) {
                (new \App\Services\Meta\MessengerService($conversation->metaPage))->markSeen($contact->channelUserId());
            }
        } else {
            $line = $latest->whatsapp_account_id ? \App\Models\WhatsAppAccount::find($latest->whatsapp_account_id) : null;
        $whatsapp = $line ? new WhatsAppService(\App\Services\WhatsApp\WhatsAppConfig::forAccount($line)) : WhatsAppService::forConversation($conversation);
        $whatsapp->markAsRead($latest->meta_message_id);
        }

        Message::withoutTouching(fn () => (clone $unread)
            ->where('id', '<=', $latest->id)
            ->update(['estado' => 'read', 'read_at' => now()]));
    }
}
