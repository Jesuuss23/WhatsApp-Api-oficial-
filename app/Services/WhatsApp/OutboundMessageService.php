<?php

namespace App\Services\WhatsApp;

use App\Enums\MessageStatus;
use App\Jobs\SendWhatsAppMessageJob;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\MessageAttachment;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Punto único para registrar un mensaje saliente y mandarlo a la cola.
 *
 * El mensaje se guarda al instante como "pendiente" (la pantalla responde en
 * milisegundos) y el envío real lo hace SendWhatsAppMessageJob. Con el mismo
 * client_id nunca se crea un segundo mensaje.
 */
class OutboundMessageService
{
    /**
     * @param  array{type: string, text?: ?string, caption?: ?string, media_path?: ?string, media_url?: ?string, mime_type?: ?string, filename?: ?string, size?: ?int, reply_to_message_id?: ?int, origin?: string}  $data
     * @return array{0: Message, 1: bool} [mensaje, si se creó ahora]
     */
    public function queue(Conversation $conversation, array $data, ?User $user = null, ?string $clientId = null): array
    {
        if ($clientId && ($existing = Message::where('client_id', $clientId)->first())) {
            return [$existing, false];
        }

        $replyTo = ! empty($data['reply_to_message_id'])
            ? Message::where('conversation_id', $conversation->id)->find($data['reply_to_message_id'])
            : null;

        $type = $data['type'];
        // Plantillas y mensajes interactivos guardan su texto visible en 'text'.
        $hasText = in_array($type, ['text', 'template', 'interactive'], true);
        $body = $hasText ? ($data['text'] ?? '') : ($data['caption'] ?? null);

        try {
            $message = DB::transaction(function () use ($conversation, $data, $user, $clientId, $replyTo, $type, $body, $hasText) {
                $message = Message::create([
                    'conversation_id' => $conversation->id,
                    'contact_id' => $conversation->contact_id,
                    'user_id' => $user?->id,
                    'client_id' => $clientId,
                    'direccion' => 'outgoing',
                    'origin' => $data['origin'] ?? ($user ? 'agent' : 'system'),
                    'tipo' => $type,
                    'estado' => MessageStatus::Pending->value,
                    'texto_cuerpo' => $body,
                    'reply_to_message_id' => $replyTo?->id,
                    'quick_reply_id' => $data['quick_reply_id'] ?? null,
                    'outbound_payload' => array_filter([
                        'type' => $type,
                        'text' => $hasText ? $body : null,
                        'caption' => ! $hasText ? $body : null,
                        'template' => $data['template'] ?? null,
                        'interactive' => $data['interactive'] ?? null,
                        'media_path' => $data['media_path'] ?? null,
                        'media_url' => $data['media_url'] ?? null,
                        'mime_type' => $data['mime_type'] ?? null,
                        'filename' => $data['filename'] ?? null,
                        'reply_to_meta_id' => $replyTo?->meta_message_id,
                        'preview_url' => ! empty($data['preview_url']) ? true : null,
                    ], fn ($v) => $v !== null && $v !== ''),
                ]);

                if (! empty($data['media_path'])) {
                    MessageAttachment::create([
                        'message_id' => $message->id,
                        'ruta_archivo' => $data['media_path'],
                        'nombre_original' => $data['filename'] ?? basename($data['media_path']),
                        'mime_type' => $data['mime_type'] ?? null,
                        'tamano_bytes' => $data['size'] ?? null,
                    ]);
                }

                return $message;
            });
        } catch (UniqueConstraintViolationException) {
            // Doble envío simultáneo con el mismo client_id: se devuelve el primero.
            return [Message::where('client_id', $clientId)->firstOrFail(), false];
        }

        SendWhatsAppMessageJob::dispatch($message->id)->afterCommit();

        return [$message, true];
    }

    /**
     * Vuelve a poner en cola un mensaje fallido.
     */
    public function retry(Message $message): bool
    {
        if ($message->estado !== MessageStatus::Failed->value || empty($message->outbound_payload) || $message->meta_message_id) {
            return false;
        }

        Message::withoutTouching(fn () => $message->update([
            'estado' => MessageStatus::Pending->value,
            'error_code' => null,
            'error_message' => null,
            'failed_at' => null,
        ]));

        SendWhatsAppMessageJob::dispatch($message->id);

        return true;
    }
}
