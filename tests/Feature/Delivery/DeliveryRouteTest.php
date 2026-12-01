<?php

namespace Tests\Feature\Delivery;

use App\Models\CashSettlement;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\DeliverySetting;
use App\Models\Message;
use App\Models\MessageLocation;
use App\Models\Order;
use App\Models\PaymentMethod;
use App\Models\User;
use App\Services\Delivery\CashBook;
use App\Services\Delivery\DeliveryRoute;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Plan 13: ruta sugerida, entregas sin señal y caja del día del repartidor.
 */
class DeliveryRouteTest extends TestCase
{
    use RefreshDatabase;

    private User $courier;

    private PaymentMethod $cash;

    private PaymentMethod $yape;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        Http::fake(['*' => Http::response(['messages' => [['id' => 'wamid.x']]])]);

        $this->courier = User::factory()->role('Repartidor')->create(['name' => 'Luis', 'nombre' => 'Luis']);
        $this->cash = PaymentMethod::create(['type' => 'contra_entrega', 'title' => 'Contra entrega', 'is_active' => true]);
        $this->yape = PaymentMethod::create(['type' => 'yape', 'title' => 'Yape', 'account_number' => '900', 'qr_image' => 'q.png', 'is_active' => true]);
    }

    private function order(array $attrs = []): Order
    {
        $contact = Contact::create(['whatsapp_id' => '519'.random_int(10000000, 99999999), 'nombre_whatsapp' => 'Cliente']);
        $conversation = Conversation::create(['contact_id' => $contact->id, 'estado' => 'bot']);

        return Order::create(array_merge([
            'conversation_id' => $conversation->id,
            'contact_id' => $contact->id,
            'seller_type' => 'ia',
            'client_name' => 'Cliente',
            'phone' => $contact->whatsapp_id,
            'address' => 'Av. Siempre Viva 123',
            'district' => 'Miraflores',
            'order_details' => '1 Cuy',
            'subtotal' => 45,
            'delivery_cost' => 5,
            'total' => 50,
            'payment_method_id' => $this->yape->id,
            'status' => 'en_ruta',
            'repartidor_id' => $this->courier->id,
        ], $attrs));
    }

    private function photo(): UploadedFile
    {
        return UploadedFile::fake()->image('entrega.jpg', 400, 300);
    }

    // ------------------------------------------------------------------
    // Ubicación
    // ------------------------------------------------------------------

    public function test_reads_coordinates_from_maps_links_and_plain_text(): void
    {
        $this->assertSame([-12.1211, -77.0297, 'enlace'], DeliveryRoute::fromText('https://www.google.com/maps/place/Casa/@-12.1211,-77.0297,17z'));
        $this->assertSame([-12.05, -77.04, 'enlace'], DeliveryRoute::fromText('https://maps.google.com/?q=-12.05,-77.04'));
        $this->assertSame([-12.0901, -77.0203, 'enlace'], DeliveryRoute::fromText('…!3d-12.0901!4d-77.0203'));
        $this->assertSame([-12.0464, -77.0428, 'enlace'], DeliveryRoute::fromText('Jr. Lampa, -12.0464, -77.0428'));
        $this->assertNull(DeliveryRoute::fromText('Av. Arequipa 1234'));
        $this->assertNull(DeliveryRoute::fromText('@40.7128,-74.0060'), 'fuera del Perú');
    }

    public function test_district_table_understands_common_names(): void
    {
        $this->assertSame('distrito', DeliveryRoute::fromDistrict('SJL')[2]);
        $this->assertSame(DeliveryRoute::fromDistrict('San Juan de Lurigancho'), DeliveryRoute::fromDistrict('sjl'));
        $this->assertSame(DeliveryRoute::fromDistrict('Santiago de Surco'), DeliveryRoute::fromDistrict('Surco'));
        $this->assertNotNull(DeliveryRoute::fromDistrict('  miraflores '));
        $this->assertNull(DeliveryRoute::fromDistrict('Narnia'));
    }

    public function test_whatsapp_location_wins_over_address_and_district(): void
    {
        $order = $this->order(['address' => 'https://maps.google.com/?q=-12.05,-77.04']);
        $message = Message::create(['conversation_id' => $order->conversation_id, 'contact_id' => $order->contact_id, 'direccion' => 'incoming', 'tipo' => 'location', 'estado' => 'received', 'meta_message_id' => 'wamid.loc']);
        MessageLocation::create(['message_id' => $message->id, 'latitud' => -12.1, 'longitud' => -77.03]);

        $this->assertSame([-12.1, -77.03, 'whatsapp'], app(DeliveryRoute::class)->locate($order));
        $this->assertSame('whatsapp', $order->fresh()->location_source);

        $other = $this->order(['address' => 'Calle 1, -12.0512, -77.0401']);
        $this->assertSame('enlace', app(DeliveryRoute::class)->locate($other)[2]);
        $this->assertSame('distrito', app(DeliveryRoute::class)->locate($this->order())[2]);
        $this->assertNull(app(DeliveryRoute::class)->locate($this->order(['district' => 'Narnia'])));
    }

    // ------------------------------------------------------------------
    // Ruta
    // ------------------------------------------------------------------

    public function test_route_starts_near_the_depot_and_leaves_unknown_stops_last(): void
    {
        DeliverySetting::current()->update(['depot_address' => 'Local', 'depot_lat' => -12.0464, 'depot_lng' => -77.0428]); // Cercado
        $far = $this->order(['district' => 'Chorrillos']);
        $unknown = $this->order(['district' => 'Narnia']);
        $near = $this->order(['district' => 'Breña']);
        $mid = $this->order(['district' => 'Miraflores']);

        $ids = app(DeliveryRoute::class)->optimize($this->courier->id)->pluck('id')->all();

        $this->assertSame([$near->id, $mid->id, $far->id, $unknown->id], $ids);
        $this->assertSame(1, $near->fresh()->route_position);
        $this->assertSame(4, $unknown->fresh()->route_position);
    }

    public function test_maps_links_are_split_in_chunks_of_ten_stops(): void
    {
        $orders = collect(range(1, 12))->map(fn ($i) => $this->order(['address' => "@-12.0{$i}1,-77.03"]));
        app(DeliveryRoute::class)->optimize($this->courier->id);

        $links = DeliveryRoute::mapsLinks(Order::whereIn('id', $orders->pluck('id'))->orderBy('route_position')->get());

        $this->assertCount(2, $links);
        $this->assertSame(['Paradas 1 a 10', 'Paradas 11 a 12'], array_column($links, 'label'));
        parse_str(parse_url($links[0]['url'], PHP_URL_QUERY), $q);
        $this->assertCount(9, explode('|', $q['waypoints']));
        $this->assertArrayNotHasKey('origin', $q, 'sin origen: parte de donde está el teléfono');

        $one = DeliveryRoute::mapsLinks(collect([$this->order()]));
        $this->assertSame('Ruta completa', $one[0]['label']);
        $this->assertStringContainsString('Miraflores', urldecode($one[0]['url']));
    }

    public function test_courier_sees_only_own_active_orders_in_route_order(): void
    {
        $b = $this->order(['district' => 'Chorrillos']);
        $a = $this->order(['district' => 'Barranco']);
        $this->order(['repartidor_id' => User::factory()->role('Repartidor')->create()->id]);
        $this->order(['status' => 'entregado', 'delivered_at' => now()]);

        $this->actingAs($this->courier)->get('/delivery')->assertOk()
            ->assertInertia(fn ($page) => $page->component('Delivery/Dashboard')
                ->has('orders', 2)
                ->where('orders.0.route_position', 1)
                ->where('orders.1.route_position', 2)
                ->has('routePlan.links', 1)
                ->where('canSettle', false));

        $this->assertEqualsCanonicalizing([1, 2], [$a->fresh()->route_position, $b->fresh()->route_position]);
    }

    public function test_courier_can_move_a_stop_but_not_someone_elses(): void
    {
        $first = $this->order(['route_position' => 1]);
        $second = $this->order(['route_position' => 2]);

        $this->actingAs($this->courier)->post(route('delivery.move', $second), ['direction' => 'up'])->assertRedirect();
        $this->assertSame(1, $second->fresh()->route_position);
        $this->assertSame(2, $first->fresh()->route_position);

        $foreign = $this->order(['repartidor_id' => User::factory()->role('Repartidor')->create()->id]);
        $this->actingAs($this->courier)->post(route('delivery.move', $foreign), ['direction' => 'up'])->assertForbidden();
    }

    public function test_assigning_an_order_locates_it_and_rebuilds_the_route(): void
    {
        $existing = $this->order(['route_position' => 1]);
        $new = $this->order(['status' => 'aprobado_delivery', 'repartidor_id' => null, 'district' => 'Surco']);

        $this->actingAs(User::factory()->admin()->create())
            ->post(route('orders.assignDelivery', $new), ['repartidor_id' => $this->courier->id]);

        $new->refresh();
        $this->assertSame('en_ruta', $new->status);
        $this->assertNotNull($new->internal_conversation_id, 'el repartidor ve el botón «Chat asesor»');
        $this->assertSame('distrito', $new->location_source);
        $this->assertNotNull($new->route_position);
        $this->assertEqualsCanonicalizing([1, 2], [$existing->fresh()->route_position, $new->route_position]);
    }

    // ------------------------------------------------------------------
    // Entregas
    // ------------------------------------------------------------------

    public function test_cash_on_delivery_requires_the_amount_collected(): void
    {
        $order = $this->order(['payment_method_id' => $this->cash->id]);

        $this->actingAs($this->courier)->postJson(route('delivery.complete', $order), ['evidence' => $this->photo()])
            ->assertStatus(422)->assertJsonValidationErrors('cash_amount');

        $this->actingAs($this->courier)->postJson(route('delivery.complete', $order), ['evidence' => $this->photo(), 'cash_amount' => 45, 'note' => 'Faltó sencillo'])
            ->assertOk()->assertJson(['ok' => true, 'repeated' => false]);

        $order->refresh();
        $this->assertSame('entregado', $order->status);
        $this->assertSame(45.0, $order->cash_collected);
        $this->assertSame('Faltó sencillo', $order->delivery_note);
    }

    public function test_prepaid_orders_do_not_record_cash(): void
    {
        $order = $this->order();
        $this->actingAs($this->courier)->post(route('delivery.complete', $order), ['evidence' => $this->photo(), 'cash_amount' => 50])->assertRedirect();
        $this->assertNull($order->fresh()->cash_collected);
    }

    public function test_offline_delivery_keeps_its_real_time_and_is_not_registered_twice(): void
    {
        $order = $this->order(['payment_method_id' => $this->cash->id]);
        $at = now()->subHours(3)->startOfSecond();
        $payload = ['offline_ref' => 'a1b2-c3', 'delivered_at' => $at->toIso8601String(), 'cash_received' => 1, 'cash_amount' => 50];

        $this->actingAs($this->courier)->postJson(route('delivery.complete', $order), $payload + ['evidence' => $this->photo()])->assertOk()->assertJson(['repeated' => false]);
        $this->actingAs($this->courier)->postJson(route('delivery.complete', $order), $payload + ['evidence' => $this->photo()])->assertOk()->assertJson(['repeated' => true]);

        $order->refresh();
        $this->assertTrue($order->delivered_at->equalTo($at));
        $this->assertSame('a1b2-c3', $order->offline_ref);
        $this->assertNotNull($order->delivery_synced_at);
        $this->assertCount(1, Storage::disk('public')->allFiles('app/delivery-evidence'));
    }

    public function test_delivery_time_outside_the_last_72_hours_is_ignored(): void
    {
        $order = $this->order();
        $this->actingAs($this->courier)->postJson(route('delivery.complete', $order), ['evidence' => $this->photo(), 'delivered_at' => now()->subDays(5)->toIso8601String()])->assertOk();
        $this->assertTrue($order->fresh()->delivered_at->greaterThan(now()->subMinute()));

        $future = $this->order();
        $this->actingAs($this->courier)->postJson(route('delivery.complete', $future), ['evidence' => $this->photo(), 'delivered_at' => now()->addHour()->toIso8601String()])->assertOk();
        $this->assertTrue($future->fresh()->delivered_at->lessThanOrEqualTo(now()));
    }

    public function test_cancelled_or_foreign_orders_cannot_be_delivered(): void
    {
        $cancelled = $this->order(['status' => 'cancelado']);
        $this->actingAs($this->courier)->postJson(route('delivery.complete', $cancelled), ['evidence' => $this->photo(), 'offline_ref' => 'zz-1'])
            ->assertStatus(422)->assertJsonValidationErrors('order');

        $foreign = $this->order(['repartidor_id' => User::factory()->role('Repartidor')->create()->id]);
        $this->actingAs($this->courier)->postJson(route('delivery.complete', $foreign), ['evidence' => $this->photo()])->assertForbidden();
        $this->assertSame('en_ruta', $foreign->fresh()->status);
        $this->assertSame([], Storage::disk('public')->files('delivery_evidences'));
    }

    // ------------------------------------------------------------------
    // Caja del día
    // ------------------------------------------------------------------

    private function delivered(float $total, ?float $cash, ?PaymentMethod $method = null): Order
    {
        return $this->order([
            'status' => 'entregado', 'total' => $total, 'cash_collected' => $cash,
            'payment_method_id' => ($method ?? $this->cash)->id, 'delivered_at' => now(),
        ]);
    }

    public function test_summary_compares_expected_cash_with_what_was_collected(): void
    {
        $this->delivered(50, 50);
        $this->delivered(80, 70);
        $this->delivered(30, null, $this->yape); // ya pagado: no cuenta
        $this->order(['status' => 'entregado', 'total' => 99, 'payment_method_id' => $this->cash->id, 'delivered_at' => now()->subDays(2)]);

        $s = app(CashBook::class)->summary($this->courier->id, now('America/Lima')->toDateString());

        $this->assertSame(3, $s['delivered']);
        $this->assertSame(2, $s['cash_orders']);
        $this->assertSame(130.0, $s['expected']);
        $this->assertSame(120.0, $s['collected']);
        $this->assertSame(10.0, $s['pending_cash']);
        $this->assertNull($s['settlement']);
    }

    public function test_deliveries_right_after_midnight_count_for_the_new_lima_day(): void
    {
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-12-01 00:30', 'America/Lima'));
        $this->delivered(50, 50)->forceFill(['delivered_at' => now()->subMinutes(20)])->saveQuietly(); // 00:10
        $this->delivered(70, 70)->forceFill(['delivered_at' => now()->subHour()])->saveQuietly(); // 23:30 del día anterior

        $this->assertSame(50.0, app(CashBook::class)->summary($this->courier->id, '2026-12-01')['expected']);
        $this->assertSame(70.0, app(CashBook::class)->summary($this->courier->id, '2026-11-30')['expected']);
    }

    public function test_closing_with_a_difference_alerts_supervisors_and_can_be_redone(): void
    {
        $supervisor = User::factory()->role('Supervisor')->create();
        $orders = [$this->delivered(50, 50), $this->delivered(80, 80)];
        $date = now('America/Lima')->toDateString();

        $this->actingAs($supervisor)->post(route('delivery.settlement.close'), ['repartidor_id' => $this->courier->id, 'date' => $date, 'handed_over' => 120, 'note' => 'Dice que dio vuelto de más'])
            ->assertSessionHas('error');

        $settlement = CashSettlement::sole();
        $this->assertSame(-10.0, (float) $settlement->difference);
        $this->assertSame(130.0, (float) $settlement->expected);
        $this->assertSame($orders[0]->id, $orders[0]->fresh()->cash_settlement_id === $settlement->id ? $orders[0]->id : null);
        $this->assertSame(1, $supervisor->notifications()->where('data->alert_type', 'cash_difference')->count());

        $this->actingAs($supervisor)->post(route('delivery.settlement.close'), ['repartidor_id' => $this->courier->id, 'date' => $date, 'handed_over' => 130])
            ->assertSessionHas('success');

        $this->assertSame(1, CashSettlement::count());
        $this->assertSame(0.0, (float) CashSettlement::sole()->difference);
        $this->assertSame(1, $supervisor->notifications()->where('data->alert_type', 'cash_difference')->count(), 'si cuadra no avisa');
    }

    public function test_settlement_page_lists_couriers_with_deliveries(): void
    {
        $this->delivered(50, 50);
        User::factory()->role('Repartidor')->create(); // sin entregas: no aparece

        $this->actingAs(User::factory()->role('Supervisor')->create())->get('/delivery/settlement')->assertOk()
            ->assertInertia(fn ($page) => $page->component('Delivery/Settlement')
                ->has('rows', 1)
                ->where('rows.0.name', 'Luis')
                ->where('totals.expected', 50)
                ->where('totals.open', 1));

        $this->actingAs($this->courier)->get('/delivery/settlement')->assertForbidden();
        $this->actingAs(User::factory()->role('Asesor')->create())->get('/delivery/settlement')->assertForbidden();
        $this->actingAs($this->courier)->post(route('delivery.settlement.close'), ['repartidor_id' => $this->courier->id, 'date' => now()->toDateString(), 'handed_over' => 999])->assertForbidden();
    }

    public function test_depot_accepts_a_maps_link_and_rejects_text_without_coordinates(): void
    {
        $supervisor = User::factory()->role('Supervisor')->create();

        $this->actingAs($supervisor)->put(route('delivery.settings.update'), ['depot_address' => 'Av. Lima 123'])->assertSessionHasErrors('depot_address');
        $this->actingAs($supervisor)->put(route('delivery.settings.update'), ['depot_address' => 'https://www.google.com/maps/@-12.0464,-77.0428,17z'])->assertSessionHas('success');

        $settings = DeliverySetting::current();
        $this->assertSame(-12.0464, (float) $settings->depot_lat);
        $this->assertTrue($settings->hasDepot());

        $this->actingAs($supervisor)->put(route('delivery.settings.update'), ['depot_address' => ''])->assertSessionHas('success');
        $this->assertFalse(DeliverySetting::current()->hasDepot());
    }
}
