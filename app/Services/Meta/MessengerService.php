<?php

namespace App\Services\Meta;

use App\Models\MetaPage;
use App\Services\WhatsApp\WhatsAppApiException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Envío por Messenger e Instagram con la API de Messenger de Meta. Los dos usan
 * el token de la página. Fuera de las 24 horas desde el último mensaje del
 * cliente no se puede escribir (y no existen plantillas como en WhatsApp).
 */
class MessengerService
{
    public function __construct(private MetaPage $page) {}

    public static function graphVersion(): string
    {
        return config('services.whatsapp.graph_version', 'v21.0');
    }

    /**
     * Arma el mensaje a partir del formato que guarda el panel (outbound_payload).
     *
     * @return array<string, mixed>|null null si el tipo no se puede enviar por estos canales.
     */
    public static function payloadFrom(array $data, ?string $mediaUrl = null): ?array
    {
        $type = $data['type'] ?? 'text';

        if ($type === 'text') {
            return ['text' => mb_substr((string) ($data['text'] ?? ''), 0, 2000)];
        }

        if ($type === 'interactive') {
            // Los botones de WhatsApp pasan a respuestas rápidas.
            $interactive = $data['interactive'] ?? [];
            $text = (string) ($interactive['body']['text'] ?? '');
            $buttons = collect($interactive['action']['buttons'] ?? [])->take(13)->map(fn ($b) => [
                'content_type' => 'text',
                'title' => mb_substr((string) ($b['reply']['title'] ?? ''), 0, 20),
                'payload' => mb_substr((string) ($b['reply']['id'] ?? $b['reply']['title'] ?? ''), 0, 1000),
            ])->filter(fn ($b) => $b['title'] !== '')->values()->all();

            return array_filter(['text' => $text ?: '…', 'quick_replies' => $buttons ?: null]);
        }

        $kind = match ($type) {
            'image', 'sticker' => 'image',
            'video' => 'video',
            'audio' => 'audio',
            'document' => 'file',
            default => null,
        };
        if (! $kind || ! $mediaUrl) {
            return null;
        }

        return ['attachment' => ['type' => $kind, 'payload' => ['url' => $mediaUrl, 'is_reusable' => false]]];
    }

    /** @return array{message_id?: string, recipient_id?: string} */
    public function send(string $recipientId, array $message): array
    {
        return $this->post([
            'recipient' => ['id' => $recipientId],
            'messaging_type' => 'RESPONSE',
            'message' => $message,
        ]);
    }

    /** Marca como visto (el cliente ve que leímos su mensaje). */
    public function markSeen(string $recipientId): void
    {
        try {
            $this->post(['recipient' => ['id' => $recipientId], 'sender_action' => 'mark_seen']);
        } catch (WhatsAppApiException) {
            // No es crítico: el mensaje se marca como leído en el panel igual.
        }
    }

    /** Nombre del cliente para mostrarlo en la bandeja (si Meta lo entrega). */
    public function profileName(string $userId, bool $instagram): ?string
    {
        try {
            $response = Http::timeout(10)->get($this->url($userId), [
                'fields' => $instagram ? 'name,username' : 'first_name,last_name',
                'access_token' => $this->page->access_token,
            ]);
        } catch (ConnectionException) {
            return null;
        }
        if (! $response->successful()) {
            return null;
        }
        $name = $instagram
            ? ($response->json('name') ?: ($response->json('username') ? '@'.$response->json('username') : null))
            : trim($response->json('first_name').' '.$response->json('last_name'));

        return $name ?: null;
    }

    /** Datos de la página y de su Instagram vinculado (para «Probar conexión»). */
    public function pageInfo(): array
    {
        try {
            $response = Http::timeout(15)->get($this->url($this->page->page_id), [
                'fields' => 'name,instagram_business_account{id,username}',
                'access_token' => $this->page->access_token,
            ]);
        } catch (ConnectionException $e) {
            throw WhatsAppApiException::connection($e);
        }
        if (! $response->successful()) {
            throw self::error($response);
        }

        return $response->json();
    }

    private function post(array $body): array
    {
        try {
            $response = Http::timeout(20)->withQueryParameters(['access_token' => $this->page->access_token])
                ->asJson()->post($this->url('me/messages'), $body);
        } catch (ConnectionException $e) {
            throw WhatsAppApiException::connection($e);
        }
        if (! $response->successful()) {
            throw self::error($response);
        }

        return $response->json() ?? [];
    }

    private function url(string $path): string
    {
        return 'https://graph.facebook.com/'.trim(self::graphVersion(), '/').'/'.$path;
    }

    public static function error(Response $response): WhatsAppApiException
    {
        $error = $response->json('error') ?? [];
        $code = isset($error['code']) ? (int) $error['code'] : null;
        $sub = isset($error['error_subcode']) ? (int) $error['error_subcode'] : null;
        $detail = (string) ($error['message'] ?? '');

        $message = match (true) {
            $sub === 2018278 || $sub === 2534022 => 'Pasaron más de 24 horas desde el último mensaje del cliente. Messenger e Instagram no permiten escribirle hasta que vuelva a escribir.',
            $code === 551 || $sub === 1545041 => 'Esta persona no está disponible en este momento (puede haber bloqueado la página).',
            $code === 190 => 'El token de la página venció o es inválido. Actualízalo en Facebook e Instagram.',
            in_array($code, [10, 200, 230], true) => 'La app no tiene permiso para escribir desde esta página. Revisa los permisos en Meta.',
            in_array($code, [4, 32, 613], true) => 'Se alcanzó el límite de envíos de Meta. Se reintentará en unos segundos.',
            default => 'Meta rechazó el mensaje'.($detail ? ': '.mb_substr($detail, 0, 200) : '.'),
        };
        $transient = $response->serverError() || in_array($code, [1, 2, 4, 32, 613], true);

        return new WhatsAppApiException($message, $code !== null ? (string) $code : null, $response->status(), $transient, mb_substr($detail, 0, 500) ?: null);
    }
}
