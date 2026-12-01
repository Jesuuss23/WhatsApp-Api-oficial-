<?php

namespace App\Services\Orders;

use App\Jobs\DeliverOrderWebhookJob;
use App\Models\Order;
use App\Models\OrderSyncDelivery;
use App\Models\OrderSyncSetting;
use App\Services\Alerts\AlertService;
use App\Services\Catalog\RemoteJson;
use App\Support\OutboundUrl;
use Illuminate\Support\Str;

/**
 * Envía los pedidos al otro sistema por un webhook firmado (ver
 * docs/contrato-pedidos.md). Cada evento queda registrado con sus intentos;
 * si el otro sistema no responde, se reintenta con espera creciente y se avisa
 * al equipo.
 */
class OrderSync
{
    /** Espera antes de cada reintento, en minutos. 1 envío + 7 reintentos ≈ 5 h. */
    public const BACKOFF = [1, 2, 5, 15, 30, 60, 180];

    /** A partir de este intento fallido se alerta al equipo. */
    public const ALERT_AFTER = 3;

    public const TIMEOUT = 15;

    public function __construct(private AlertService $alerts) {}

    public static function maxAttempts(): int
    {
        return count(self::BACKOFF) + 1;
    }

    // ------------------------------------------------------------------
    // Eventos
    // ------------------------------------------------------------------

    public function orderCreated(Order $order): void
    {
        $settings = OrderSyncSetting::current();
        if ($settings->sends('order.created')) {
            $this->queue($order, 'order.created');
        }
    }

    public function orderStatusChanged(Order $order): void
    {
        $settings = OrderSyncSetting::current();
        if (! $settings->is_active || blank($settings->url)) {
            return;
        }

        if ($order->status === 'aprobado_delivery' && $settings->sends('order.confirmed') && ! $this->queued($order, 'order.confirmed')) {
            $this->queue($order, 'order.confirmed');
        }

        // Solo tiene sentido avisar la cancelación si el otro sistema ya conoce el pedido.
        if (in_array($order->status, StockService::RELEASE_STATUSES, true) && $settings->sends('order.cancelled')
            && $order->syncDeliveries()->where('event', '!=', 'order.cancelled')->exists()
            && ! $this->queued($order, 'order.cancelled')) {
            $this->queue($order, 'order.cancelled');
        }

        if ($settings->sends('order.status_changed')) {
            $this->queue($order, 'order.status_changed');
        }
    }

    public function queue(Order $order, string $event): OrderSyncDelivery
    {
        $uuid = (string) Str::uuid();
        $delivery = OrderSyncDelivery::create([
            'uuid' => $uuid,
            'order_id' => $order->id,
            'event' => $event,
            'payload' => self::payload($order, $event, $uuid),
            'status' => 'pending',
        ]);

        DeliverOrderWebhookJob::dispatch($delivery->id)->afterCommit();

        return $delivery;
    }

    private function queued(Order $order, string $event): bool
    {
        return OrderSyncDelivery::where('order_id', $order->id)->where('event', $event)->exists();
    }

    /** Lo que recibe el otro sistema. Se guarda tal cual para reintentar lo mismo. */
    public static function payload(Order $order, string $event, string $uuid): array
    {
        $order->loadMissing(['paymentMethod', 'seller']);
        $statuses = config('flows.order_statuses') + ['rechazado' => 'Rechazado'];
        $products = \App\Models\Product::whereIn('id', collect($order->items ?? [])->pluck('product_id')->filter()->all())
            ->get(['id', 'external_id'])->keyBy('id');

        return [
            'event' => $event,
            'delivery_id' => $uuid,
            'occurred_at' => now()->toIso8601String(),
            'order' => [
                'id' => $order->id,
                'external_id' => $order->external_ref,
                'status' => $order->status,
                'status_label' => $statuses[$order->status] ?? $order->status,
                'created_at' => $order->created_at?->toIso8601String(),
                'paid_at' => $order->paid_at?->toIso8601String(),
                'seller' => $order->seller_type === 'ia' ? 'ia' : 'asesor',
                'seller_name' => $order->seller?->nombre,
                'customer' => [
                    'name' => $order->client_name,
                    'phone' => $order->phone,
                    'address' => $order->address,
                    'district' => $order->district,
                    'reference' => $order->reference,
                ],
                'items' => collect($order->items ?? [])->map(fn ($l) => [
                    'product_id' => $l['product_id'] ?? null,
                    'sku' => isset($l['product_id']) ? $products[$l['product_id']]?->external_id : null,
                    'name' => $l['nombre'] ?? null,
                    'unit' => $l['unidad'] ?? null,
                    'quantity' => (float) ($l['cantidad'] ?? 0),
                    'unit_price' => (float) ($l['precio_unitario'] ?? 0),
                    'total' => (float) ($l['total_linea'] ?? 0),
                ])->values()->all(),
                'details' => $order->order_details,
                'currency' => 'PEN',
                'subtotal' => (float) $order->subtotal,
                'delivery_cost' => (float) $order->delivery_cost,
                'total' => (float) $order->total,
                'payment' => [
                    'method' => $order->paymentMethod?->title,
                    'type' => $order->paymentMethod?->type,
                    'paid' => $order->paid_at !== null,
                    'operation_number' => $order->operation_number,
                ],
                'notes' => $order->context,
                'chat_url' => $order->conversation_id ? route('chat.show', $order->conversation_id) : null,
            ],
        ];
    }

