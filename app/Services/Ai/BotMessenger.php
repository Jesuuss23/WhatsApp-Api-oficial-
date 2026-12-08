<?php

namespace App\Services\Ai;

use App\Support\ConversationPresenter;
use App\Events\MessageSent;
use App\Models\Conversation;
use App\Models\Message;
use App\Services\WhatsApp\OutboundMessageService;
use App\Support\MessagePresenter;

/**
 * Envía mensajes en nombre de la IA, de las automatizaciones o del sistema
 * por el mismo camino que usan los asesores (cola, reintentos y estados).
 *
 * Las automatizaciones solo usan las líneas oficiales (API de WhatsApp): nunca
 * un número personal de Evolution. Si el chat es de un número personal, el
 * mensaje va al chat oficial del cliente.
 */
class BotMessenger
{
    public function __construct(private OutboundMessageService $outbound) {}

    public function text(Conversation $conversation, string $text, string $origin = 'ai'): Message
    {
        return $this->send($conversation, ['type' => 'text', 'text' => $text, 'preview_url' => str_contains($text, 'http')], $origin);
    }

    /**
     * @param  string  $path  ruta del archivo (disco local o la conexión donde se guardó)
     */
    public function file(Conversation $conversation, string $type, string $path, ?string $filename = null, ?string $caption = null, string $origin = 'ai'): Message
    {
        $disk = \App\Support\MediaStore::disk($path);

        return $this->send($conversation, [
            'type' => $type,
            'media_path' => $path,
            'mime_type' => $disk->exists($path) ? $disk->mimeType($path) : null,
            'size' => $disk->exists($path) ? $disk->size($path) : null,
            'filename' => $filename ?? basename($path),
            'caption' => $caption,
        ], $origin);
    }

    public function send(Conversation $conversation, array $data, string $origin = 'ai'): Message
    {
        $conversation = self::official($conversation);
        [$message] = $this->outbound->queue($conversation, $data + ['origin' => $origin]);

        MessageSent::dispatch(MessagePresenter::toArray($message->load('attachments')));
        $this->broadcastConversation($conversation, $message);

        return $message;
    }

    /**
     * Chat de la línea oficial del cliente. Un chat de un número personal no
     * recibe automatizaciones: se usa (o se abre) el chat oficial del mismo cliente.
     */
    public static function official(Conversation $conversation): Conversation
    {
        if (! $conversation->personal_account_id) {
            return $conversation;
        }
        $contact = $conversation->contact;
        if (! $contact || str_contains((string) $contact->whatsapp_id, '@')) {
            throw new \RuntimeException('Este cliente solo escribe por un número personal: las automatizaciones van solo por la línea oficial.');
        }

        return Conversation::openFor($contact->id)
            ?? Conversation::create(['contact_id' => $contact->id, 'estado' => 'bot']);
    }

    public function broadcastConversation(Conversation $conversation, ?Message $last = null): void
    {
        $conversation->refresh();
        ConversationPresenter::broadcast($conversation, $last);
    }
}
