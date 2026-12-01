<?php

namespace App\Services\Integrations;

use App\Jobs\DeliverWebhookJob;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\Order;
use App\Models\WebhookDelivery;
use App\Models\WebhookEndpoint;
use App\Services\Orders\OrderSync;
use App\Support\Api\ApiPresenter;
use App\Support\OutboundUrl;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * Webhooks salientes: cada evento se guarda con su cuerpo exacto, se firma
 * con el secreto de cada destino (misma fórmula que la integración de
 * pedidos) y se reintenta con espera creciente si el otro sistema no responde.
 */
class Webhooks
{
    public const TIMEOUT = 10;

    // ----- Eventos del CRM ------------------------------------------------

    public function messageReceived(Message $message): void
    {
        $this->emit('message.received', fn () => ['message' => ApiPresenter::message($message), 'contact' => $message->contact ? ApiPresenter::contact($message->contact) : null]);
    }

    public function contactCreated(Contact $contact): void
    {
        $this->emit('contact.created', fn () => ['contact' => ApiPresenter::contact($contact)]);
    }

    public function conversationClosed(Conversation $conversation): void
    {
        $this->emit('conversation.closed', fn () => ['conversation' => ApiPresenter::conversation($conversation->loadMissing('contact'))]);
    }

    public function orderCreated(Order $order): void
    {
        $this->emit('order.created', fn () => ['order' => ApiPresenter::order($order)]);
    }

    public function orderStatusChanged(Order $order): void
    {
        $this->emit('order.status_changed', fn () => ['order' => ApiPresenter::order($order), 'previous_status' => $order->getPrevious()['status'] ?? null]);
    }

    /**
     * Encola el evento para cada destino activo que lo pidió. Sin destinos no
     * hace ni una consulta (la lista se guarda en caché).
     *
     * @param  callable(): array  $data
     */
    public function emit(string $event, callable $data): int
    {
        $endpoints = collect($this->activeEndpoints())->filter(fn ($e) => in_array($event, $e['events'] ?? [], true));
        if ($endpoints->isEmpty()) {
            return 0;
        }

        $body = $data();
        foreach ($endpoints as $endpoint) {
            $uuid = (string) Str::uuid();
            $delivery = WebhookDelivery::create([
                'uuid' => $uuid,
                'webhook_endpoint_id' => $endpoint['id'],
                'event' => $event,
                'payload' => ['event' => $event, 'delivery_id' => $uuid, 'occurred_at' => now()->toIso8601String(), 'data' => $body],
                'status' => 'pending',
            ]);
            DeliverWebhookJob::dispatch($delivery->id)->afterCommit();
        }

        return $endpoints->count();
    }

    /** @return list<array{id: int, events: list<string>}> */
    public function activeEndpoints(): array
    {
        return Cache::rememberForever(WebhookEndpoint::CACHE_KEY, fn () => WebhookEndpoint::where('is_active', true)
            ->get(['id', 'events'])->map(fn ($e) => ['id' => $e->id, 'events' => $e->events ?? []])->all());
    }

    // ----- Envío -------------------------------------------------------------

    public function deliver(WebhookDelivery $delivery): void
    {
        $endpoint = $delivery->endpoint;
        if (! $endpoint || ! $endpoint->is_active) {
            $delivery->update(['status' => 'failed', 'next_attempt_at' => null, 'last_error' => 'El destino está apagado o se eliminó.']);

            return;
        }

        $attempts = $delivery->attempts + 1;
        $result = $this->post($endpoint, $delivery->payload, $delivery->event, $delivery->uuid, $attempts);

        if ($result['ok']) {
            $delivery->update(['status' => 'sent', 'attempts' => $attempts, 'sent_at' => now(), 'next_attempt_at' => null,
                'last_status' => $result['status'], 'last_error' => null, 'response_excerpt' => $result['body'], 'duration_ms' => $result['ms']]);
            $endpoint->forceFill(['last_success_at' => now(), 'last_error' => null, 'consecutive_failures' => 0])->saveQuietly();

            return;
        }

        $final = $attempts >= OrderSync::maxAttempts();
        $delivery->update([
            'status' => $final ? 'failed' : 'pending',
            'attempts' => $attempts,
            'next_attempt_at' => $final ? null : now()->addMinutes(OrderSync::BACKOFF[$attempts - 1]),
            'last_status' => $result['status'], 'last_error' => $result['error'],
            'response_excerpt' => $result['body'], 'duration_ms' => $result['ms'],
        ]);
        $endpoint->forceFill(['last_failure_at' => now(), 'last_error' => $result['error'], 'consecutive_failures' => $endpoint->consecutive_failures + 1])->saveQuietly();
    }

