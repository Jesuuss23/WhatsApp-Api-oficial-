<?php

namespace Tests\Feature\Delivery;

use App\Jobs\SendWebPushJob;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\DeliveryRun;
use App\Models\DeliverySchedule;
use App\Models\Order;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Salida programada de punta a punta: calendario → salida → repartidor →
 * pedidos → inicio → llegada.
 */
class DeliveryRunFlowTest extends TestCase
{
    use RefreshDatabase;

    private User $dispatcher;

    private User $courier;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake(['*' => Http::response(['messages' => [['id' => 'wamid.x']]])]);
        $this->travelTo(Carbon::parse('2026-12-07 09:00', 'America/Lima'));

        $this->dispatcher = User::factory()->admin()->create();
        $this->courier = User::factory()->role('Repartidor')->create(['name' => 'Luis', 'nombre' => 'Luis']);
        DeliverySchedule::create([
            'name' => 'Mañana', 'weekday' => 1, 'departure_time' => '08:30', 'cutoff_time' => '08:59',
            'cutoff_days_before' => 0, 'max_stops' => 5, 'is_active' => true,
        ]);
    }

    private function order(): Order
    {
        $contact = Contact::create(['whatsapp_id' => '519'.random_int(10000000, 99999999), 'nombre_whatsapp' => 'Cliente']);
        $conversation = Conversation::create(['contact_id' => $contact->id, 'estado' => 'bot']);

        return Order::create([
            'conversation_id' => $conversation->id, 'contact_id' => $contact->id, 'seller_type' => 'ia',
            'client_name' => 'Cliente', 'phone' => $contact->whatsapp_id, 'address' => 'Av. 1', 'district' => 'Miraflores',
            'order_details' => '1 Cuy', 'subtotal' => 45, 'delivery_cost' => 5, 'total' => 50, 'status' => 'aprobado_delivery',
        ]);
    }

    public function test_a_scheduled_run_goes_from_planning_to_arrival(): void
    {
        Bus::fake([SendWebPushJob::class]);
        $orders = [$this->order(), $this->order()];
        $schedule = DeliverySchedule::first();

        // Antes de la hora límite se arma la salida.
        $this->travelTo(Carbon::parse('2026-12-07 08:00', 'America/Lima'));
        $this->actingAs($this->dispatcher)
            ->post(route('delivery.dispatch.runs.store'), ['date' => '2026-12-07', 'source_type' => 'schedule', 'source_id' => $schedule->id])
            ->assertSessionHasNoErrors();
        $run = DeliveryRun::sole();

        foreach ($orders as $order) {
            $this->post(route('delivery.dispatch.runs.orders.store', [$run, $order]))->assertSessionHasNoErrors();
        }
        $this->put(route('delivery.dispatch.runs.courier', $run), ['repartidor_id' => $this->courier->id])->assertSessionHasNoErrors();

        // Programado no es «en ruta».
        $this->assertSame(['aprobado_delivery'], Order::pluck('status')->unique()->values()->all());
        $toCourier = fn () => Bus::dispatched(SendWebPushJob::class, fn ($job) => $job->userIds === [$this->courier->id]);
        $this->assertCount(1, $toCourier());
        $this->assertSame($run->id, $toCourier()->first()->payload['data']['delivery_run_id']);

        // A la hora de salida, el repartidor la inicia: sin un aviso por pedido.
        $this->travelTo(Carbon::parse('2026-12-07 09:00', 'America/Lima'));
        $this->actingAs($this->courier)->post(route('delivery.runs.start', $run))->assertSessionHasNoErrors();
        $this->assertSame(DeliveryRun::IN_ROUTE, $run->fresh()->status);
        $this->assertSame(['en_ruta'], Order::pluck('status')->unique()->values()->all());
        $this->assertCount(1, $toCourier());

        // Llegada a la primera parada (antes no compilaba este método).
        $this->postJson(route('delivery.arrive', $orders[0]), ['arrival_lat' => -12.12, 'arrival_lng' => -77.03])->assertSuccessful();
        $this->assertNotNull($orders[0]->fresh()->arrived_at);
    }

    public function test_orders_cannot_join_after_the_cutoff_and_runs_cannot_start_early(): void
    {
        $schedule = DeliverySchedule::first();
        $this->travelTo(Carbon::parse('2026-12-07 08:00', 'America/Lima'));
        $this->actingAs($this->dispatcher)
            ->post(route('delivery.dispatch.runs.store'), ['date' => '2026-12-07', 'source_type' => 'schedule', 'source_id' => $schedule->id]);
        $run = DeliveryRun::sole();
        $order = $this->order();
        $this->post(route('delivery.dispatch.runs.orders.store', [$run, $order]));
        $this->put(route('delivery.dispatch.runs.courier', $run), ['repartidor_id' => $this->courier->id]);

        $this->actingAs($this->courier)->post(route('delivery.runs.start', $run))->assertSessionHasErrors('run');

        $this->travelTo(Carbon::parse('2026-12-07 09:10', 'America/Lima'));
        $this->actingAs($this->dispatcher)->post(route('delivery.dispatch.runs.orders.store', [$run, $this->order()]))
            ->assertSessionHasErrors('run');
        $this->assertSame(1, $run->orders()->count());
    }
}
