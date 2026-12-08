<?php

namespace App\Services\Ai;

use App\Models\AiSetting;
use App\Models\Conversation;
use App\Models\Message;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;

/**
 * Convierte la conversación guardada en el historial que ve la IA.
 */
class ConversationTranscript
{
    private const MAX_IMAGE_BYTES = 5 * 1024 * 1024;

    /**
     * @param  Collection<int, Message>  $batch  mensajes nuevos del cliente que se van a responder
     * @return array{messages: array, image: ?string, text: ?string, referral: ?array}
     */
    public function build(Conversation $conversation, AiSetting $settings, Collection $batch): array
    {
        $batchIds = $batch->pluck('id')->all();
        $lastId = max($batchIds ?: [0]);

        $history = Message::with(['attachments', 'location'])
            ->where('conversation_id', $conversation->id)
            ->where('id', '<=', $lastId)
            ->where(fn ($q) => $q->where('direccion', 'incoming')->orWhere('estado', '!=', 'failed'))
            ->orderByDesc('id')
            ->take(max(4, $settings->history_messages))
            ->get()
            ->reverse()
            ->values();

        $messages = [];
        $latestImage = null;

        foreach ($history as $message) {
            $isBatch = in_array($message->id, $batchIds, true);
            $entry = [
                'role' => $message->direccion === 'incoming' ? 'user' : 'assistant',
                'content' => self::describe($message),
            ];

            if ($isBatch && $message->direccion === 'incoming' && $message->tipo === 'image') {
                $path = $message->attachments->first()?->ruta_archivo;
                if ($path) {
                    $latestImage = $path;
                    if ($settings->read_images_enabled && ($image = self::imagePayload($path))) {
                        $entry['images'] = [$image];
                    }
                }
            }

            $messages[] = $entry;
        }

        $texts = $batch->map(fn ($m) => $m->tipo === 'audio' ? ($m->transcripcion ?: $m->texto_cuerpo) : $m->texto_cuerpo)->filter()->implode("\n");

        $referral = $batch->first(fn ($m) => ! empty($m->referral_data))?->referral_data
            ?? $history->first(fn ($m) => ! empty($m->referral_data))?->referral_data;

        return [
            'messages' => $messages,
            'image' => $latestImage,
            'text' => $texts ?: null,
            'referral' => $referral,
        ];
    }

    public static function describe(Message $message): string
    {
        $text = trim((string) $message->texto_cuerpo);
        $incoming = $message->direccion === 'incoming';

        return match ($message->tipo) {
            'text', 'button', 'interactive' => $text,
            'image' => ($incoming ? '[El cliente envió una imagen]' : '[Se envió una imagen]').($text ? " {$text}" : ''),
            // La IA lee la transcripción, nunca el archivo de audio.
            'audio' => $incoming
                ? (($said = trim((string) ($message->transcripcion ?: $text))) !== '' ? "[Nota de voz transcrita] {$said}" : '[Nota de voz sin transcribir]')
                : '[Se envió un audio]',
            'video' => ($incoming ? '[El cliente envió un video]' : '[Se envió un video]').($text ? " {$text}" : ''),
            'document' => ($incoming ? '[El cliente envió un documento]' : '[Se envió un documento]').' '.($message->attachments->first()?->nombre_original ?? $text),
            'sticker' => '[Sticker]',
            'location' => '[Ubicación] '.trim(($message->location?->nombre_lugar ?? '').' '.($message->location?->direccion_lugar ?? '')),
            'template' => '[Plantilla] '.$text,
            default => $text ?: "[{$message->tipo}]",
        };
    }

    private static function imagePayload(string $path): ?array
    {
        $disk = \App\Support\MediaStore::disk($path);
        if (! $disk->exists($path) || $disk->size($path) > self::MAX_IMAGE_BYTES) {
            return null;
        }

        $mime = $disk->mimeType($path) ?: 'image/jpeg';
        if (! in_array($mime, ['image/jpeg', 'image/png', 'image/webp', 'image/gif'], true)) {
            return null;
        }

        return ['mime' => $mime, 'data' => base64_encode($disk->get($path))];
    }
}
