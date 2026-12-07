<?php

namespace Tests\Feature\Delivery;

use App\Models\Contact;
use App\Models\Conversation;
use App\Models\DeliveryRun;
use App\Models\Order;
use App\Models\PaymentMethod;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/** Seguimiento del cliente, hoja de ruta y métricas del reparto. */
class DeliveryReportsTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $courier;

    private Conversation $conversation;

    private PaymentMethod $cash;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-12-07 15:00', 'America/Lima'));
        $this->admin = User::factory()->admin()->create();
        $this->courier = User::factory()->create(['name' => 'Luis Gómez', 'nombre' => 'Luis Gómez']);
        $contact = Contact::create(['whatsapp_id' => '51911111111', 'nombre_whatsapp' => 'Rosa']);
        $this->conversation = Conversation::create(['contact_id' => $contact->id, 'estado' => 'humano']);
        $this->cash = PaymentMethod::create(['type' => 'efectivo', 'title' => 'Efectivo', 'is_active' => true]);
    }

    private function run_(array $extra = []): DeliveryRun
    {
        return DeliveryRun::create($extra + [
            'delivery_date' => '2026-12-07', 'name' => 'Mañana', 'departure_time' => '09:00', 'cutoff_time' => '08:00',
            'cutoff_days_before' => 0, 'repartidor_id' => $this->courier->id, 'status' => DeliveryRun::IN_ROUTE,
        ]);
    }

    private function order(array $extra = []): Order
    {
        return Order::create($extra + [
            'conversation_id' => $this->conversation->id, 'contact_id' => $this->conversation->contact_id,
            'client_name' => 'Rosa Pérez', 'phone' => '51911111111', 'address' => 'Av. Arequipa 123', 'district' => 'Miraflores',
            'order_details' => '1 cuy', 'subtotal' => 45, 'delivery_cost' => 0, 'total' => 45, 'status' => 'aprobado_delivery',
            'repartidor_id' => $this->courier->id,
        ]);
    }

    // ------------------------------------------------------------------
    // Seguimiento
    // ------------------------------------------------------------------

    public function test_tracking_page_shows_only_this_order_and_is_not_indexed(): void
    {
        $run = $this->run_();
        $order = $this->order(['status' => 'en_ruta', 'delivery_run_id' => $run->id, 'delivery_window_start' => '10:00', 'delivery_window_end' => '12:00']);
        $this->order(['client_name' => 'Otro Cliente', 'status' => 'en_ruta', 'delivery_run_id' => $run->id]);

        $url = $order->trackingUrl();
        $this->assertSame(40, strlen($order->fresh()->tracking_token));
        $this->assertSame($url, $order->fresh()->trackingUrl(), 'el enlace no cambia');

        $this->get($url)->assertOk()
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow')
            ->assertInertia(fn ($page) => $page->component('Tracking/Show')
                ->where('expired', false)
                ->where('order.client', 'Rosa')
                ->where('order.courier', 'Luis')
                ->where('order.step', 'en_ruta')
                ->where('order.window', '10:00–12:00')
                ->missing('order.address')
                ->missing('order.phone'));

        $this->get('/seguimiento/'.str_repeat('a', 40))->assertNotFound();
        $this->get('/seguimiento/corto')->assertNotFound();
    }

    public function test_tracking_link_expires_two_days_after_the_order_closes(): void
    {
        $order = $this->order(['status' => 'entregado', 'delivered_at' => now()]);
        $url = $order->trackingUrl();

        $this->get($url)->assertInertia(fn ($page) => $page->where('expired', false)->where('order.step', 'entregado'));

        $this->travel(Order::TRACKING_HOURS_AFTER + 1)->hours();
        $this->get($url)->assertOk()->assertInertia(fn ($page) => $page->where('expired', true)->missing('order.step'));
    }

    public function test_rescheduling_lets_the_customer_be_notified_again(): void
    {
        $order = $this->order([
            'status' => 'no_entregado', 'failure_reason' => 'no_responde', 'delivery_attempts' => 1, 'failed_at' => now(),
            'notified' => ['order_confirmed' => ['status' => 'text'], 'order_on_route' => ['status' => 'text'], 'order_failed' => ['status' => 'text']],
        ]);

        $this->actingAs($this->admin)->post(route('delivery.dispatch.orders.reschedule', $order))->assertSessionHasNoErrors();

        $this->assertSame(['order_confirmed'], array_keys($order->fresh()->notified));
    }

    // ------------------------------------------------------------------
    // Hoja de ruta
    // ------------------------------------------------------------------

    public function test_manifest_lists_stops_in_order_with_cash_to_collect_and_collected(): void
    {
        $run = $this->run_();
        $this->order(['delivery_run_id' => $run->id, 'route_position' => 2, 'client_name' => 'Segundo', 'status' => 'en_ruta', 'payment_method_id' => $this->cash->id, 'total' => 30]);
        $this->order(['delivery_run_id' => $run->id, 'route_position' => 1, 'client_name' => 'Primero', 'status' => 'entregado', 'delivered_at' => now(),
            'payment_method_id' => $this->cash->id, 'total' => 50, 'cash_collected' => 45, 'location_source' => 'pin']);

        $this->actingAs($this->admin)->get(route('delivery.dispatch.runs.manifest', $run))->assertOk()
            ->assertInertia(fn ($page) => $page->component('Delivery/Manifest')
                ->where('run.courier', 'Luis Gómez')
                ->where('orders.0.client_name', 'Primero')
                ->where('orders.0.precise', true)
                ->where('orders.1.client_name', 'Segundo')
                ->where('orders.1.collected', null)
                ->where('totals.to_collect', 80)
                ->where('totals.collected', 45)
                ->where('totals.difference', -5));

        $this->actingAs($this->courier)->get(route('delivery.dispatch.runs.manifest', $run))->assertForbidden();
    }

    // ------------------------------------------------------------------
    // Métricas
    // ------------------------------------------------------------------

    public function test_metrics_measure_punctuality_attempts_locations_photos_cash_and_failures(): void
    {
        $run = $this->run_();
        $at = fn (string $time) => Carbon::parse("2026-12-07 {$time}", 'America/Lima');

        // A tiempo, primer intento, pin, con foto, cobro completo.
        $this->order(['delivery_run_id' => $run->id, 'status' => 'entregado', 'delivered_at' => $at('10:30'), 'delivery_window_end' => '11:00',
            'location_source' => 'pin', 'delivery_evidence_photo' => 'x.jpg', 'payment_method_id' => $this->cash->id, 'total' => 40, 'cash_collected' => 40]);
        // Tarde, segundo intento, sin ubicación exacta, sin foto, faltan S/ 10.
        $this->order(['delivery_run_id' => $run->id, 'status' => 'entregado', 'delivered_at' => $at('12:30'), 'delivery_window_end' => '12:00',
            'delivery_attempts' => 1, 'location_source' => 'distrito', 'payment_method_id' => $this->cash->id, 'total' => 60, 'cash_collected' => 50]);
        // Fallos: uno por reprogramar y uno devuelto.
        $this->order(['status' => 'no_entregado', 'failure_reason' => 'no_responde', 'failed_at' => $at('11:00'), 'delivery_attempts' => 1]);
        $this->order(['status' => 'cancelado', 'failure_reason' => 'direccion', 'failed_at' => $at('11:30'), 'delivery_attempts' => 1]);
        // Fuera del rango.
        $this->order(['status' => 'entregado', 'delivered_at' => $at('10:00')->subDays(20)]);

        $this->actingAs($this->admin)->get(route('delivery.metrics', ['from' => '2026-12-01', 'to' => '2026-12-07']))->assertOk()
            ->assertInertia(fn ($page) => $page->component('Delivery/Metrics')
                ->where('summary.delivered', 2)
                ->where('summary.on_time', 1)
                ->where('summary.on_time_rate', 50)
                ->where('summary.first_attempt', 1)
                ->where('summary.imprecise', 1)
                ->where('summary.without_photo', 1)
                ->where('summary.cash_expected', 100)
                ->where('summary.cash_short', 10)
                ->where('summary.failed', 1)
                ->where('summary.returned', 1)
                ->where('reasons', fn ($reasons) => collect($reasons)->pluck('key')->sort()->values()->all() === ['direccion', 'no_responde'])
                ->where('couriers.0.name', 'Luis Gómez')
                ->where('couriers.0.delivered', 2));
    }

    public function test_metrics_range_is_limited_and_defaults_to_the_last_week(): void
    {
        $this->actingAs($this->admin)->get(route('delivery.metrics'))->assertOk()
            ->assertInertia(fn ($page) => $page->where('from', '2026-12-01')->where('to', '2026-12-07'));

        $this->actingAs($this->admin)->get(route('delivery.metrics', ['from' => '2025-01-01', 'to' => '2026-12-07']))->assertOk()
            ->assertInertia(fn ($page) => $page->where('from', '2026-09-07'));

        $this->actingAs($this->admin)->get(route('delivery.metrics', ['from' => 'ayer']))->assertSessionHasErrors('from');
    }
}
