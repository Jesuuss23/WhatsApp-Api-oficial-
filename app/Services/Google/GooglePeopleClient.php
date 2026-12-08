<?php

namespace App\Services\Google;

use App\Models\GoogleContactsSetting;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Cliente mínimo de la People API de Google (contactos de la cuenta conectada).
 * Renueva solo el token de acceso con el refresh token guardado.
 */
class GooglePeopleClient
{
    public const BASE = 'https://people.googleapis.com/v1';

    public const TOKEN_URL = 'https://oauth2.googleapis.com/token';

    public const PERSON_FIELDS = 'names,phoneNumbers,metadata';

    /** Máximo de contactos por petición de creación en lote. */
    public const BATCH_SIZE = 200;

    public function __construct(private GoogleContactsSetting $settings) {}

    public static function make(): self
    {
        return new self(GoogleContactsSetting::current());
    }

    /** Busca el grupo «CRM WhatsApp» o lo crea, y guarda su id. */
    public function ensureGroup(): string
    {
        if ($this->settings->group_resource_name) {
            return $this->settings->group_resource_name;
        }

        $groups = $this->send('get', '/contactGroups', ['pageSize' => 1000])->json('contactGroups') ?? [];
        $found = collect($groups)->first(fn ($g) => ($g['groupType'] ?? '') === 'USER_CONTACT_GROUP'
            && ($g['name'] ?? '') === GoogleContactsSetting::GROUP_NAME);

        $resource = $found['resourceName']
            ?? $this->send('post', '/contactGroups', ['contactGroup' => ['name' => GoogleContactsSetting::GROUP_NAME]])->json('resourceName');

        $this->settings->forceFill(['group_resource_name' => $resource])->save();

        return $resource;
    }

    /**
     * Crea varios contactos de una vez.
     *
     * @param  array<int, array{name: ?string, phone: string}>  $people
     * @return array<int, array> personas creadas, en el mismo orden
     */
    public function batchCreate(array $people): array
    {
        $group = $this->ensureGroup();
        $body = [
            'contacts' => array_map(fn ($p) => ['contactPerson' => self::person($p['name'], $p['phone'], $group)], array_values($people)),
            'readMask' => self::PERSON_FIELDS,
        ];

        return array_map(fn ($r) => $r['person'] ?? [], $this->send('post', '/people:batchCreateContacts', $body)->json('createdPeople') ?? []);
    }

    public function create(?string $name, string $phone): array
    {
        $group = $this->ensureGroup();

        return $this->send('post', '/people:createContact?personFields='.self::PERSON_FIELDS, self::person($name, $phone, $group))->json();
    }

    public function update(string $resourceName, string $etag, ?string $name, string $phone): array
    {
        $body = self::person($name, $phone) + ['etag' => $etag];

        return $this->send('patch', '/'.$resourceName.':updateContact?updatePersonFields=names,phoneNumbers&personFields='.self::PERSON_FIELDS, $body)->json();
    }

    public function get(string $resourceName): array
    {
        return $this->send('get', '/'.$resourceName, ['personFields' => self::PERSON_FIELDS])->json();
    }

    public function delete(string $resourceName): void
    {
        $this->send('delete', '/'.$resourceName.':deleteContact');
    }

    /**
     * Una página de contactos. Con syncToken trae solo lo que cambió desde entonces,
     * incluidos los borrados (metadata.deleted).
     *
     * @return array{connections: array, nextPageToken: ?string, nextSyncToken: ?string}
     */
    public function connections(?string $syncToken = null, ?string $pageToken = null): array
    {
        $query = array_filter([
            'personFields' => self::PERSON_FIELDS,
            'pageSize' => 1000,
            'requestSyncToken' => 'true',
            'syncToken' => $syncToken,
            'pageToken' => $pageToken,
        ]);
        $json = $this->send('get', '/people/me/connections', $query)->json();

        return [
            'connections' => $json['connections'] ?? [],
            'nextPageToken' => $json['nextPageToken'] ?? null,
            'nextSyncToken' => $json['nextSyncToken'] ?? null,
        ];
    }

    /** Nombre que muestra Google para una persona. */
    public static function nameOf(array $person): ?string
    {
        $n = $person['names'][0] ?? null;
        if (! $n) {
            return null;
        }
        $name = $n['unstructuredName'] ?? $n['displayName'] ?? trim(($n['givenName'] ?? '').' '.($n['familyName'] ?? ''));

        return filled($name) ? mb_substr(trim($name), 0, 100) : null;
    }

    public static function isDeleted(array $person): bool
    {
        return (bool) ($person['metadata']['deleted'] ?? false);
    }

    /** Cuerpo de una persona: nombre, celular y, al crearla, el grupo del CRM. */
    public static function person(?string $name, string $phone, ?string $group = null): array
    {
        $person = [
            'names' => filled($name) ? [['givenName' => $name, 'unstructuredName' => $name]] : [],
            'phoneNumbers' => [['value' => '+'.ltrim($phone, '+'), 'type' => 'mobile']],
        ];
        if ($group) {
            $person['memberships'] = [['contactGroupMembership' => ['contactGroupResourceName' => $group]]];
        }

        return $person;
    }

    /** Token de acceso vigente; lo renueva si vence en menos de un minuto. */
    public function accessToken(): string
    {
        $s = $this->settings;
        if ($s->access_token && $s->access_token_expires_at?->isAfter(now()->addMinute())) {
            return $s->access_token;
        }
        if (! $s->refresh_token) {
            throw new GoogleContactsException('La cuenta de Google no está conectada.', 401, 'invalid_grant');
        }

        $response = Http::asForm()->timeout(20)->post(self::TOKEN_URL, [
            'client_id' => config('services.google.client_id'),
            'client_secret' => config('services.google.client_secret'),
            'refresh_token' => $s->refresh_token,
            'grant_type' => 'refresh_token',
        ]);
        if ($response->failed()) {
            $reason = $response->json('error');
            throw new GoogleContactsException(
                $reason === 'invalid_grant' ? 'Google revocó el permiso. Vuelve a conectar la cuenta.' : 'No se pudo renovar el acceso a Google ('.$response->status().').',
                $response->status(), $reason,
            );
        }

        $s->forceFill([
            'access_token' => $response->json('access_token'),
            'access_token_expires_at' => now()->addSeconds((int) $response->json('expires_in', 3600)),
        ])->save();

        return $s->access_token;
    }

    private function http(): PendingRequest
    {
        return Http::withToken($this->accessToken())->acceptJson()->timeout(30);
    }

    private function send(string $method, string $path, array $data = []): Response
    {
        $url = self::BASE.$path;
        $response = match ($method) {
            'get' => $this->http()->get($url, $data),
            'delete' => $this->http()->delete($url),
            default => $this->http()->{$method}($url, $data),
        };

        if ($response->failed()) {
            $error = $response->json('error');
            $message = is_array($error) ? ($error['message'] ?? '') : (string) $error;
            $reason = is_array($error) ? ($error['status'] ?? null) : null;
            throw new GoogleContactsException(
                'Google respondió '.$response->status().($message ? ': '.mb_substr($message, 0, 200) : ''),
                $response->status(), $reason,
            );
        }

        return $response;
    }
}
