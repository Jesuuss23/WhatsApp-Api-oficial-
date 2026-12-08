<?php

namespace App\Jobs;

use App\Events\MessageReceived;
use App\Models\AiSetting;
use App\Models\Message;
use App\Services\TranscriptionService;
use App\Support\MediaStore;
use App\Support\MessagePresenter;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;

/**
 * Transcribe una nota de voz recibida y guarda el texto en el mensaje
 * (transcripcion). La IA lee ese texto en lugar del audio.
 */
class TranscribeMessageAudioJob implements ShouldQueue
{
    use Dispatchable, Queueable;

    public int $tries = 2;

    public array $backoff = [30];

    public function __construct(public int $messageId) {}

    public function handle(): void
    {
        $message = Message::with('attachments')->find($this->messageId);
        if ($message) {
            self::transcribe($message);
        }
    }

    /** Transcribe al momento (si está activo «la IA lee audios» y hay llave). Devuelve el texto. */
    public static function transcribe(Message $message): ?string
    {
        $attachment = $message->attachments->first();
        if ($message->tipo !== 'audio' || ! $attachment || filled($message->transcripcion)) {
            return $message->transcripcion;
        }
        $settings = AiSetting::current();
        $key = $settings->read_audio_enabled ? $settings->resolvedTranscriptionKey() : null;
        if (! $key) {
            return null;
        }

        $text = MediaStore::withLocalPath($attachment->ruta_archivo, fn (string $local) => (new TranscriptionService($key))->transcribe($local));
        if (blank($text)) {
            return null;
        }
        $message->update(['transcripcion' => trim($text)]);
        event(new MessageReceived(MessagePresenter::toArray($message->fresh()->load('attachments'))));

        return trim($text);
    }
}
