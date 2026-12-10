<?php

namespace App\Services;

use App\Services\WhatsApp\WhatsAppApiException;
use App\Services\WhatsApp\WhatsAppConfig;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Cliente de la WhatsApp Cloud API. Usa las credenciales configuradas en el
 * panel (o el .env como respaldo) y lanza WhatsAppApiException con un mensaje
 * claro cuando Meta rechaza algo.
 */
class WhatsAppService
{
    protected WhatsAppConfig $config;

    public function __construct(?WhatsAppConfig $config = null)
    {
        $this->config = $config ?? WhatsAppConfig::resolve();
    }

    /** Cliente que envía por la línea del chat. */
    public static function forConversation(?\App\Models\Conversation $conversation): self
    {
        return new self(WhatsAppConfig::forConversation($conversation));
    }

    public function config(): WhatsAppConfig
    {
        return $this->config;
    }

    /**
     * Envía un mensaje ya armado (el cuerpo que espera /messages, sin messaging_product).
     */
    public function send(array $message): array
    {
        return $this->post($this->config->phoneNumberId.'/messages', [
            'messaging_product' => 'whatsapp',
            'recipient_type' => 'individual',
            ...$message,
        ]);
    }

    public function sendText(string $toPhoneNumber, string $body, ?string $replyToMessageId = null, bool $previewUrl = false): array
    {
        return $this->send(self::textPayload($toPhoneNumber, $body, $replyToMessageId, $previewUrl));
    }

    public function sendImage(string $toPhoneNumber, string $imageUrl, ?string $caption = null): array
    {
        return $this->send(self::mediaPayload($toPhoneNumber, 'image', $imageUrl, $caption));
    }

    public function sendVideo(string $toPhoneNumber, string $videoUrl, ?string $caption = null): array
    {
        return $this->send(self::mediaPayload($toPhoneNumber, 'video', $videoUrl, $caption));
    }

    public function sendDocument(string $toPhoneNumber, string $documentUrl, ?string $filename = null, ?string $caption = null): array
    {
        return $this->send(self::mediaPayload($toPhoneNumber, 'document', $documentUrl, $caption, $filename));
    }

    public function sendSticker(string $toPhoneNumber, string $stickerUrl): array
    {
        return $this->send(self::mediaPayload($toPhoneNumber, 'sticker', $stickerUrl));
    }

    public function sendAudio(string $toPhoneNumber, string $audioUrl): array
    {
        return $this->send(self::mediaPayload($toPhoneNumber, 'audio', $audioUrl));
    }

    public static function textPayload(string $to, string $body, ?string $replyToMetaId = null, bool $previewUrl = false): array
    {
        $payload = [
            'to' => $to,
            'type' => 'text',
            'text' => ['preview_url' => $previewUrl, 'body' => $body],
        ];

        if ($replyToMetaId) {
            $payload['context'] = ['message_id' => $replyToMetaId];
        }

        return $payload;
    }

    public static function mediaPayload(string $to, string $type, string $url, ?string $caption = null, ?string $filename = null, ?string $replyToMetaId = null): array
    {
        $media = ['link' => $url];

        if ($caption && ! in_array($type, ['sticker', 'audio'], true)) {
            $media['caption'] = $caption;
        }

        if ($filename && $type === 'document') {
            $media['filename'] = $filename;
        }

        $payload = ['to' => $to, 'type' => $type, $type => $media];

        if ($replyToMetaId) {
            $payload['context'] = ['message_id' => $replyToMetaId];
        }

        return $payload;
    }

