<?php

namespace App\Jobs;

use App\Enums\MessageStatus;
use App\Events\MessageStatusUpdated;
use App\Models\Message;
use App\Services\WhatsApp\MediaConverter;
use App\Services\WhatsApp\WhatsAppApiException;
use App\Services\Alerts\AlertService;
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
        $message = Message::with(['contact', 'attachments', 'conversation'])->find($this->messageId);

        if (! $message || $message->meta_message_id || $message->estado !== MessageStatus::Pending->value) {
            return;
        }

        // Chat de un número personal (Evolution): lo que escribe el equipo sale por ese número.
        if ($this->sendsByPersonal($message)) {
            $this->queuePersonal($message);

            return;
        }

        Message::withoutTouching(fn () => $message->increment('send_attempts'));

        try {
            if (! $message->contact->isWhatsApp() && ! $message->contact->isGroup()) {
                $metaId = $this->sendByMessenger($message, $converter);
                $this->markSent($message, $metaId, null);

                return;
            }

            // Por la línea del chat: el cliente ve la respuesta en el mismo número al que escribió.
            $whatsapp = WhatsAppService::forConversation($message->conversation);
            $data = $message->outbound_payload ?? [];
            $isGroup = $message->contact->isGroup();
            if ($isGroup) {
                $this->checkGroup($message, $data);
            }
            $result = ($data['type'] ?? null) === 'template'
                ? $whatsapp->sendTemplate(
                    $isGroup ? $message->contact->channelUserId() : $message->contact->whatsapp_id,
                    (string) ($data['template']['name'] ?? ''),
                    (string) ($data['template']['language'] ?? 'es'),
                    (array) ($data['template']['params'] ?? []),
                    $data['template']['header'] ?? null,
                    $isGroup ? 'group' : 'individual',
                )
                : $whatsapp->send($this->buildPayload($message, $converter));
        } catch (WhatsAppApiException $e) {
            if ($e->transient && $this->attempts() < $this->tries) {
                $this->release($this->backoff()[$this->attempts() - 1] ?? 60);

                return;
            }

            $this->markFailed($message, $e->metaCode, $e->getMessage());
            $this->alert($message, $e->metaCode, $e->getMessage());

            return;
        }

        $this->markSent($message, $result['messages'][0]['id'] ?? null, $whatsapp->config()->account?->id);
    }

    protected function markSent(Message $message, ?string $metaId, ?int $lineId): void
    {
        Message::withoutTouching(fn () => $message->update([
            'meta_message_id' => $metaId,
            'whatsapp_account_id' => $lineId,
            'estado' => MessageStatus::Sent->value,
            'sent_at' => now(),
            'error_code' => null,
            'error_message' => null,
        ]));

        MessageStatusUpdated::dispatch($message);
    }

    /**
     * Solo lo que escribe una persona sale por el número personal. Avisos
     * automáticos y plantillas siguen por la línea oficial.
     */
    protected function sendsByPersonal(Message $message): bool
    {
        return $message->conversation?->personal_account_id
            && $message->origin === 'agent'
            && ($message->outbound_payload['type'] ?? 'text') !== 'template';
    }

    /**
     * Pasa el mensaje a la cola del número personal, que lo envía con pausas
     * humanas. El estado vuelve al chat desde PersonalMessage::syncInbox().
     */
    protected function queuePersonal(Message $message): void
    {
        if (\App\Models\PersonalMessage::where('message_id', $message->id)->where('status', '!=', 'failed')->exists()) {
            return; // ya está en la cola del número
        }

        $account = \App\Models\PersonalAccount::find($message->conversation->personal_account_id);
        $data = $message->outbound_payload ?? [];
        $type = $data['type'] ?? 'text';

        $reason = match (true) {
            ! $account => 'El número personal de este chat ya no existe. Ciérralo o escríbele por la línea oficial.',
            ! $account->isConnected() => 'El número personal «'.$account->name.'» está desconectado. Vuelve a vincularlo en WhatsApp personal.',
            $type === 'interactive' => 'Los números personales no envían botones ni listas. Escribe el texto como mensaje normal.',
            $type !== 'text' && empty($data['media_path']) => 'Este archivo no se puede enviar por un número personal.',
            default => null,
        };
        if ($reason) {
            $this->markFailed($message, 'personal', $reason);

            return;
        }

        try {
            app(\App\Services\Evolution\PersonalSender::class)->queue($account, (string) $message->contact->whatsapp_id, [
                'type' => $type,
                'text' => $type === 'text' ? ($data['text'] ?? '') : ($data['caption'] ?? null),
                'media_path' => $data['media_path'] ?? null,
                'mime_type' => $data['mime_type'] ?? null,
                'filename' => $data['filename'] ?? null,
                'message_id' => $message->id,
            ], $message->user);
        } catch (\InvalidArgumentException $e) {
            $this->markFailed($message, 'personal', $e->getMessage());

            return;
        }

        Message::withoutTouching(fn () => $message->update(['personal_account_id' => $account->id]));
    }

    /** Messenger e Instagram: por la página del chat, sin plantillas. */
    protected function sendByMessenger(Message $message, MediaConverter $converter): ?string
    {
        $page = $message->conversation?->metaPage;
        if (! $page || ! $page->is_active) {
            throw new WhatsAppApiException('La página de Facebook de este chat no está conectada. Revísala en Facebook e Instagram.', 'config');
        }
        $data = $message->outbound_payload ?? [];
        if (($data['type'] ?? null) === 'template') {
            throw new WhatsAppApiException('Messenger e Instagram no usan plantillas. Solo puedes responder dentro de las 24 horas desde el último mensaje del cliente.', 'template');
        }

        $url = null;
        if (! in_array($data['type'] ?? 'text', ['text', 'interactive'], true)) {
            $wa = $this->buildPayload($message, $converter);
            $url = $wa[$wa['type']]['link'] ?? null;
        }
        $payload = \App\Services\Meta\MessengerService::payloadFrom($data, $url);
        if (! $payload) {
            throw new WhatsAppApiException('Este tipo de mensaje no se puede enviar por Messenger ni Instagram.', 'type');
        }
        $result = (new \App\Services\Meta\MessengerService($page))->send($message->contact->channelUserId(), $payload);

        return $result['message_id'] ?? null;
    }

    /** Grupos: deben seguir activos y no aceptan botones ni listas. */
    protected function checkGroup(Message $message, array $data): void
    {
        $group = $message->contact->group;
        if (! $group || $group->status === 'deleted') {
            throw new WhatsAppApiException('Este grupo ya no existe en WhatsApp.', 'group');
        }
        if ($group->status === 'suspended') {
            throw new WhatsAppApiException('WhatsApp suspendió este grupo: no se pueden enviar mensajes hasta que lo libere.', 'group');
        }
        if (($data['type'] ?? null) === 'interactive') {
            throw new WhatsAppApiException('Los grupos no admiten botones ni listas. Envía el texto como mensaje normal.', 'group');
        }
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
        $isGroup = $message->contact->isGroup();
        // En un grupo el destino es el id del grupo y recipient_type «group».
        $to = $isGroup ? $message->contact->channelUserId() : $message->contact->whatsapp_id;
        $extra = $isGroup ? ['recipient_type' => 'group'] : [];
        $type = $data['type'] ?? 'text';
        $replyTo = $data['reply_to_meta_id'] ?? null;

        if ($type === 'interactive') {
            return ['to' => $to, 'type' => 'interactive', 'interactive' => $data['interactive'] ?? []];
        }

        if ($type === 'text') {
            return $extra + WhatsAppService::textPayload($to, (string) ($data['text'] ?? ''), $replyTo, (bool) ($data['preview_url'] ?? false));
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

            // Meta descarga el archivo: enlace firmado por 1 hora si está en un bucket privado.
            $url = \App\Support\MediaStore::externalUrl($path, 60);
        }

        return $extra + WhatsAppService::mediaPayload($to, $type, $url, $data['caption'] ?? null, $data['filename'] ?? null, $replyTo);
    }

    /**
     * Avisa al equipo. Un token inválido (190) es crítico: deja de salir todo.
     */
    protected function alert(Message $message, ?string $code, string $reason): void
    {
        $alerts = app(AlertService::class);

        if (in_array($code, ['190', '10', '200'], true) && ($message->contact?->isWhatsApp() || $message->contact?->isGroup())) {
            $alerts->send('whatsapp_token_invalid', 'WhatsApp rechazó el token de acceso', $reason, [
                'url' => route('settings.whatsapp.edit', [], false),
                'throttle_key' => 'token',
                'throttle_minutes' => 30,
            ]);

            return;
        }

        $alerts->send('message_failed', 'Un mensaje no se pudo enviar', $reason, [
            'url' => route('chat.show', $message->conversation_id, false),
            'data' => ['message_id' => $message->id, 'conversation_id' => $message->conversation_id],
            'throttle_key' => 'conv-'.$message->conversation_id,
            'throttle_minutes' => 15,
        ]);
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
