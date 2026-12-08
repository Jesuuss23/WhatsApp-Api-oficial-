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

/**
 * Cliente mínimo de la API REST de Twilio con las credenciales del cliente.
 * Todo lo que se hace aquí (números, llamadas) queda en su propia cuenta.
 */
class TwilioClient implements TelephonyProviderInterface
{
    public const BASE_URL = 'https://api.twilio.com/2010-04-01';

    public function __construct(
        private string $accountSid,
        private string $authToken,
        private ?TelephonySetting $settings = null,
    ) {}

    public static function fromSettings(?TelephonySetting $settings = null): self
    {
        $settings ??= TelephonySetting::current();
        if (! $settings->hasCredentials('twilio')) {
            throw new TwilioException('Falta el Account SID o el Auth Token de Twilio.');
        }

        return new self($settings->account_sid, $settings->auth_token, $settings);
    }

    public function name(): string
    {
        return 'twilio';
    }

    public function verify(): array
    {
        $account = $this->account();

        return [
            'name' => mb_substr((string) ($account['friendly_name'] ?? ''), 0, 191) ?: null,
            'detail' => ($account['type'] ?? '') === 'Trial' ? 'cuenta de prueba' : null,
        ];
    }

    public function listNumbers(): array
    {
        return collect($this->incomingNumbers())
            ->filter(fn ($n) => filled($n['sid'] ?? null))
            ->map(fn ($n) => [
                'sid' => $n['sid'],
                'phone_number' => (string) ($n['phone_number'] ?? ''),
                'friendly_name' => $n['friendly_name'] ?? null,
                'voice' => (bool) ($n['capabilities']['voice'] ?? true),
                'current' => filled($n['voice_url'] ?? null) ? $n['voice_url'] : null,
            ])->values()->all();
    }

    public function connectNumber(string $sid, array $webhooks): array
    {
        $current = $this->incomingNumber($sid);
        $this->updateIncomingNumber($sid, $this->webhookFields($webhooks));

        return [
            'phone_number' => (string) ($current['phone_number'] ?? ''),
            'friendly_name' => $current['friendly_name'] ?? null,
            'previous' => [
                'previous_voice_url' => $current['voice_url'] ?? null,
                'previous_voice_method' => $current['voice_method'] ?? null,
                'previous_status_callback' => $current['status_callback'] ?? null,
            ],
        ];
    }

    public function disconnectNumber(TelephonyNumber $number): void
    {
        try {
            $this->updateIncomingNumber($number->provider_sid, [
                'VoiceUrl' => $number->previous_voice_url ?? '',
                'VoiceMethod' => $number->previous_voice_method ?: 'POST',
                'StatusCallback' => $number->previous_status_callback ?? '',
            ]);
        } catch (TwilioException $e) {
            // Si el número ya no existe en Twilio, no hay nada que restaurar.
            if ($e->getCode() !== 404) {
                throw $e;
            }
        }
    }

    public function refreshWebhooks(iterable $numbers, array $webhooks): array
    {
        $failed = [];
        foreach ($numbers as $number) {
            try {
                $this->updateIncomingNumber($number->provider_sid, $this->webhookFields($webhooks));
                $number->update(['configured_at' => now(), 'last_error' => null]);
            } catch (TelephonyException $e) {
                $number->update(['last_error' => $e->getMessage()]);
                $failed[] = $number->phone_number;
            }
        }

        return $failed;
    }

    public function validateWebhook(Request $request): bool
    {
        $signature = (string) $request->header('X-Twilio-Signature');
        if ($signature === '') {
            return false;
        }
        $params = $request->post();
        // Twilio firma la URL exacta que tiene configurada; detrás de un proxy la
        // URL que ve Laravel puede cambiar de esquema, así que se aceptan ambas.
        $candidates = array_unique([
            $request->fullUrl(),
            url($request->getRequestUri()),
            preg_replace('#^http://#', 'https://', $request->fullUrl()),
        ]);

        foreach ($candidates as $url) {
            if (hash_equals(self::signature($this->authToken, $url, $params), $signature)) {
                return true;
            }
        }

        return false;
    }

