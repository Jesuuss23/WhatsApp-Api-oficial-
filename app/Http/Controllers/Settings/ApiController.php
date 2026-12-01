<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Models\ApiClient;
use App\Models\WebhookDelivery;
use App\Models\WebhookEndpoint;
use App\Services\Integrations\Webhooks;
use App\Support\Audit;
use App\Support\OutboundUrl;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

/**
 * Configuración → API e integraciones (solo Superadministrador): tokens de la
 * API pública con sus permisos y webhooks salientes firmados.
 */
class ApiController extends Controller
{
    public function index()
    {
        return Inertia::render('Settings/Api', [
            'clients' => ApiClient::with('tokens')->orderBy('name')->get()->map(fn (ApiClient $c) => [
                'id' => $c->id,
                'name' => $c->name,
                'description' => $c->description,
                'abilities' => $c->abilities,
                'is_active' => $c->is_active,
                'last_used_at' => $c->last_used_at?->toIso8601String(),
                'token' => ($t = $c->tokens->first()) ? [
                    'created_at' => $t->created_at?->toIso8601String(),
                    'expires_at' => $t->expires_at?->toIso8601String(),
                    'expired' => $t->expires_at?->isPast() ?? false,
                ] : null,
            ]),
            'endpoints' => WebhookEndpoint::orderBy('name')->get()->map(fn ($e) => [
                'id' => $e->id, 'name' => $e->name, 'url' => $e->url, 'events' => $e->events, 'is_active' => $e->is_active,
                'last_success_at' => $e->last_success_at?->toIso8601String(), 'last_failure_at' => $e->last_failure_at?->toIso8601String(),
                'last_error' => $e->last_error, 'consecutive_failures' => $e->consecutive_failures,
            ]),
            'deliveries' => WebhookDelivery::with('endpoint:id,name')->latest('id')->limit(30)->get()->map(fn ($d) => [
                'id' => $d->id, 'endpoint' => $d->endpoint?->name, 'event' => $d->event, 'status' => $d->status, 'attempts' => $d->attempts,
                'last_status' => $d->last_status, 'last_error' => $d->last_error, 'created_at' => $d->created_at->toIso8601String(),
                'next_attempt_at' => $d->next_attempt_at?->toIso8601String(),
            ]),
            'abilities' => ApiClient::ABILITIES,
            'events' => WebhookEndpoint::EVENTS,
            'baseUrl' => url('/api/v1'),
        ]);
    }

    // ----- Integraciones (tokens) -------------------------------------------

    public function storeClient(Request $request)
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'description' => ['nullable', 'string', 'max:255'],
            'abilities' => ['required', 'array', 'min:1'],
            'abilities.*' => [Rule::in(array_keys(ApiClient::ABILITIES))],
            'expires_in_days' => ['nullable', 'integer', 'min:1', 'max:730'],
        ], ['abilities.required' => 'Elige al menos un permiso.']);

        $client = ApiClient::create($data + ['created_by' => $request->user()->id]);
        $token = $client->issueToken($data['expires_in_days'] ?? null);
        Audit::log('api.client_created', $client, ['abilities' => implode(', ', $data['abilities'])]);

        return back()->with('secret', ['title' => "Token de «{$client->name}»", 'value' => $token])
            ->with('success', 'Integración creada. Copia el token ahora: no se volverá a mostrar.');
    }

    public function rotateToken(Request $request, ApiClient $client)
    {
        $data = $request->validate(['expires_in_days' => ['nullable', 'integer', 'min:1', 'max:730']]);
        $token = $client->issueToken($data['expires_in_days'] ?? null);
        Audit::log('api.token_rotated', $client);

        return back()->with('secret', ['title' => "Token nuevo de «{$client->name}»", 'value' => $token])
            ->with('success', 'El token anterior dejó de funcionar. Copia el nuevo ahora.');
    }

    public function toggleClient(ApiClient $client)
    {
        $client->update(['is_active' => ! $client->is_active]);
        Audit::log($client->is_active ? 'api.client_enabled' : 'api.client_disabled', $client);

        return back()->with('success', $client->is_active ? "«{$client->name}» puede volver a usar la API." : "«{$client->name}» ya no puede usar la API.");
    }

    public function destroyClient(ApiClient $client)
    {
        $client->tokens()->delete();
        $client->delete();
        Audit::log('api.client_deleted', $client);

        return back()->with('success', "Integración «{$client->name}» eliminada.");
    }

    // ----- Webhooks -------------------------------------------------------------

    private function validateWebhook(Request $request): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'url' => ['required', 'url:https,http', 'max:500'],
            'events' => ['required', 'array', 'min:1'],
            'events.*' => [Rule::in(array_keys(WebhookEndpoint::EVENTS))],
            'is_active' => ['sometimes', 'boolean'],
        ], ['events.required' => 'Elige al menos un evento.']);

        if ($problem = OutboundUrl::problem($data['url'], (bool) config('catalog.allow_private_hosts'))) {
            throw ValidationException::withMessages(['url' => $problem]);
        }

        return $data;
    }

    public function storeWebhook(Request $request)
    {
        $endpoint = WebhookEndpoint::create($this->validateWebhook($request));
        Audit::log('webhook.created', $endpoint, ['url' => $endpoint->url]);

        return back()->with('secret', ['title' => "Secreto para firmar «{$endpoint->name}»", 'value' => $endpoint->signing_secret])
            ->with('success', 'Webhook creado. Guarda el secreto para verificar las firmas: no se volverá a mostrar.');
    }

    public function updateWebhook(Request $request, WebhookEndpoint $endpoint)
    {
        $endpoint->update($this->validateWebhook($request));
        Audit::log('webhook.updated', $endpoint);

        return back()->with('success', 'Webhook guardado.');
    }

    public function rotateSecret(WebhookEndpoint $endpoint)
    {
        $endpoint->update(['signing_secret' => WebhookEndpoint::newSecret()]);
        Audit::log('webhook.secret_rotated', $endpoint);

        return back()->with('secret', ['title' => "Secreto nuevo de «{$endpoint->name}»", 'value' => $endpoint->signing_secret])
            ->with('success', 'Secreto cambiado: actualízalo en el otro sistema.');
    }

    public function testWebhook(WebhookEndpoint $endpoint, Webhooks $webhooks)
    {
        $result = $webhooks->test($endpoint);

        return back()->with($result['ok'] ? 'success' : 'error', $result['ok']
            ? "Prueba recibida: respondió {$result['status']} en {$result['ms']} ms."
            : 'La prueba falló: '.$result['error']);
    }

    public function destroyWebhook(WebhookEndpoint $endpoint)
    {
        $endpoint->delete();
        Audit::log('webhook.deleted', $endpoint);

        return back()->with('success', "Webhook «{$endpoint->name}» eliminado.");
    }

    public function retryDelivery(WebhookDelivery $delivery, Webhooks $webhooks)
    {
        $webhooks->retry($delivery);

        return back()->with('success', 'Reenvío en curso.');
    }
}
