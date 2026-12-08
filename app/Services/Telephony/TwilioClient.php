<?php

namespace App\Services\Telephony;

use App\Models\TelephonySetting;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Cliente mínimo de la API REST de Twilio con las credenciales del cliente.
 * Todo lo que se hace aquí (números, llamadas) queda en su propia cuenta.
 */
class TwilioClient
{
    public const BASE_URL = 'https://api.twilio.com/2010-04-01';

    public function __construct(private string $accountSid, private string $authToken) {}

    public static function fromSettings(?TelephonySetting $settings = null): self
    {
        $settings ??= TelephonySetting::current();
        if (! $settings->hasCredentials()) {
            throw new TwilioException('Falta el Account SID o el Auth Token de Twilio.');
        }

        return new self($settings->account_sid, $settings->auth_token);
    }

    /** Datos de la cuenta: sirve para comprobar que las credenciales son válidas. */
    public function account(): array
    {
        return $this->request('get', '.json');
    }

    /**
     * Números que el cliente ya tiene en su cuenta.
     *
     * @return array<int, array<string, mixed>>
     */
    public function incomingNumbers(): array
    {
        $numbers = [];
        $path = '/IncomingPhoneNumbers.json?PageSize=200';

        // Twilio pagina con next_page_uri; se corta a 5 páginas por seguridad.
        for ($page = 0; $path && $page < 5; $page++) {
            $data = $this->request('get', $path);
            foreach ($data['incoming_phone_numbers'] ?? [] as $n) {
                $numbers[] = $n;
            }
            $next = $data['next_page_uri'] ?? null;
            $path = $next ? preg_replace('#^/2010-04-01/Accounts/[^/]+#', '', $next) : null;
        }

        return $numbers;
    }

    public function incomingNumber(string $sid): array
    {
        return $this->request('get', '/IncomingPhoneNumbers/'.rawurlencode($sid).'.json');
    }

    /** Cambia a dónde avisa Twilio cuando entra una llamada a ese número. */
    public function updateIncomingNumber(string $sid, array $fields): array
    {
        return $this->request('post', '/IncomingPhoneNumbers/'.rawurlencode($sid).'.json', $fields);
    }

    public function call(string $sid): array
    {
        return $this->request('get', '/Calls/'.rawurlencode($sid).'.json');
    }

    private function request(string $method, string $path, array $form = []): array
    {
        $url = self::BASE_URL.'/Accounts/'.rawurlencode($this->accountSid).$path;
        $http = Http::withBasicAuth($this->accountSid, $this->authToken)->acceptJson()->timeout(15);

        try {
            /** @var Response $response */
            $response = $method === 'post' ? $http->asForm()->post($url, $form) : $http->get($url);
        } catch (ConnectionException $e) {
            throw new TwilioException('No se pudo conectar con Twilio: '.$e->getMessage());
        }

        if ($response->failed()) {
            $message = $response->json('message') ?: 'HTTP '.$response->status();
            if ($response->status() === 401) {
                $message = 'Account SID o Auth Token incorrectos.';
            }
            throw new TwilioException($message, $response->status());
        }

        return $response->json() ?? [];
    }

    /**
     * Firma X-Twilio-Signature: HMAC-SHA1 (con el Auth Token) de la URL más los
     * parámetros POST ordenados por nombre, en base64.
     */
    public static function signature(string $authToken, string $url, array $params): string
    {
        ksort($params, SORT_STRING);
        $data = $url;
        foreach ($params as $key => $value) {
            $data .= $key.(is_array($value) ? implode('', $value) : $value);
        }

        return base64_encode(hash_hmac('sha1', $data, $authToken, true));
    }
}
