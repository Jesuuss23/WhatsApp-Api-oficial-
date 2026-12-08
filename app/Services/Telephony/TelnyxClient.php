<?php

namespace App\Services\Telephony;

use App\Models\Call;
use App\Models\TelephonyNumber;
use App\Models\TelephonySetting;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

/**
 * Cliente de la API v2 de Telnyx con la API Key del cliente. Las llamadas se
 * atienden con TeXML (misma sintaxis que el TwiML de Twilio): el sistema crea
 * una TeXML Application que apunta a nuestro webhook y le liga los números.
 */
class TelnyxClient implements TelephonyProviderInterface
{
    public const BASE_URL = 'https://api.telnyx.com/v2';

    /** Segundos de margen para aceptar un aviso firmado (evita que se repita uno viejo). */
    public const SIGNATURE_TOLERANCE = 300;

    public function __construct(
        private string $apiKey,
        private ?string $publicKey = null,
        private ?TelephonySetting $settings = null,
    ) {}

    public function name(): string
    {
        return 'telnyx';
    }

    public function verify(): array
    {
        $balance = $this->request('get', '/balance')['data'] ?? [];

        return [
            'name' => null,
            'detail' => isset($balance['balance'])
                ? 'saldo '.number_format((float) $balance['balance'], 2).' '.($balance['currency'] ?? 'USD')
                : null,
        ];
    }

    public function listNumbers(): array
    {
        $appId = $this->settings?->telnyx_texml_app_id;
        $numbers = [];

        // Se corta a 5 páginas de 250 por seguridad.
        for ($page = 1; $page <= 5; $page++) {
            $res = $this->request('get', '/phone_numbers', [
                'page' => ['number' => $page, 'size' => 250],
                'filter' => ['status' => 'active'],
            ]);
            foreach ($res['data'] ?? [] as $n) {
                if (blank($n['id'] ?? null)) {
                    continue;
                }
                $connection = $n['connection_id'] ?? null;
                $numbers[] = [
                    'sid' => (string) $n['id'],
                    'phone_number' => (string) ($n['phone_number'] ?? ''),
                    'friendly_name' => ($n['tags'][0] ?? null) ?: ($n['customer_reference'] ?? null),
                    'voice' => true,
                    // Ligado a otra conexión o aplicación (no a la nuestra).
                    'current' => filled($connection) && (string) $connection !== (string) $appId
                        ? ($n['connection_name'] ?? null ?: 'conexión '.$connection)
                        : null,
                ];
            }
            if ($page >= (int) ($res['meta']['total_pages'] ?? 1)) {
                break;
            }
        }

        return $numbers;
    }

    public function connectNumber(string $sid, array $webhooks): array
    {
        $appId = $this->ensureApplication($webhooks);
        $current = $this->request('get', '/phone_numbers/'.rawurlencode($sid))['data'] ?? [];
        $this->request('patch', '/phone_numbers/'.rawurlencode($sid), ['connection_id' => $appId]);

        $previous = $current['connection_id'] ?? null;

        return [
            'phone_number' => (string) ($current['phone_number'] ?? ''),
            'friendly_name' => ($current['tags'][0] ?? null) ?: ($current['customer_reference'] ?? null),
            'previous' => [
                'previous_connection_id' => filled($previous) && (string) $previous !== (string) $appId ? (string) $previous : null,
            ],
        ];
    }

    public function disconnectNumber(TelephonyNumber $number): void
    {
        try {
            $this->request('patch', '/phone_numbers/'.rawurlencode($number->provider_sid), [
                'connection_id' => $number->previous_connection_id ?: null,
            ]);
        } catch (TelephonyException $e) {
            if ($e->getCode() !== 404) {
                throw $e;
            }
        }
    }

    public function refreshWebhooks(iterable $numbers, array $webhooks): array
    {
        try {
            // Las URLs viven en la aplicación TeXML: basta con actualizarla una vez.
            $this->ensureApplication($webhooks);
        } catch (TelephonyException $e) {
            $failed = [];
            foreach ($numbers as $number) {
                $number->update(['last_error' => $e->getMessage()]);
                $failed[] = $number->phone_number;
            }

            return $failed;
        }

        foreach ($numbers as $number) {
            $number->update(['configured_at' => now(), 'last_error' => null]);
        }

        return [];
    }