    public function retryDue(): int
    {
        $ids = WebhookDelivery::where('status', 'pending')->whereNotNull('next_attempt_at')
            ->where('next_attempt_at', '<=', now())->orderBy('next_attempt_at')->limit(100)->pluck('id');

        foreach ($ids as $id) {
            WebhookDelivery::whereKey($id)->update(['next_attempt_at' => now()->addMinutes(10)]);
            DeliverWebhookJob::dispatch($id);
        }

        return $ids->count();
    }

    public function retry(WebhookDelivery $delivery): void
    {
        $delivery->update(['status' => 'pending', 'attempts' => 0, 'next_attempt_at' => now()->addMinutes(10), 'last_error' => null]);
        DeliverWebhookJob::dispatch($delivery->id);
    }

    /** Envío de prueba («ping»); no se guarda. */
    public function test(WebhookEndpoint $endpoint): array
    {
        $uuid = (string) Str::uuid();

        return $this->post($endpoint, ['event' => 'ping', 'delivery_id' => $uuid, 'occurred_at' => now()->toIso8601String(), 'data' => ['test' => true]], 'ping', $uuid, 1);
    }

    /** @return array{ok: bool, status: ?int, error: ?string, body: ?string, ms: int} */
    private function post(WebhookEndpoint $endpoint, array $payload, string $event, string $uuid, int $attempt): array
    {
        $started = microtime(true);
        $ms = fn () => (int) round((microtime(true) - $started) * 1000);
        $fail = fn (string $error, ?int $status = null, ?string $body = null) => ['ok' => false, 'status' => $status, 'error' => $error, 'body' => $body, 'ms' => $ms()];

        if ($problem = OutboundUrl::problem($endpoint->url, (bool) config('catalog.allow_private_hosts'))) {
            return $fail($problem);
        }

        $body = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $timestamp = (string) time();

        try {
            $response = Http::timeout(self::TIMEOUT)->withUserAgent('CRM-Webhooks/1.0')
                ->withHeaders([
                    'X-Crm-Event' => $event,
                    'X-Crm-Delivery' => $uuid,
                    'X-Crm-Attempt' => (string) $attempt,
                    'X-Crm-Timestamp' => $timestamp,
                    'X-Crm-Signature' => $endpoint->sign($timestamp, $body),
                ])
                ->withOptions(OutboundUrl::pin($endpoint->url))
                ->withBody($body, 'application/json')
                ->post($endpoint->url);
        } catch (\Illuminate\Http\Client\ConnectionException $e) {
            $host = parse_url($endpoint->url, PHP_URL_HOST) ?: 'el servidor';

            return $fail(str_contains(strtolower($e->getMessage()), 'timed out') ? "{$host} tardó más de ".self::TIMEOUT.' s en responder.' : "No se pudo conectar con {$host}.");
        } catch (\Throwable $e) {
            return $fail('Sin respuesta del servidor: '.Str::limit($e->getMessage(), 160));
        }

        $excerpt = Str::limit((string) $response->body(), 1000);

        return $response->successful()
            ? ['ok' => true, 'status' => $response->status(), 'error' => null, 'body' => $excerpt, 'ms' => $ms()]
            : $fail("El otro sistema respondió {$response->status()}.", $response->status(), $excerpt);
    }
}
