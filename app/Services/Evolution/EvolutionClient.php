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
    /** Avisos que necesita el panel. MESSAGES_SET trae el historial reciente al vincular el número. */
    public const WEBHOOK_EVENTS = ['QRCODE_UPDATED', 'CONNECTION_UPDATE', 'LOGOUT_INSTANCE', 'REMOVE_INSTANCE', 'MESSAGES_UPDATE', 'MESSAGES_UPSERT', 'MESSAGES_SET'];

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
            'webhook' => self::webhookConfig($account, $webhookUrl),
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

    /** Actualiza el webhook de una instancia (por ejemplo, al sumar eventos nuevos). */
    public function setWebhook(PersonalAccount $account, string $webhookUrl): void
    {
        $this->request('post', 'webhook/set/'.rawurlencode($account->instance_name), ['webhook' => self::webhookConfig($account, $webhookUrl)], $this->keyFor($account));
    }

    /**
     * Envía un texto. Con $typingMs, Evolution muestra «escribiendo…» ese tiempo antes de enviarlo.
     *
     * @param  string  $to  número con código de país o jid («…@g.us» para grupos)
     * @return ?string id del mensaje en WhatsApp
     */
    public function sendText(PersonalAccount $account, string $to, string $text, int $typingMs = 0): ?string
    {
        $data = $this->request('post', 'message/sendText/'.rawurlencode($account->instance_name), array_filter([
            'number' => $to,
            'text' => $text,
            'delay' => $typingMs ?: null,
            'linkPreview' => true,
        ], fn ($v) => $v !== null), $this->keyFor($account), 30 + intdiv($typingMs, 1000));

        return $data['key']['id'] ?? null;
    }

    /**
     * Envía un archivo en base64 (no hace falta que Evolution pueda descargarlo del panel).
     *
     * @param  'image'|'video'|'audio'|'document'  $mediatype
     */
    public function sendMedia(PersonalAccount $account, string $to, string $mediatype, string $base64, ?string $mime, ?string $filename, ?string $caption, int $typingMs = 0): ?string
    {
        $data = $this->request('post', 'message/sendMedia/'.rawurlencode($account->instance_name), array_filter([
            'number' => $to,
            'mediatype' => $mediatype,
            'mimetype' => $mime,
            'media' => $base64,
            'fileName' => $filename,
            'caption' => $caption,
            'delay' => $typingMs ?: null,
        ], fn ($v) => $v !== null && $v !== ''), $this->keyFor($account), 90 + intdiv($typingMs, 1000));

        return $data['key']['id'] ?? null;
    }

    /**
     * Archivo de un mensaje, en base64 (Evolution lo descarga y descifra). Con el
     * mensaje completo (key + message) no necesita tenerlo guardado.
     *
     * @param  array|string  $message  mensaje de Evolution o solo su id
     * @return array{base64: ?string, mimetype: ?string, fileName: ?string}
     */
    public function mediaBase64(PersonalAccount $account, array|string $message): array
    {
        $message = is_string($message) ? ['key' => ['id' => $message]] : $message;
        $data = $this->request('post', 'chat/getBase64FromMediaMessage/'.rawurlencode($account->instance_name), [
            'message' => $message,
            'convertToMp4' => false,
        ], $this->keyFor($account), 90);

        return ['base64' => $data['base64'] ?? null, 'mimetype' => $data['mimetype'] ?? null, 'fileName' => $data['fileName'] ?? null];
    }

    /** Nota de voz (Evolution la convierte a audio de WhatsApp, como grabada en el celular). */
    public function sendAudio(PersonalAccount $account, string $to, string $base64, int $typingMs = 0): ?string
    {
        $data = $this->request('post', 'message/sendWhatsAppAudio/'.rawurlencode($account->instance_name), array_filter([
            'number' => $to,
            'audio' => $base64,
            'delay' => $typingMs ?: null,
        ], fn ($v) => $v !== null && $v !== ''), $this->keyFor($account), 90 + intdiv($typingMs, 1000));

        return $data['key']['id'] ?? null;
    }

    /** @return list<array{id: string, subject: ?string, size: ?int}> grupos en los que está el número */
    public function groups(PersonalAccount $account): array
    {
        return array_values(array_filter($this->request('get', 'group/fetchAllGroups/'.rawurlencode($account->instance_name).'?getParticipants=false', [], $this->keyFor($account), 60), 'is_array'));
    }

    /**
     * Chats recientes que Evolution tiene guardados (depende de que el servidor guarde mensajes).
     *
     * @return list<array{remoteJid: string, pushName: ?string, updatedAt: ?string}>
     */
    public function chats(PersonalAccount $account): array
    {
        return array_values(array_filter($this->request('post', 'chat/findChats/'.rawurlencode($account->instance_name), ['where' => (object) []], $this->keyFor($account), 60), 'is_array'));
    }

    /**
     * Últimos mensajes de un chat guardados en Evolution (más nuevos primero).
     *
     * @return list<array> registros con key, pushName, message y messageTimestamp
     */
    public function messages(PersonalAccount $account, string $remoteJid, int $limit = 40): array
    {
        $data = $this->request('post', 'chat/findMessages/'.rawurlencode($account->instance_name), [
            'where' => ['key' => ['remoteJid' => $remoteJid]],
            'page' => 1,
            'offset' => $limit,
        ], $this->keyFor($account), 60);
        $records = $data['messages']['records'] ?? (array_is_list($data) ? $data : []);

        return array_values(array_filter((array) $records, 'is_array'));
    }

    /** Webhook configurado hoy en Evolution para la instancia (url, enabled, events). */
    public function findWebhook(PersonalAccount $account): array
    {
        return $this->request('get', 'webhook/find/'.rawurlencode($account->instance_name), [], $this->keyFor($account));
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

    protected function request(string $method, string $path, array $body, string $key, int $timeout = 20): array
    {
        if (! $this->settings->isConfigured()) {
            throw EvolutionException::notConfigured();
        }
        $url = rtrim((string) $this->settings->base_url, '/').'/'.$path;

        try {
            $http = Http::withHeaders(['apikey' => $key])->acceptJson()->timeout($timeout);
            $response = $method === 'get' ? $http->get($url) : $http->send(strtoupper($method), $url, $body ? ['json' => $body] : []);
        } catch (ConnectionException $e) {
            throw EvolutionException::connection($e);
        }
        if ($response->failed()) {
            throw EvolutionException::fromResponse($response);
        }

        return (array) ($response->json() ?? []);
    }

    public static function webhookConfig(PersonalAccount $account, string $url): array
    {
        return [
            'enabled' => true,
            'url' => $url,
            'byEvents' => false,
            // El archivo viene en el aviso: fotos y audios se guardan sin pedirlos aparte.
            'base64' => true,
            'headers' => ['x-crm-token' => $account->webhook_token],
            'events' => self::WEBHOOK_EVENTS,
        ];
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