    // ------------------------------------------------------------------
    // Envío
    // ------------------------------------------------------------------

    public function deliver(OrderSyncDelivery $delivery): void
    {
        $settings = OrderSyncSetting::current();
        if (! $settings->is_active || blank($settings->url)) {
            $delivery->update(['status' => 'failed', 'next_attempt_at' => null, 'last_error' => 'La conexión con el otro sistema está apagada.']);

            return;
        }

        $result = $this->post($settings, $delivery->payload, $delivery->event, $delivery->uuid, $delivery->attempts + 1);
        $attempts = $delivery->attempts + 1;

        if ($result['ok']) {
            $delivery->update([
                'status' => 'sent', 'attempts' => $attempts, 'sent_at' => now(), 'next_attempt_at' => null,
                'last_status' => $result['status'], 'last_error' => null,
                'response_excerpt' => $result['body'], 'duration_ms' => $result['ms'],
            ]);
            $settings->forceFill(['last_success_at' => now(), 'last_error' => null, 'consecutive_failures' => 0])->save();
            $this->rememberExternalId($delivery, $result['json']);

            return;
        }

        $final = $attempts >= self::maxAttempts();
        $delivery->update([
            'status' => $final ? 'failed' : 'pending',
            'attempts' => $attempts,
            'next_attempt_at' => $final ? null : now()->addMinutes(self::BACKOFF[$attempts - 1]),
            'last_status' => $result['status'],
            'last_error' => $result['error'],
            'response_excerpt' => $result['body'],
            'duration_ms' => $result['ms'],
        ]);
        $settings->forceFill([
            'last_failure_at' => now(),
            'last_error' => $result['error'],
            'consecutive_failures' => $settings->consecutive_failures + 1,
        ])->save();

        if ($final || $attempts === self::ALERT_AFTER) {
            $this->alertFailure($delivery, $final, $result['error']);
        }
    }

    /** Reenvía los que tocan ahora. Devuelve cuántos se encolaron. */
    public function retryDue(): int
    {
        $ids = OrderSyncDelivery::where('status', 'pending')
            ->whereNotNull('next_attempt_at')
            ->where('next_attempt_at', '<=', now())
            ->orderBy('next_attempt_at')
            ->limit(100)
            ->pluck('id');

        foreach ($ids as $id) {
            // Plazo de gracia para que la cola lo tome sin que el próximo minuto lo repita.
            OrderSyncDelivery::whereKey($id)->update(['next_attempt_at' => now()->addMinutes(10)]);
            DeliverOrderWebhookJob::dispatch($id);
        }

        return $ids->count();
    }

    /** Reintento manual desde el panel: vuelve a empezar la serie. */
    public function retry(OrderSyncDelivery $delivery): void
    {
        $delivery->update(['status' => 'pending', 'attempts' => 0, 'next_attempt_at' => now()->addMinutes(10), 'last_error' => null]);
        DeliverOrderWebhookJob::dispatch($delivery->id);
    }

