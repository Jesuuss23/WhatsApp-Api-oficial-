<?php

namespace App\Support;

use App\Models\Message;

/**
 * Forma única en que el chat recibe un mensaje (carga inicial, respuesta al
 * enviar y eventos en tiempo real).
 */
class MessagePresenter
{
    public static function toArray(Message $message): array
    {
        $message->loadMissing(['attachments', 'location', 'replyTo', 'quickReply.archivo', 'user']);

        $attachment = $message->attachments->first();

        if (! $attachment && $message->quickReply?->archivo) {
            $archivo = $message->quickReply->archivo;
            $attachment = (object) [
                'ruta_archivo' => $archivo->ruta_archivo,
                'mime_type' => $archivo->mime_type,
                'nombre_original' => $archivo->nombre_original,
            ];
        }

        $urls = [];
        if ($message->texto_cuerpo) {
            preg_match_all('#\bhttps?://[^\s()<>]+(?:\([\w\d]+\)|([^[:punct:]\s]|/))#', $message->texto_cuerpo, $matches);
            $urls = $matches[0] ?? [];
        }

        $createdAt = $message->created_at ?? now();

        return [
            'id' => $message->id,
            'client_id' => $message->client_id,
            'conversation_id' => $message->conversation_id,
            'body' => $message->texto_cuerpo,
            // Texto de la nota de voz (lo que lee la IA en lugar del audio).
            'transcripcion' => $message->transcripcion,
            'tipo' => $message->tipo,
            'from' => $message->direccion === 'incoming' ? 'contact' : 'agent',
            'sender' => $message->direccion === 'outgoing' ? self::senderLabel($message) : null,
            // En un grupo: quién de los participantes escribió.
            'author' => $message->direccion === 'incoming' && $message->sender_wa_id ? ($message->sender_name ?: '+'.$message->sender_wa_id) : null,
            'time' => $createdAt->format('H:i'),
            'date' => $createdAt->format('Y-m-d'),
            'date_label' => $createdAt->format('d/m/Y'),
            'status' => $message->estado,
            'error' => $message->error_message,
            'can_retry' => $message->estado === 'failed' && ! empty($message->outbound_payload) && ! $message->meta_message_id,
            'urls' => $urls,
            'attachment' => $attachment ? [
                'tipo_archivo' => $message->tipo,
                'ruta' => $attachment->ruta_archivo,
                'mime_type' => $attachment->mime_type,
                'url' => MediaStore::url($attachment->ruta_archivo),
                'filename' => $attachment->nombre_original ?: basename((string) $attachment->ruta_archivo),
            ] : null,
            'location' => $message->location ? [
                'latitud' => $message->location->latitud,
                'longitud' => $message->location->longitud,
                'nombre_lugar' => $message->location->nombre_lugar,
                'direccion_lugar' => $message->location->direccion_lugar,
            ] : null,
            'referral_data' => $message->referral_data,
            'reply_to' => $message->replyTo ? [
                'id' => $message->replyTo->id,
                'body' => $message->replyTo->texto_cuerpo ?? 'Archivo',
                'from' => $message->replyTo->direccion === 'incoming' ? 'contact' : 'agent',
            ] : null,
        ];
    }

    public static function senderLabel(Message $message): ?string
    {
        if ($message->user_id) {
            return $message->user?->nombre;
        }

        // Lo escrito desde el celular del número personal no es de la IA.
        if ($message->origin === 'phone') {
            return $message->personalAccount?->name ? 'Celular · '.$message->personalAccount->name : 'Celular';
        }

        return match ($message->origin) {
            'ai' => 'IA',
            'automation' => 'Automatización',
            'system' => 'Sistema',
            'notice' => 'Aviso automático',
            'campaign' => 'Campaña',
            default => $message->personal_account_id ? 'Celular' : 'IA',
        };
    }
}
