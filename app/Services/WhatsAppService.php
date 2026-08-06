<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;

class WhatsAppService
{
    protected string $baseUrl;
    protected string $token;
    protected string $phoneNumberId;
    protected string $businessAccountId;

    public function __construct()
    {
        $this->baseUrl = config('services.whatsapp.api_base_url');
        $this->token = config('services.whatsapp.token');
        $this->phoneNumberId = config('services.whatsapp.phone_number_id');
        $this->businessAccountId = config('services.whatsapp.business_account_id');
    }

    public function sendText(string $toPhoneNumber, string $body, ?string $replyToMessageId = null, bool $previewUrl = false): array
    {
        $url = $this->baseUrl . $this->phoneNumberId . '/messages';

        $payload = [
            'messaging_product' => 'whatsapp',
            'recipient_type'    => 'individual',
            'to'                => $toPhoneNumber,
            'type'              => 'text',
            'text'              => ['preview_url' => $previewUrl, 'body' => $body],
        ];

        if ($replyToMessageId) {
            $payload['context'] = [
                'message_id' => $replyToMessageId,
            ];
        }

        $response = Http::withToken($this->token)->post($url, $payload);

        if ($response->failed()) {
            throw new \Exception('Error al enviar mensaje: ' . $response->body());
        }

        return $response->json();
    }

    /**
     * Envía una imagen.
     */
    public function sendImage(string $toPhoneNumber, string $imageUrl, ?string $caption = null): array
    {
        return $this->sendMedia($toPhoneNumber, 'image', $imageUrl, $caption);
    }

    /**
     * Envía un video.
     */
    public function sendVideo(string $toPhoneNumber, string $videoUrl, ?string $caption = null): array
    {
        return $this->sendMedia($toPhoneNumber, 'video', $videoUrl, $caption);
    }

    /**
     * Envía un documento.
     */
    public function sendDocument(string $toPhoneNumber, string $documentUrl, ?string $filename = null, ?string $caption = null): array
    {
        $url = $this->baseUrl . $this->phoneNumberId . '/messages';

        $payload = [
            'messaging_product' => 'whatsapp',
            'recipient_type'    => 'individual',
            'to'                => $toPhoneNumber,
            'type'              => 'document',
            'document'          => [
                'link' => $documentUrl,
            ],
        ];

        if ($filename) {
            $payload['document']['filename'] = $filename;
        }
        if ($caption) {
            $payload['document']['caption'] = $caption;
        }

        $response = Http::withToken($this->token)->post($url, $payload);

        if ($response->failed()) {
            throw new \Exception('Error al enviar documento: ' . $response->body());
        }

        return $response->json();
    }

    /**
     * Envía un sticker.
     */
    public function sendSticker(string $toPhoneNumber, string $stickerUrl): array
    {
        return $this->sendMedia($toPhoneNumber, 'sticker', $stickerUrl);
    }

    /**
     * Envía un audio (nota de voz).
     */
    public function sendAudio(string $toPhoneNumber, string $audioUrl): array
    {
        \Log::info('Enviando audio a WhatsApp', [
            'to'  => $toPhoneNumber,
            'url' => $audioUrl,
        ]);

        $url = $this->baseUrl . $this->phoneNumberId . '/messages';

        $response = Http::withToken($this->token)
            ->post($url, [
                'messaging_product' => 'whatsapp',
                'recipient_type'    => 'individual',
                'to'                => $toPhoneNumber,
                'type'              => 'audio',
                'audio'             => [
                    'link' => $audioUrl,
                ],
            ]);

        \Log::info('Respuesta de WhatsApp API', [
            'status'  => $response->status(),
            'headers' => $response->headers(),
            'body'    => $response->body(),
        ]);

        if ($response->failed()) {
            throw new \Exception('Error al enviar audio: ' . $response->body());
        }

        return $response->json();
    }
    /**
     * Marca un mensaje entrante como leído en WhatsApp (dispara el doble check azul del lado del cliente).
     */
    public function markAsRead(string $messageId): void
    {
        $url = $this->baseUrl . $this->phoneNumberId . '/messages';

        $response = Http::withToken($this->token)->timeout(5)->post($url, [
            'messaging_product' => 'whatsapp',
            'status'            => 'read',
            'message_id'        => $messageId,
        ]);

        if ($response->failed()) {
            \Log::warning('No se pudo marcar mensaje como leído en WhatsApp', [
                'message_id' => $messageId,
                'body'       => $response->body(),
            ]);
        }
    }