    /** Envío de prueba con un pedido de ejemplo; no se guarda. */
    public function test(OrderSyncSetting $settings): array
    {
        $order = Order::latest('id')->first() ?? new Order([
            'client_name' => 'Cliente de prueba', 'phone' => '51999999999', 'address' => 'Av. Ejemplo 123',
            'district' => 'Lima', 'status' => 'aprobado_delivery', 'total' => 0, 'subtotal' => 0, 'delivery_cost' => 0,
        ]);
        $uuid = (string) Str::uuid();
        $payload = self::payload($order, 'test', $uuid);
        $payload['test'] = true;

        return $this->post($settings, $payload, 'test', $uuid, 1);
    }

    /**
     * @return array{ok: bool, status: ?int, error: ?string, body: ?string, json: mixed, ms: int}
     */
    private function post(OrderSyncSetting $settings, array $payload, string $event, string $uuid, int $attempt): array
    {
        $started = microtime(true);
        $ms = fn () => (int) round((microtime(true) - $started) * 1000);
        $fail = fn (string $error, ?int $status = null, ?string $body = null) => [
            'ok' => false, 'status' => $status, 'error' => $error, 'body' => $body, 'json' => null, 'ms' => $ms(),
        ];

        if ($problem = OutboundUrl::problem((string) $settings->url, (bool) config('catalog.allow_private_hosts'))) {
            return $fail($problem);
        }

        $body = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $timestamp = (string) time();

        try {
            $response = RemoteJson::request($settings->auth_type, $settings->auth_header, $settings->auth_secret, self::TIMEOUT)
                ->withUserAgent('Pedidos-WhatsApp/1.0')
                ->withHeaders([
                    'X-Crm-Event' => $event,
                    'X-Crm-Delivery' => $uuid,
                    'X-Crm-Attempt' => (string) $attempt,
                    'X-Crm-Timestamp' => $timestamp,
                    'X-Crm-Signature' => $settings->sign($timestamp, $body),
                ])
                ->withOptions(OutboundUrl::pin((string) $settings->url))
                ->withBody($body, 'application/json')
                ->post($settings->url);
        } catch (\Illuminate\Http\Client\ConnectionException $e) {
            $host = parse_url((string) $settings->url, PHP_URL_HOST) ?: 'el servidor';

            return $fail(str_contains(strtolower($e->getMessage()), 'timed out')
                ? "{$host} tardó más de ".self::TIMEOUT.' s en responder.'
                : "No se pudo conectar con {$host}.");
        } catch (\Throwable $e) {
            return $fail('Sin respuesta del servidor: '.Str::limit($e->getMessage(), 160));
        }

        $excerpt = Str::limit((string) $response->body(), 1000);
        if (! $response->successful()) {
            return $fail("El otro sistema respondió {$response->status()}.", $response->status(), $excerpt);
        }

        return ['ok' => true, 'status' => $response->status(), 'error' => null, 'body' => $excerpt, 'json' => $response->json(), 'ms' => $ms()];
    }

    /** Si el otro sistema responde con su número de pedido, se guarda. */
    private function rememberExternalId(OrderSyncDelivery $delivery, mixed $json): void
    {
        $id = is_array($json) ? ($json['external_id'] ?? $json['id'] ?? null) : null;
        if (! $delivery->order_id || ! is_scalar($id) || trim((string) $id) === '') {
            return;
        }

        Order::withoutEvents(fn () => Order::whereKey($delivery->order_id)
            ->whereNull('external_ref')
            ->update(['external_ref' => Str::limit(trim((string) $id), 100, '')]));
    }

    private function alertFailure(OrderSyncDelivery $delivery, bool $final, ?string $error): void
    {
        $order = $delivery->order_id ? "Pedido #{$delivery->order_id}" : 'Un pedido';
        $this->alerts->send(
            'order_sync_failed',
            $final ? "{$order} no llegó a tu otro sistema" : 'Tu otro sistema no está recibiendo pedidos',
            $final
                ? 'Se intentó '.self::maxAttempts()." veces. Último error: {$error} Puedes reenviarlo desde Configuración → Sistema de pedidos."
                : "{$order} falló ".self::ALERT_AFTER." veces seguidas ({$error}). Se sigue reintentando solo.",
            [
                'url' => route('order-sync.edit', [], false),
                'data' => ['order_id' => $delivery->order_id, 'delivery_id' => $delivery->id],
                'throttle_key' => $final ? "final-{$delivery->id}" : 'retrying',
                'throttle_minutes' => $final ? 1440 : 60,
            ],
        );
    }
}
