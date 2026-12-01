<?php

namespace App\Services\Evolution;

use App\Models\EvolutionSetting;
use App\Models\PersonalAccount;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * Cliente de Evolution API v2.3.7 (WhatsApp por QR, motor Baileys).
 * Se autentica con la cabecera «apikey»: la global para crear instancias y
 * la de cada instancia para operar con ella.
 */
class EvolutionClient
{
    /** Avisos que el panel necesita en la fase 1. */
    public const WEBHOOK_EVENTS = ['QRCODE_UPDATED', 'CONNECTION_UPDATE', 'LOGOUT_INSTANCE', 'REMOVE_INSTANCE'];

    public function __construct(protected ?EvolutionSetting $settings = null)
    {
        $this->settings ??= EvolutionSetting::current();
    }

    /**
     * Crea la instancia y su webhook. Devuelve el token de la instancia (hash)
     * y el primer QR, si Evolution ya lo generó.
     *
     * @return array{token: ?string, qr: ?array{base64: ?string, code: ?string, pairingCode: ?string}, status: ?string}
     */
    public function createInstance(PersonalAccount $account, string $webhookUrl): array
    {
        $data = $this->request('post', 'instance/create', [
            'instanceName' => $account->instance_name,
            'qrcode' => true,
            'integration' => 'WHATSAPP-BAILEYS',
            // Uso personal: no leer mensajes solos, no aparecer siempre en línea, no traer todo el historial.
            'readMessages' => false,
            'readStatus' => false,
            'alwaysOnline' => false,
            'syncFullHistory' => false,
            'webhook' => [
                'enabled' => true,
                'url' => $webhookUrl,
                'byEvents' => false,
                'base64' => false,
                'headers' => ['x-crm-token' => $account->webhook_token],
                'events' => self::WEBHOOK_EVENTS,
            ],
        ], $this->globalKey());

        return [
            'token' => $data['hash'] ?? null,
            'qr' => self::qrFrom($data['qrcode'] ?? null),
            'status' => $data['instance']['status'] ?? null,
        ];
    }

    /**
     * Pide (o renueva) el QR. Si el número ya está conectado devuelve el estado sin QR.
     *
     * @return array{qr: ?array{base64: ?string, code: ?string, pairingCode: ?string}, state: ?string}
     */
    public function connect(PersonalAccount $account): array
    {
        $data = $this->request('get', 'instance/connect/'.rawurlencode($account->instance_name), [], $this->keyFor($account));

        return ['qr' => self::qrFrom($data), 'state' => $data['instance']['state'] ?? null];
    }

    /** open | connecting | close (o null si Evolution no la tiene cargada). */
    public function connectionState(PersonalAccount $account): ?string
    {
        return $this->request('get', 'instance/connectionState/'.rawurlencode($account->instance_name), [], $this->keyFor($account))['instance']['state'] ?? null;
    }

    /** Cierra la sesión de WhatsApp; la instancia queda lista para un QR nuevo. */
    public function logout(PersonalAccount $account): void
    {
        $this->request('delete', 'instance/logout/'.rawurlencode($account->instance_name), [], $this->keyFor($account));
    }

    public function deleteInstance(PersonalAccount $account): void
    {
        $this->request('delete', 'instance/delete/'.rawurlencode($account->instance_name), [], $this->globalKey());
    }

    /** Comprueba URL y API key (lista las instancias con la key global). */
    public function ping(): int
    {
        return count($this->request('get', 'instance/fetchInstances', [], $this->globalKey()));
    }

    protected function keyFor(PersonalAccount $account): string
    {
        return $account->instance_token ?: $this->globalKey();
    }

    protected function globalKey(): string
    {
        if (! $this->settings->isConfigured()) {
            throw EvolutionException::notConfigured();
        }

        return (string) $this->settings->api_key;
    }

    protected function request(string $method, string $path, array $body, string $key): array
    {
        if (! $this->settings->isConfigured()) {
            throw EvolutionException::notConfigured();
        }
        $url = rtrim((string) $this->settings->base_url, '/').'/'.$path;

        try {
            $http = Http::withHeaders(['apikey' => $key])->acceptJson()->timeout(20);
            $response = $method === 'get' ? $http->get($url) : $http->send(strtoupper($method), $url, $body ? ['json' => $body] : []);
        } catch (ConnectionException $e) {
            throw EvolutionException::connection($e);
        }
        if ($response->failed()) {
            throw EvolutionException::fromResponse($response);
        }

        return (array) ($response->json() ?? []);
    }

    /** @return array{base64: ?string, code: ?string, pairingCode: ?string}|null */
    public static function qrFrom(mixed $data): ?array
    {
        if (! is_array($data) || (empty($data['base64']) && empty($data['code']))) {
            return null;
        }

        return ['base64' => $data['base64'] ?? null, 'code' => $data['code'] ?? null, 'pairingCode' => $data['pairingCode'] ?? null];
    }
}
