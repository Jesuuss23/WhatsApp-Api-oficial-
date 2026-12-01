<?php

namespace Tests\Feature\Orders;

use App\Models\Contact;
use App\Models\ContactNote;
use App\Models\Conversation;
use App\Models\CustomerMessageSetting;
use App\Models\DeliveryZone;
use App\Models\Message;
use App\Models\Order;
use App\Models\OrderSyncDelivery;
use App\Models\OrderSyncSetting;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\StockReservation;
use App\Models\User;
use App\Services\Ai\AiToolbox;
use App\Services\Ai\TurnContext;
use App\Services\Orders\InsufficientStock;
use App\Services\Orders\OrderSync;
use App\Services\Orders\StockService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class OrderSyncTest extends TestCase
{
    use RefreshDatabase;

    private const URL = 'https://erp.granja.pe/api/pedidos';

    private Product $cuy;

    private PaymentMethod $yape;

    /** Respuestas que dará el «otro sistema», en orden. */
    private array $erpReplies = [];

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'catalog.allow_private_hosts' => true, // el dominio de prueba no resuelve
            'services.whatsapp.token' => 'token-de-prueba-largo',
            'services.whatsapp.phone_number_id' => '123',
        ]);

        Http::fake([
            'erp.granja.pe/*' => function () {
                $next = array_shift($this->erpReplies) ?? ['body' => ['ok' => true], 'status' => 200];

                return $next === 'timeout'
                    ? throw new \Illuminate\Http\Client\ConnectionException('cURL error 28: Operation timed out')
                    : Http::response($next['body'], $next['status']);
            },
            'graph.facebook.com/*' => fn () => Http::response(['messages' => [['id' => 'wamid.'.uniqid('', true)]]]),
        ]);

        $this->cuy = Product::create(['nombre' => 'Cuy entero', 'unidad' => 'unidad', 'precio' => 45, 'activo' => true, 'stock' => 3]);
        $this->yape = PaymentMethod::create(['type' => 'yape', 'title' => 'Yape', 'account_number' => '902235011', 'qr_image' => 'q.png', 'is_active' => true]);
        DeliveryZone::create(['zone_name' => 'Este', 'districts' => ['SJL'], 'cost' => 5, 'estimated_time' => 'Hoy', 'is_active' => true]);
    }

    // ------------------------------------------------------------------
    // Ayudantes
    // ------------------------------------------------------------------

    private function connect(array $events = ['order.confirmed', 'order.cancelled'], int $reserve = 120): OrderSyncSetting
    {
        $settings = OrderSyncSetting::current();
        $settings->update(['is_active' => true, 'url' => self::URL, 'events' => $events, 'reserve_minutes' => $reserve]);

        return $settings->fresh();
    }

    private function conversation(string $phone = '51911111111'): Conversation
    {
        $contact = Contact::create(['whatsapp_id' => $phone, 'nombre_whatsapp' => 'Rosa Pérez']);

        return Conversation::create(['contact_id' => $contact->id, 'estado' => 'bot']);
    }

    private function order(array $attrs = []): Order
    {
        $conversation = $this->conversation('519'.random_int(10000000, 99999999));

        return Order::create(array_merge([
            'conversation_id' => $conversation->id,
            'contact_id' => $conversation->contact_id,
            'seller_type' => 'ia',
            'client_name' => 'Rosa Pérez',
            'phone' => '51911111111',
            'address' => 'Av. El Bosque 1182',
            'district' => 'SJL',
            'order_details' => '2 Cuy entero',
            'items' => [['product_id' => $this->cuy->id, 'nombre' => 'Cuy entero', 'unidad' => 'unidad', 'cantidad' => 2, 'precio_unitario' => 45, 'total_linea' => 90]],
            'subtotal' => 90,
            'delivery_cost' => 5,
            'total' => 95,
            'payment_method_id' => $this->yape->id,
            'status' => 'pendiente_pago',
        ], $attrs));
    }

    private function erpRequests(): array
    {
        return Http::recorded(fn (Request $r) => str_contains($r->url(), 'erp.granja.pe'))->map(fn ($pair) => $pair[0])->values()->all();
    }

    private function registerViaAi(Conversation $conversation, int $qty): array
    {
        $ctx = new TurnContext($conversation, contactPhone: $conversation->contact->whatsapp_id);

        return app(AiToolbox::class)->execute('registrar_pedido', [
            'nombre' => 'Cliente', 'direccion' => 'Calle 1', 'distrito' => 'SJL',
            'payment_method_id' => $this->yape->id,
            'items' => [['product_id' => $this->cuy->id, 'cantidad' => $qty]],
        ], $ctx);
    }

    private function signedInbound(array $payload, ?string $secret = null, ?int $ts = null)
    {
        $body = json_encode($payload);
        $ts = (string) ($ts ?? time());
        $sig = 'sha256='.hash_hmac('sha256', $ts.'.'.$body, $secret ?? OrderSyncSetting::current()->signing_secret);

        return $this->call('POST', '/webhook/orders', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_CRM_TIMESTAMP' => $ts,
            'HTTP_X_CRM_SIGNATURE' => $sig,
        ], $body);
    }

    // ------------------------------------------------------------------
    // Pedidos de ida
    // ------------------------------------------------------------------

    public function test_confirmed_order_is_sent_signed_with_items_and_external_id_is_saved(): void
    {
        $settings = $this->connect();
        $this->cuy->update(['external_id' => 'SKU-001']);
        $this->erpReplies = [['body' => ['external_id' => 'V-889'], 'status' => 201]];
        $order = $this->order();

        $this->assertSame([], $this->erpRequests(), 'Un pedido sin pagar no se envía con la configuración por defecto.');

        $order->update(['status' => 'aprobado_delivery', 'paid_at' => now()]);

        $requests = $this->erpRequests();
        $this->assertCount(1, $requests);
        $request = $requests[0];
        $this->assertSame('order.confirmed', $request->header('X-Crm-Event')[0]);
        $ts = $request->header('X-Crm-Timestamp')[0];
        $this->assertSame('sha256='.hash_hmac('sha256', $ts.'.'.$request->body(), $settings->signing_secret), $request->header('X-Crm-Signature')[0]);

        $payload = json_decode($request->body(), true);
        $this->assertSame($order->id, $payload['order']['id']);
        $this->assertSame('SKU-001', $payload['order']['items'][0]['sku']);
        $this->assertEquals(2, $payload['order']['items'][0]['quantity']);
        $this->assertEquals(95, $payload['order']['total']);
        $this->assertTrue($payload['order']['payment']['paid']);
        $this->assertSame($request->header('X-Crm-Delivery')[0], $payload['delivery_id']);

        $delivery = OrderSyncDelivery::sole();
        $this->assertSame('sent', $delivery->status);
        $this->assertSame(201, $delivery->last_status);
        $this->assertSame('V-889', $order->fresh()->external_ref);

        // Pasar a «en ruta» no reenvía la confirmación.
        $order->update(['status' => 'en_ruta']);
        $this->assertCount(1, $this->erpRequests());
    }

    public function test_failures_are_retried_with_backoff_and_alert_the_team(): void
    {
        $this->connect();
        $supervisor = User::factory()->role('Supervisor')->create();
        $this->erpReplies = [['body' => ['error' => 'caído'], 'status' => 503], 'timeout', ['body' => '', 'status' => 500]];
        $order = $this->order();
        $order->update(['status' => 'aprobado_delivery']);

        $delivery = OrderSyncDelivery::sole();
        $this->assertSame('pending', $delivery->status);
        $this->assertSame(1, $delivery->attempts);
        $this->assertSame('El otro sistema respondió 503.', $delivery->last_error);
        $this->assertTrue($delivery->next_attempt_at->between(now()->addSeconds(50), now()->addSeconds(70)));

        // Todavía no toca.
        $this->assertSame(0, app(OrderSync::class)->retryDue());

        $this->travel(2)->minutes();
        $this->artisan('orders:tick')->assertSuccessful();
        $delivery->refresh();
        $this->assertSame(2, $delivery->attempts);
        $this->assertStringContainsString('tardó más de', $delivery->last_error);
        $this->assertSame(0, $supervisor->notifications()->where('data->alert_type', 'order_sync_failed')->count());

        $this->travel(3)->minutes();
        $this->artisan('orders:tick')->assertSuccessful();
        $this->assertSame(3, $delivery->fresh()->attempts);
        $this->assertSame(1, $supervisor->notifications()->where('data->alert_type', 'order_sync_failed')->count(), 'Al tercer fallo se alerta.');
        $this->assertSame(3, OrderSyncSetting::current()->consecutive_failures);

        // Vuelve el sistema: el siguiente reintento llega y se limpia el contador.
        $this->travel(6)->minutes();
        $this->artisan('orders:tick')->assertSuccessful();
        $this->assertSame('sent', $delivery->fresh()->status);
        $this->assertSame(0, OrderSyncSetting::current()->consecutive_failures);
        $this->assertSame(4, $delivery->fresh()->attempts);
        $this->assertSame(
            collect($this->erpRequests())->map(fn ($r) => $r->header('X-Crm-Delivery')[0])->unique()->count(),
            1,
            'Cada reintento usa el mismo identificador para que el otro sistema no duplique.',
        );
    }

    public function test_delivery_fails_after_max_attempts_and_can_be_resent_from_panel(): void
    {
        $this->connect();
        $admin = User::factory()->admin()->create();
        $this->erpReplies = array_fill(0, OrderSync::maxAttempts(), ['body' => 'no', 'status' => 500]);
        $order = $this->order();
        $order->update(['status' => 'aprobado_delivery']);

        foreach (OrderSync::BACKOFF as $minutes) {
            $this->travel($minutes + 1)->minutes();
            app(OrderSync::class)->retryDue();
        }

        $delivery = OrderSyncDelivery::sole();
        $this->assertSame('failed', $delivery->status);
        $this->assertSame(OrderSync::maxAttempts(), $delivery->attempts);
        $this->assertNull($delivery->next_attempt_at);
        $this->assertSame(1, $admin->notifications()->where('data->alert_type', 'order_sync_failed')->where('data->title', "Pedido #{$order->id} no llegó a tu otro sistema")->count());

        $this->actingAs($admin)->post(route('order-sync.retry', $delivery))->assertRedirect();
        $this->assertSame('sent', $delivery->fresh()->status);
    }

    public function test_cancellation_is_sent_only_when_the_other_system_knew_the_order(): void
    {
        $this->connect();
        $unknown = $this->order();
        $unknown->update(['status' => 'cancelado']);
        $this->assertSame(0, OrderSyncDelivery::count());

        $known = $this->order();
        $known->update(['status' => 'aprobado_delivery']);
        $known->update(['status' => 'cancelado']);

        $this->assertSame(['order.confirmed', 'order.cancelled'], OrderSyncDelivery::orderBy('id')->pluck('event')->all());
    }

    public function test_nothing_is_sent_when_disabled_and_created_event_is_optional(): void
    {
        $this->order()->update(['status' => 'aprobado_delivery']);
        $this->assertSame(0, OrderSyncDelivery::count());

        $this->connect(['order.created', 'order.status_changed']);
        $order = $this->order();
        $order->update(['status' => 'pago_revision']);

        $this->assertSame(['order.created', 'order.status_changed'], OrderSyncDelivery::orderBy('id')->pluck('event')->all());
    }

    public function test_internal_urls_are_rejected(): void
    {
        config(['catalog.allow_private_hosts' => false]);
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)->put(route('order-sync.update'), [
            'is_active' => true, 'url' => 'http://127.0.0.1/pedidos', 'auth_type' => 'none',
            'events' => ['order.confirmed'], 'reserve_minutes' => 60,
        ])->assertSessionHasErrors('url');

        $this->actingAs($admin)->put(route('order-sync.update'), [
            'is_active' => true, 'url' => 'https://93.184.215.14/pedidos', 'auth_type' => 'bearer', 'auth_secret' => 'tok',
            'events' => ['order.confirmed'], 'reserve_minutes' => 60,
        ])->assertSessionHasNoErrors();

        $settings = OrderSyncSetting::current();
        $this->assertSame('tok', $settings->auth_secret);
        $this->assertSame(['order.confirmed'], $settings->enabledEvents());
    }

    public function test_panel_test_sends_a_sample_and_reports_the_answer(): void
    {
        $this->connect();
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)->postJson(route('order-sync.test'))
            ->assertOk()
            ->assertJsonPath('ok', true);

        $payload = json_decode($this->erpRequests()[0]->body(), true);
        $this->assertSame('test', $payload['event']);
        $this->assertTrue($payload['test']);
        $this->assertSame(0, OrderSyncDelivery::count());
    }

    public function test_settings_page_and_secret_require_permission(): void
    {
        $this->actingAs(User::factory()->role('Asesor')->create())->get(route('order-sync.edit'))->assertForbidden();

        $admin = User::factory()->admin()->create();
        $this->connect();
        $this->order()->update(['status' => 'aprobado_delivery']);

        $this->actingAs($admin)->get(route('order-sync.edit'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->component('Settings/OrderSync')
                ->where('stats.sent', 1)
                ->has('deliveries.data', 1)
                ->missing('settings.signing_secret'));

        $this->actingAs($admin)->postJson(route('order-sync.reveal-secret'))
            ->assertOk()
            ->assertJsonPath('secret', OrderSyncSetting::current()->signing_secret);
    }

    // ------------------------------------------------------------------
    // Reserva de stock
    // ------------------------------------------------------------------

    public function test_two_customers_cannot_buy_the_same_last_units(): void
    {
        $first = $this->registerViaAi($this->conversation('51900000001'), 2);
        $this->assertArrayNotHasKey('error', $first);
        $this->assertEquals(2, StockReservation::sole()->quantity);

        // Quedan 3 en stock pero 2 están apartadas: la IA solo ve 1.
        $this->assertSame(1.0, StockService::available($this->cuy->fresh()));

        $second = $this->registerViaAi($this->conversation('51900000002'), 2);
        $this->assertStringContainsString('Solo hay 1', $second['error']);
        $this->assertSame(1, Order::count());

        $third = $this->registerViaAi($this->conversation('51900000003'), 1);
        $this->assertArrayNotHasKey('error', $third);
        $this->assertSame(0.0, StockService::available($this->cuy->fresh()));
    }

    public function test_reserve_rechecks_inside_the_transaction(): void
    {
        // Simula la carrera: la cotización vio stock, pero otro pedido apartó antes de guardar.
        $other = $this->order(['items' => [['product_id' => $this->cuy->id, 'cantidad' => 3]]]);
        app(StockService::class)->reserve($other, $other->items);

        $mine = $this->order();
        $this->expectException(InsufficientStock::class);
        $this->expectExceptionMessage('se acaba de agotar');
        app(StockService::class)->reserve($mine, $mine->items);
    }

    public function test_updating_my_own_pending_order_does_not_count_my_reservation(): void
    {
        $conversation = $this->conversation();
        $this->registerViaAi($conversation, 2);
        $again = $this->registerViaAi($conversation, 3);

        $this->assertArrayNotHasKey('error', $again);
        $this->assertSame(1, Order::count());
        $this->assertEquals(3, StockReservation::sole()->quantity);
    }

    public function test_reservation_expires_for_unpaid_orders_and_holds_while_payment_is_reviewed(): void
    {
        $this->connect(reserve: 30);
        $unpaid = $this->order();
        app(StockService::class)->reserve($unpaid, $unpaid->items);
        $this->assertSame(1.0, StockService::available($this->cuy->fresh()));

        $this->travel(31)->minutes();
        $this->assertSame(3.0, StockService::available($this->cuy->fresh()), 'La reserva vencida ya no cuenta.');
        $this->artisan('orders:tick')->assertSuccessful();
        $this->assertSame(0, StockReservation::count());

        $reviewed = $this->order();
        app(StockService::class)->reserve($reviewed, $reviewed->items);
        $reviewed->update(['status' => 'pago_revision']);
        $this->travel(5)->hours();
        $this->assertSame(1.0, StockService::available($this->cuy->fresh()), 'Con pago por validar se aparta hasta que el asesor decide.');
    }

    public function test_confirming_discounts_stock_once_and_cancelling_returns_it(): void
    {
        $order = $this->order();
        app(StockService::class)->reserve($order, $order->items);

        $order->update(['status' => 'aprobado_delivery']);
        $this->assertEquals(1, $this->cuy->fresh()->stock);
        $this->assertSame(0, StockReservation::count());
        $this->assertNotNull($order->fresh()->stock_committed_at);

        $order->update(['status' => 'en_ruta']);
        $order->update(['status' => 'entregado']);
        $this->assertEquals(1, $this->cuy->fresh()->stock, 'Se descuenta una sola vez.');

        $order->update(['status' => 'cancelado']);
        $this->assertEquals(3, $this->cuy->fresh()->stock);
        $this->assertNull($order->fresh()->stock_committed_at);
    }

    public function test_cancelling_an_unpaid_order_frees_the_units(): void
    {
        $order = $this->order();
        app(StockService::class)->reserve($order, $order->items);
        $order->update(['status' => 'cancelado']);

        $this->assertSame(0, StockReservation::count());
        $this->assertEquals(3, $this->cuy->fresh()->stock);
    }

    public function test_products_without_stock_control_are_never_blocked(): void
    {
        $this->cuy->update(['stock' => null]);
        $order = $this->order(['items' => [['product_id' => $this->cuy->id, 'cantidad' => 500]]]);
        app(StockService::class)->reserve($order, $order->items);

        $this->assertSame(0, StockReservation::count());
        $this->assertNull(StockService::available($this->cuy->fresh()));
    }

    // ------------------------------------------------------------------
    // Estado de vuelta
    // ------------------------------------------------------------------

    public function test_inbound_status_is_saved_shown_and_notifies_the_customer(): void
    {
        $this->connect();
        $settings = CustomerMessageSetting::current();
        $events = $settings->resolved();
        $events['order_preparing']['enabled'] = true;
        $settings->update(['events' => $events]);

        $order = $this->order(['status' => 'aprobado_delivery']);
        Message::create([
            'conversation_id' => $order->conversation_id, 'contact_id' => $order->contact_id, 'direccion' => 'incoming',
            'tipo' => 'text', 'estado' => 'read', 'texto_cuerpo' => 'gracias',
        ]);

        $this->signedInbound(['event' => 'order.status', 'order_id' => $order->id, 'status' => 'preparando', 'note' => 'Sale a las 5', 'external_id' => 'V-1'])
            ->assertOk()
            ->assertJson(['ok' => true, 'changed' => true]);

        $order->refresh();
        $this->assertSame('preparando', $order->fulfillment_status);
        $this->assertSame('Sale a las 5', $order->fulfillment_note);
        $this->assertSame('V-1', $order->external_ref);
        $this->assertArrayHasKey('order_preparing', $order->notified);
        $this->assertStringContainsString('Preparando', ContactNote::sole()->body);
        $this->assertSame(1, Message::where('origin', 'notice')->count());

        // Repetir el aviso es seguro.
        $this->signedInbound(['event' => 'order.status', 'external_id' => 'V-1', 'status' => 'preparando'])
            ->assertOk()->assertJson(['changed' => false]);
        $this->assertSame(1, Message::where('origin', 'notice')->count());
        $this->assertSame(1, ContactNote::count());
    }

    public function test_inbound_cancel_alerts_the_team_without_cancelling(): void
    {
        $this->connect();
        $supervisor = User::factory()->role('Supervisor')->create();
        $order = $this->order(['status' => 'aprobado_delivery']);

        $this->signedInbound(['event' => 'order.status', 'order_id' => $order->id, 'status' => 'cancelado', 'note' => 'Sin stock'])->assertOk();

        $this->assertSame('aprobado_delivery', $order->fresh()->status);
        $this->assertSame(1, $supervisor->notifications()->where('data->alert_type', 'order_external_cancelled')->count());
    }

    public function test_inbound_rejects_bad_signatures_unknown_orders_and_statuses(): void
    {
        $order = $this->order();
        $payload = ['event' => 'order.status', 'order_id' => $order->id, 'status' => 'preparando'];

        $this->signedInbound($payload)->assertNotFound(); // conexión apagada

        $this->connect();
        $this->signedInbound($payload, 'otro-secreto')->assertUnauthorized();
        $this->signedInbound($payload, null, time() - 600)->assertUnauthorized();
        $this->signedInbound(['event' => 'otro'] + $payload)->assertStatus(422);
        $this->signedInbound(['status' => 'volando'] + $payload)->assertStatus(422);
        $this->signedInbound(['order_id' => 999999] + $payload)->assertNotFound();
        $this->signedInbound(['event' => 'order.status', 'external_id' => 'NO-EXISTE', 'status' => 'listo'])->assertNotFound();
    }
}
