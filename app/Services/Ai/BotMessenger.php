<?php

namespace App\Services\Ai;

use App\Events\ConversationUpdated;
use App\Events\MessageSent;
use App\Models\Conversation;
use App\Models\Message;
use App\Services\WhatsApp\OutboundMessageService;
use App\Support\MessagePresenter;

/**
 * Envía mensajes en nombre de la IA, de las automatizaciones o del sistema
 * por el mismo camino que usan los asesores (cola, reintentos y estados).
 */
class BotMessenger
{
    public function __construct(private OutboundMessageService $outbound) {}

    public function text(Conversation $conversation, string $text, string $origin = 'ai'): Message
    {
        return $this->send($conversation, ['type' => 'text', 'text' => $text, 'preview_url' => str_contains($text, 'http')], $origin);
    }

    /**
     * @param  string  $path  ruta en el disco "public"
     */
    public function file(Conversation $conversation, string $type, string $path, ?string $filename = null, ?string $caption = null, string $origin = 'ai'): Message
    {
        $disk = \Illuminate\Support\Facades\Storage::disk('public');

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
        [$message] = $this->outbound->queue($conversation, $data + ['origin' => $origin]);

        MessageSent::dispatch(MessagePresenter::toArray($message->load('attachments')));
        $this->broadcastConversation($conversation, $message);

        return $message;
    }

    public function broadcastConversation(Conversation $conversation, ?Message $last = null): void
    {
        $conversation->refresh();
        $contact = $conversation->contact;
        $label = $last ? MessagePresenter::senderLabel($last) : null;

        ConversationUpdated::dispatch([
            'id' => $conversation->id,
            'contact_name' => $contact->nombre_whatsapp ?? $contact->whatsapp_id,
            'whatsapp_id' => $contact->whatsapp_id,
            'estado' => $conversation->estado,
            'asignado_a' => $conversation->user?->nombre,
            'ultimo_agente' => $label,
            'ultimo_mensaje_agente_hace' => $last ? 'ahora' : null,
            'last_message' => $last ? $label.': '.($last->texto_cuerpo ?: 'Archivo') : null,
            'last_time' => now()->diffForHumans(),
            'unread_count' => $contact->contador_sin_leer,
            'ultimo_lector_id' => $conversation->ultimo_lector_id,
            'tags' => $contact->tags()->get()->map(fn ($t) => [
                'id' => $t->id,
                'nombre' => $t->nombre,
                'color_hex' => $t->color_hex,
            ]),
        ]);
    }
}
