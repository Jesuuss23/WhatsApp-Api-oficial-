<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;

class WhatsAppService
{
    protected string $baseUrl;
    protected string $token;
    protected string $phoneNumberId;

    public function __construct()
    {
        $this->baseUrl = config('services.whatsapp.api_base_url');
        $this->token = config('services.whatsapp.token');
        $this->phoneNumberId = config('services.whatsapp.phone_number_id');
    }

    public function sendText(string $toPhoneNumber, string $body): array
    {
        $url = $this->baseUrl . $this->phoneNumberId . '/messages';

        $response = Http::withToken($this->token)
            ->post($url, [
                'messaging_product' => 'whatsapp',
                'recipient_type'    => 'individual',
                'to'                => $toPhoneNumber,
                'type'              => 'text',
                'text'              => ['preview_url' => false, 'body' => $body],
            ]);

        if ($response->failed()) {
            throw new \Exception('Error al enviar mensaje: ' . $response->body());
        }

        return $response->json(); 
    }
}