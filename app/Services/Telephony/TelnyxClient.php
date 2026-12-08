<?php

namespace App\Services\Telephony;

use App\Models\Call;
use App\Models\TelephonyAgent;
use App\Models\TelephonyNumber;
use App\Models\TelephonySetting;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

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

    public function webToken(TelephonyAgent $agent): array
    {
        $credentialId = $this->ensureAgentCredential($agent);

        try {
            $token = $this->request('post', '/telephony_credentials/'.rawurlencode($credentialId).'/token', [], raw: true);
        } catch (TelephonyException $e) {
            if ($e->getCode() !== 404) {
                throw $e;
            }
            // Borraron la credencial en el portal: se crea otra.
            $agent->forceFill(['credential_id' => null, 'sip_username' => null])->save();
            $credentialId = $this->ensureAgentCredential($agent);
            $token = $this->request('post', '/telephony_credentials/'.rawurlencode($credentialId).'/token', [], raw: true);
        }

        return ['token' => trim((string) $token), 'identity' => (string) $agent->sip_username, 'expires_in' => 86400];
    }

    public function agentTarget(TelephonyAgent $agent): ?array
    {
        return $agent->provider === 'telnyx' && filled($agent->sip_username)
            ? ['sip', 'sip:'.$agent->sip_username.'@sip.telnyx.com']
            : null;
    }

    public function startOutbound(TelephonyAgent $agent, string $from, array $urls): string
    {
        $target = $this->agentTarget($agent);
        $appId = $this->settings?->telnyx_texml_app_id;
        if (! $target || ! $appId) {
            throw new TelephonyException('Abre el teléfono web y conecta un número antes de llamar.');
        }

        $res = $this->request('post', '/texml/calls/'.rawurlencode($appId), [
            'From' => $from,
            'To' => $target[1],
            'Url' => $urls['answer'],
            'Method' => 'POST',
        ]);
        $sid = $res['call_sid'] ?? $res['data']['call_sid'] ?? null;

        return (string) ($sid ?: throw new TelephonyException('Telnyx no devolvió el id de la llamada.'));
    }

    public function downloadRecording(string $url): array
    {
        if (! str_starts_with($url, 'https://')) {
            throw new TelephonyException('La grabación no tiene una URL segura.');
        }

        try {
            // Telnyx entrega enlaces firmados (sin llave); si pidiera llave, se reintenta con ella.
            $response = Http::timeout(60)->get($url);
            if (in_array($response->status(), [401, 403], true) && str_starts_with($url, self::BASE_URL)) {
                $response = Http::withToken($this->apiKey)->timeout(60)->get($url);
            }
        } catch (ConnectionException $e) {
            throw new TelephonyException('No se pudo descargar la grabación: '.$e->getMessage());
        }
        if ($response->failed()) {
            throw new TelephonyException('Telnyx no entregó la grabación (HTTP '.$response->status().').', $response->status());
        }

        $ext = str_contains(strtolower((string) $response->header('Content-Type')), 'wav') || str_contains(strtolower($url), '.wav') ? 'wav' : 'mp3';

        return ['contents' => $response->body(), 'extension' => $ext];
    }

    public function deleteRecording(Call $call): void
    {
        if (blank($call->recording_sid) || blank($call->provider_account_sid)) {
            return;
        }
        try {
            $this->request('delete', '/texml/Accounts/'.rawurlencode($call->provider_account_sid).'/Recordings/'.rawurlencode($call->recording_sid).'.json');
        } catch (TelephonyException $e) {
            if ($e->getCode() !== 404) {
                throw $e;
            }
        }
    }

    /**
     * Conexión de credenciales del CRM (una por cuenta): agrupa las credenciales
     * SIP de los agentes. Solo acepta llamadas SIP de la misma cuenta.
     */
    private function ensureCredentialConnection(): string
    {
        if ($id = $this->settings?->telnyx_credential_connection_id) {
            return $id;
        }

        $created = $this->request('post', '/credential_connections', [
            'connection_name' => mb_substr(config('app.name', 'CRM').' - navegador', 0, 60),
            'user_name' => 'crm'.Str::lower(Str::random(20)),
            'password' => Str::random(32),
            'sip_uri_calling_preference' => 'internal',
            'active' => true,
        ])['data'] ?? [];
        $id = (string) ($created['id'] ?? '');
        if ($id === '') {
            throw new TelephonyException('Telnyx no devolvió el id de la conexión de credenciales.');
        }
        $this->settings?->forceFill(['telnyx_credential_connection_id' => $id])->save();

        return $id;
    }

    private function ensureAgentCredential(TelephonyAgent $agent): string
    {
        if ($agent->provider === 'telnyx' && $agent->credential_id) {
            return $agent->credential_id;
        }

        $credential = $this->request('post', '/telephony_credentials', [
            'connection_id' => $this->ensureCredentialConnection(),
            'name' => 'Agente '.$agent->user_id,
        ])['data'] ?? [];

        if (blank($credential['id'] ?? null) || blank($credential['sip_username'] ?? null)) {
            throw new TelephonyException('Telnyx no devolvió la credencial del agente.');
        }
        $agent->forceFill([
            'provider' => 'telnyx',
            'credential_id' => (string) $credential['id'],
            'sip_username' => (string) $credential['sip_username'],
        ])->save();

        return $agent->credential_id;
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

    private function request(string $method, string $path, array $data = [], bool $raw = false): array|string
    {
        $url = self::BASE_URL.$path;
        $http = Http::withToken($this->apiKey)->accept($raw ? 'text/plain' : 'application/json')->timeout(15);

        try {
            /** @var Response $response */
            $response = match ($method) {
                'post' => $http->asJson()->post($url, $data),
                'patch' => $http->asJson()->patch($url, $data),
                'delete' => $http->delete($url),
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

        return $raw ? $response->body() : ($response->json() ?? []);
    }
}