    /**
     * Método genérico para enviar multimedia.
     */
    private function sendMedia(string $toPhoneNumber, string $type, string $mediaUrl, ?string $caption = null): array
    {
        $url = $this->baseUrl . $this->phoneNumberId . '/messages';

        $payload = [
            'messaging_product' => 'whatsapp',
            'recipient_type'    => 'individual',
            'to'                => $toPhoneNumber,
            'type'              => $type,
            $type               => [
                'link' => $mediaUrl,
            ],
        ];

        if ($caption && $type !== 'sticker' && $type !== 'audio') {
            $payload[$type]['caption'] = $caption;
        }

        $response = Http::withToken($this->token)->post($url, $payload);

        if ($response->failed()) {
            throw new \Exception("Error al enviar {$type}: " . $response->body());
        }

        return $response->json();
    }
    /**
     * Obtiene las plantillas de mensaje de la cuenta de WhatsApp Business.
     */
    public function getTemplates(): array
    {
        $url = $this->baseUrl . $this->businessAccountId . '/message_templates';

        $response = Http::withToken($this->token)->get($url, [
            'fields' => 'name,language,category,components', 
        ]);

        if ($response->failed()) {
            throw new \Exception('Error al obtener plantillas: ' . $response->body());
        }

        // Meta devuelve la lista dentro de la clave 'data'
        return $response->json()['data'] ?? [];
    }
    /**
     * Envía un mensaje usando una plantilla aprobada.
     */
    public function sendTemplate(string $to, string $templateName, string $languageCode = 'es', array $parameters = []): array
    {
        $url = $this->baseUrl . $this->phoneNumberId . '/messages';

        // Lista de idiomas a intentar si falla el primero
        $languagesToTry = array_unique([$languageCode, 'es', 'es_LA', 'es_PE', 'es_ES']);
    
        $components = [];
        if (!empty($parameters)) {
            $components[] = [
                'type'       => 'body',
                'parameters' => collect($parameters)->map(fn($text) => ['type' => 'text', 'text' => (string)$text])->toArray(),
            ];
        }

        $lastException = null;

        foreach ($languagesToTry as $lang) {
            $payload = [
                'messaging_product' => 'whatsapp',
                'recipient_type'    => 'individual',
                'to'                => $to,
                'type'              => 'template',
                'template'          => [
                    'name'     => $templateName,
                    'language' => [
                        'code' => $lang,
                    ],
                ],
            ];

            if (!empty($components)) {
                $payload['template']['components'] = $components;
            }

            $response = Http::withToken($this->token)->post($url, $payload);

            if ($response->successful()) {
                return $response->json();
            }

            $body = $response->json();
            
            // Si no es el error 132001 (idioma no encontrado), rompemos el bucle y lanzamos la excepción
            if (($body['error']['code'] ?? null) !== 132001) {
                throw new \Exception('Error al enviar template: ' . $response->body());
            }

            $lastException = new \Exception('Error al enviar template: ' . $response->body());
        }

        throw $lastException;
    }
    public function getTemplateByNameAndLanguage(string $name, string $language): ?array
    {
        $url = $this->baseUrl . $this->businessAccountId . '/message_templates';

        $response = Http::withToken($this->token)->get($url, [
            'name' => $name,
            'fields' => 'name,language,category,components',
        ]);

        if ($response->failed()) {
            \Log::warning('Error al buscar plantilla por nombre', [
                'name' => $name,
                'body' => $response->body(),
            ]);
            return null;
        }

        $templates = $response->json('data', []);

        if (empty($templates)) {
            return null;
        }

        // 1. Coincidencia exacta de idioma (ej: pediste 'es_PE' y existe 'es_PE')
        $match = collect($templates)->first(fn($t) => ($t['language'] ?? '') === $language);

        // 2. Si no hay exacta, probamos por prefijo (pediste 'es', Meta tiene 'es_PE')
        if (!$match) {
            $match = collect($templates)->first(
                fn($t) => str_starts_with($t['language'] ?? '', $language)
            );
        }

        // 3. Último recurso: la primera variante disponible, para no dejar el mensaje sin texto
        return $match ?: $templates[0];
    }

    /**
     * Alias para obtener plantilla por nombre e idioma
     */
    public function getTemplate(string $name, string $language = 'es'): ?array
    {
        return $this->getTemplateByNameAndLanguage($name, $language);
    }
}