    public function callPrice(Call $call): ?array
    {
        $data = $this->call($call->provider_sid);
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
        [$keySid, $keySecret] = $this->ensureApiKey();
        $now = time();
        $ttl = 3600;
        $identity = $agent->identity();

        $header = ['typ' => 'JWT', 'alg' => 'HS256', 'cty' => 'twilio-fpa;v=1'];
        $payload = [
            'jti' => $keySid.'-'.$now,
            'iss' => $keySid,
            'sub' => $this->accountSid,
            'iat' => $now,
            'exp' => $now + $ttl,
            'grants' => [
                'identity' => $identity,
                'voice' => ['incoming' => ['allow' => true]],
            ],
        ];

        $segments = [self::b64url(json_encode($header)), self::b64url(json_encode($payload))];
        $segments[] = self::b64url(hash_hmac('sha256', implode('.', $segments), $keySecret, true));

        return ['token' => implode('.', $segments), 'identity' => $identity, 'expires_in' => $ttl];
    }

    public function agentTarget(TelephonyAgent $agent): ?array
    {
        return ['client', $agent->identity()];
    }

    public function startOutbound(TelephonyAgent $agent, string $from, array $urls): string
    {
        $call = $this->request('post', '/Calls.json', [
            'To' => 'client:'.$agent->identity(),
            'From' => $from,
            'Url' => $urls['answer'],
            'Method' => 'POST',
            'StatusCallback' => $urls['status'],
            'StatusCallbackMethod' => 'POST',
        ]);

        return (string) ($call['sid'] ?? throw new TwilioException('Twilio no devolvió el id de la llamada.'));
    }

    public function downloadRecording(string $url): array
    {
        // Las grabaciones de Twilio piden autenticación; sin extensión devuelven XML.
        if (! preg_match('/\.(mp3|wav)$/i', parse_url($url, PHP_URL_PATH) ?? '')) {
            $url .= '.mp3';
        }
        if (! str_starts_with($url, 'https://api.twilio.com/')) {
            throw new TwilioException('La grabación no viene de Twilio.');
        }

        try {
            $response = Http::withBasicAuth($this->accountSid, $this->authToken)->timeout(60)->get($url);
        } catch (ConnectionException $e) {
            throw new TwilioException('No se pudo descargar la grabación: '.$e->getMessage());
        }
        if ($response->failed()) {
            throw new TwilioException('Twilio no entregó la grabación (HTTP '.$response->status().').', $response->status());
        }

        return ['contents' => $response->body(), 'extension' => str_ends_with(strtolower($url), '.wav') ? 'wav' : 'mp3'];
    }

    public function deleteRecording(Call $call): void
    {
        if (blank($call->recording_sid)) {
            return;
        }
        try {
            $this->request('delete', '/Recordings/'.rawurlencode($call->recording_sid).'.json');
        } catch (TwilioException $e) {
            if ($e->getCode() !== 404) {
                throw $e;
            }
        }
    }

    /**
     * API Key para firmar los tokens del navegador. Se crea una sola vez en la
     * cuenta del cliente y se guarda cifrada.
     *
     * @return array{0: string, 1: string}
     */
    private function ensureApiKey(): array
    {
        if ($this->settings?->twilio_api_key_sid && $this->settings->twilio_api_key_secret) {
            return [$this->settings->twilio_api_key_sid, $this->settings->twilio_api_key_secret];
        }

        $key = $this->request('post', '/Keys.json', ['FriendlyName' => mb_substr(config('app.name', 'CRM').' - navegador', 0, 64)]);
        if (blank($key['sid'] ?? null) || blank($key['secret'] ?? null)) {
            throw new TwilioException('Twilio no devolvió la API Key.');
        }
        $this->settings?->forceFill(['twilio_api_key_sid' => $key['sid'], 'twilio_api_key_secret' => $key['secret']])->save();

        return [$key['sid'], $key['secret']];
    }

    private static function b64url(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    private function webhookFields(array $webhooks): array
    {
        return [
            'VoiceUrl' => $webhooks['voice'],
            'VoiceMethod' => 'POST',
            'StatusCallback' => $webhooks['status'],
            'StatusCallbackMethod' => 'POST',
        ];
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
            $response = match ($method) {
                'post' => $http->asForm()->post($url, $form),
                'delete' => $http->delete($url),
                default => $http->get($url),
            };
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