    /**
     * Marca un mensaje entrante como leído: el cliente ve el doble check azul.
     * Meta marca también como leídos todos los mensajes anteriores.
     */
    public function markAsRead(string $messageId): void
    {
        try {
            $this->post($this->config->phoneNumberId.'/messages', [
                'messaging_product' => 'whatsapp',
                'status' => 'read',
                'message_id' => $messageId,
            ], timeout: 10);
        } catch (WhatsAppApiException $e) {
            Log::warning('No se pudo marcar como leído en WhatsApp', [
                'message_id' => $messageId,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Datos públicos del número (sirve para "Probar conexión").
     */
    public function phoneNumberInfo(): array
    {
        return $this->get($this->config->phoneNumberId, [
            'fields' => 'display_phone_number,verified_name,quality_rating,messaging_limit_tier,code_verification_status,status,platform_type',
        ]);
    }

    /**
     * Apps suscritas a los avisos (webhooks) de la cuenta de WhatsApp Business.
     * Si la app no está aquí, Meta no manda los mensajes que llegan a sus números.
     *
     * @return list<array{id?: string, name?: string}>
     */
    public function subscribedApps(): array
    {
        return collect($this->get($this->config->businessAccountId.'/subscribed_apps')['data'] ?? [])
            ->map(fn ($a) => ['id' => (string) ($a['whatsapp_business_api_data']['id'] ?? $a['id'] ?? ''), 'name' => $a['whatsapp_business_api_data']['name'] ?? $a['name'] ?? null])
            ->values()->all();
    }

    /** Suscribe la app del token a los avisos de la cuenta de WhatsApp Business. */
    public function subscribeApp(): bool
    {
        return (bool) ($this->post($this->config->businessAccountId.'/subscribed_apps', [])['success'] ?? false);
    }

    /** @return list<string> ids de los números que tiene la cuenta de WhatsApp Business */
    public function phoneNumberIds(): array
    {
        return collect($this->get($this->config->businessAccountId.'/phone_numbers', ['fields' => 'id', 'limit' => 100])['data'] ?? [])
            ->pluck('id')->map(fn ($id) => (string) $id)->values()->all();
    }

    public function getTemplates(): array
    {
        return $this->get($this->config->businessAccountId.'/message_templates', [
            'fields' => 'name,language,category,components,status',
            'limit' => 200,
        ])['data'] ?? [];
    }

    /**
     * Envía una plantilla aprobada. Si el idioma no existe prueba variantes del español.
     */
    /**
     * @param  array{type: string, link?: string, text?: string}|null  $header  cabecera con imagen/video/documento (link) o texto variable
     */
    public function sendTemplate(string $to, string $templateName, string $languageCode = 'es', array $parameters = [], ?array $header = null, string $recipientType = 'individual'): array
    {
        $languagesToTry = array_unique([$languageCode, 'es', 'es_LA', 'es_PE', 'es_ES']);

        $components = [];
        if (! empty($header['type'])) {
            $type = strtolower($header['type']);
            $components[] = [
                'type' => 'header',
                'parameters' => [$type === 'text'
                    ? ['type' => 'text', 'text' => (string) ($header['text'] ?? '')]
                    : ['type' => $type, $type => ['link' => (string) ($header['link'] ?? '')]]],
            ];
        }
        if (! empty($parameters)) {
            $components[] = [
                'type' => 'body',
                'parameters' => collect($parameters)->map(fn ($text) => ['type' => 'text', 'text' => (string) $text])->values()->all(),
            ];
        }

        $last = null;

        foreach ($languagesToTry as $lang) {
            $template = ['name' => $templateName, 'language' => ['code' => $lang]];
            if ($components) {
                $template['components'] = $components;
            }

            try {
                return $this->send(['recipient_type' => $recipientType, 'to' => $to, 'type' => 'template', 'template' => $template]);
            } catch (WhatsAppApiException $e) {
                if ($e->metaCode !== '132001') {
                    throw $e;
                }
                $last = $e;
            }
        }

        throw $last;
    }

    public function getTemplateByNameAndLanguage(string $name, string $language): ?array
    {
        try {
            $templates = $this->get($this->config->businessAccountId.'/message_templates', [
                'name' => $name,
                'fields' => 'name,language,category,components',
            ])['data'] ?? [];
        } catch (WhatsAppApiException $e) {
            Log::warning('Error al buscar plantilla por nombre', ['name' => $name, 'error' => $e->getMessage()]);

            return null;
        }

        if (empty($templates)) {
            return null;
        }

        return collect($templates)->first(fn ($t) => ($t['language'] ?? '') === $language)
            ?? collect($templates)->first(fn ($t) => str_starts_with($t['language'] ?? '', $language))
            ?? $templates[0];
    }

    public function getTemplate(string $name, string $language = 'es'): ?array
    {
        return $this->getTemplateByNameAndLanguage($name, $language);
    }

    protected function post(string $path, array $body, int $timeout = 20): array
    {
        $this->ensureConfigured();

        try {
            $response = Http::withToken($this->config->accessToken)
                ->timeout($timeout)
                ->acceptJson()
                ->post($this->config->baseUrl().$path, $body);
        } catch (ConnectionException $e) {
            throw WhatsAppApiException::connection($e);
        }

        if ($response->failed()) {
            throw WhatsAppApiException::fromResponse($response);
        }

        return $response->json() ?? [];
    }

    protected function delete(string $path, array $body = [], int $timeout = 20): array
    {
        $this->ensureConfigured();

        try {
            $response = Http::withToken($this->config->accessToken)
                ->timeout($timeout)
                ->acceptJson()
                ->send('DELETE', $this->config->baseUrl().$path, $body ? ['json' => $body] : []);
        } catch (ConnectionException $e) {
            throw WhatsAppApiException::connection($e);
        }

        if ($response->failed()) {
            throw WhatsAppApiException::fromResponse($response);
        }

        return $response->json() ?? [];
    }

    protected function get(string $path, array $query = [], int $timeout = 15): array
    {
        $this->ensureConfigured();

        try {
            $response = Http::withToken($this->config->accessToken)
                ->timeout($timeout)
                ->acceptJson()
                ->get($this->config->baseUrl().$path, $query);
        } catch (ConnectionException $e) {
            throw WhatsAppApiException::connection($e);
        }

        if ($response->failed()) {
            throw WhatsAppApiException::fromResponse($response);
        }

        return $response->json() ?? [];
    }

    protected function ensureConfigured(): void
    {
        if (! $this->config->isConfigured()) {
            throw WhatsAppApiException::notConfigured();
        }
    }
}