    /**
     * Firma Ed25519 de Telnyx: se firma «timestamp|cuerpo» tal cual llegó, con
     * la llave privada de la cuenta; se verifica con su llave pública (base64).
     */
    public function validateWebhook(Request $request): bool
    {
        $signature = base64_decode((string) $request->header('telnyx-signature-ed25519'), true);
        $timestamp = (string) $request->header('telnyx-timestamp');
        $key = base64_decode((string) $this->publicKey, true);

        if (! $signature || ! ctype_digit($timestamp) || ! $key
            || strlen($signature) !== SODIUM_CRYPTO_SIGN_BYTES || strlen($key) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
            return false;
        }

        if (abs(time() - (int) $timestamp) > self::SIGNATURE_TOLERANCE) {
            return false;
        }

        try {
            return sodium_crypto_sign_verify_detached($signature, $timestamp.'|'.$request->getContent(), $key);
        } catch (\SodiumException) {
            return false;
        }
    }

    public function callPrice(Call $call): ?array
    {
        if (blank($call->provider_account_sid)) {
            return null;
        }

        $res = $this->request('get', '/texml/Accounts/'.rawurlencode($call->provider_account_sid).'/Calls/'.rawurlencode($call->provider_sid));
        $data = $res['data'] ?? $res;

        // Telnyx solo llena el precio si la cuenta tiene activado el costo de llamadas.
        if (! isset($data['price']) || $data['price'] === null || $data['price'] === '') {
            return null;
        }

        return [
            'price' => abs((float) $data['price']),
            'unit' => mb_substr((string) ($data['price_unit'] ?? 'USD'), 0, 8),
            'duration' => isset($data['duration']) && is_numeric($data['duration']) ? (int) $data['duration'] : null,
        ];
    }

    /** Crea (o actualiza) la TeXML Application del CRM y guarda su id. */
    private function ensureApplication(array $webhooks): string
    {
        $body = [
            'friendly_name' => mb_substr(config('app.name', 'CRM').' - llamadas', 0, 60),
            'voice_url' => $webhooks['voice'],
            'voice_method' => 'post',
            'status_callback' => $webhooks['status'],
            'status_callback_method' => 'post',
            'active' => true,
        ];

        $appId = $this->settings?->telnyx_texml_app_id;
        if ($appId) {
            try {
                $this->request('patch', '/texml_applications/'.rawurlencode($appId), $body);

                return $appId;
            } catch (TelephonyException $e) {
                // La borraron en el portal de Telnyx: se crea otra.
                if ($e->getCode() !== 404) {
                    throw $e;
                }
            }
        }

        $created = $this->request('post', '/texml_applications', $body)['data'] ?? [];
        $appId = (string) ($created['id'] ?? '');
        if ($appId === '') {
            throw new TelephonyException('Telnyx no devolvió el id de la aplicación TeXML.');
        }
        $this->settings?->forceFill(['telnyx_texml_app_id' => $appId])->save();

        return $appId;
    }

    private function request(string $method, string $path, array $data = []): array
    {
        $url = self::BASE_URL.$path;
        $http = Http::withToken($this->apiKey)->acceptJson()->timeout(15);

        try {
            /** @var Response $response */
            $response = match ($method) {
                'post' => $http->asJson()->post($url, $data),
                'patch' => $http->asJson()->patch($url, $data),
                default => $http->get($url, $data),
            };
        } catch (ConnectionException $e) {
            throw new TelephonyException('No se pudo conectar con Telnyx: '.$e->getMessage());
        }

        if ($response->failed()) {
            $message = $response->json('errors.0.detail') ?: $response->json('errors.0.title') ?: 'HTTP '.$response->status();
            if ($response->status() === 401) {
                $message = 'API Key de Telnyx incorrecta.';
            }
            throw new TelephonyException($message, $response->status());
        }

        return $response->json() ?? [];
    }
}
