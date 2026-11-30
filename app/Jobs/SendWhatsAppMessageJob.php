<?php

namespace App\Jobs;

use App\Enums\MessageStatus;
use App\Events\MessageStatusUpdated;
use App\Models\Message;
use App\Services\WhatsApp\MediaConverter;
use App\Services\WhatsApp\WhatsAppApiException;
use App\Services\WhatsAppService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Envía a Meta un mensaje saliente que ya está guardado como "pendiente".
 *
 * - Es idempotente: si el mensaje ya tiene ID de Meta no se vuelve a enviar.
 * - Errores temporales (red, límites, caídas de Meta) se reintentan solos.
 * - Errores definitivos dejan el mensaje en "fallido" con el motivo en español.
 */
class SendWhatsAppMessageJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 4;

    public int $timeout = 120;

    public function __construct(public int $messageId) {}

    public function backoff(): array
    {
        return [5, 20, 60];
    }

    public function handle(MediaConverter $converter): void
    {
        $message = Message::with(['contact', 'attachments'])->find($this->messageId);

        if (! $message || $message->meta_message_id || $message->estado !== MessageStatus::Pending->value) {
            return;
        }

        Message::withoutTouching(fn () => $message->increment('send_attempts'));

        try {
            $result = (new WhatsAppService)->send($this->buildPayload($message, $converter));
        } catch (WhatsAppApiException $e) {
            if ($e->transient && $this->attempts() < $this->tries) {
                $this->release($this->backoff()[$this->attempts() - 1] ?? 60);

                return;
            }

            $this->markFailed($message, $e->metaCode, $e->getMessage());

            return;
        }

        Message::withoutTouching(fn () => $message->update([
            'meta_message_id' => $result['messages'][0]['id'] ?? null,
            'estado' => MessageStatus::Sent->value,
            'sent_at' => now(),
            'error_code' => null,
            'error_message' => null,
        ]));

        MessageStatusUpdated::dispatch($message);
    }

    public function failed(?Throwable $e): void
    {
        $message = Message::find($this->messageId);

        if ($message && $message->estado === MessageStatus::Pending->value) {
            $this->markFailed($message, null, 'No se pudo enviar el mensaje. Intenta de nuevo.');
        }

        Log::error("Envío de mensaje #{$this->messageId} falló: ".$e?->getMessage());
    }

    protected function buildPayload(Message $message, MediaConverter $converter): array
    {
        $data = $message->outbound_payload ?? [];
        $to = $message->contact->whatsapp_id;
        $type = $data['type'] ?? 'text';
        $replyTo = $data['reply_to_meta_id'] ?? null;

        if ($type === 'text') {
            return WhatsAppService::textPayload($to, (string) ($data['text'] ?? ''), $replyTo, (bool) ($data['preview_url'] ?? false));
        }

        $url = $data['media_url'] ?? null;

        if (! empty($data['media_path'])) {
            [$path, $mime] = $converter->prepare($type, $data['media_path'], $data['mime_type'] ?? null);

            if ($path !== $data['media_path']) {
                $data['media_path'] = $path;
                $data['mime_type'] = $mime;
                Message::withoutTouching(fn () => $message->update(['outbound_payload' => $data]));
                $message->attachments()->update(['ruta_archivo' => $path, 'mime_type' => $mime]);
            }

            $url = asset('storage/'.$path);
        }

        return WhatsAppService::mediaPayload($to, $type, $url, $data['caption'] ?? null, $data['filename'] ?? null, $replyTo);
    }

    protected function markFailed(Message $message, ?string $code, string $reason): void
    {
        Message::withoutTouching(fn () => $message->update([
            'estado' => MessageStatus::Failed->value,
            'error_code' => $code,
            'error_message' => mb_substr($reason, 0, 500),
            'failed_at' => now(),
        ]));

        MessageStatusUpdated::dispatch($message);
    }
}
