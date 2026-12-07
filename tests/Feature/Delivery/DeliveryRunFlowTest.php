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
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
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

    /** Arma una salida de hoy con pedidos, repartidor asignado y lista para iniciar a las 09:00. */
    private function plannedRun(int $orders = 2): array
    {
        $schedule = DeliverySchedule::first();
        $this->travelTo(Carbon::parse('2026-12-07 08:00', 'America/Lima'));
        $this->actingAs($this->dispatcher)
            ->post(route('delivery.dispatch.runs.store'), ['date' => '2026-12-07', 'source_type' => 'schedule', 'source_id' => $schedule->id]);
        $run = DeliveryRun::sole();
        $list = [];
        for ($i = 0; $i < $orders; $i++) {
            $list[] = $order = $this->order();
            $this->post(route('delivery.dispatch.runs.orders.store', [$run, $order]))->assertSessionHasNoErrors();
        }
        $this->put(route('delivery.dispatch.runs.courier', $run), ['repartidor_id' => $this->courier->id]);
        $this->travelTo(Carbon::parse('2026-12-07 09:00', 'America/Lima'));

        return [$run, $list];
    }

    public function test_failed_delivery_closes_the_run_and_can_be_rescheduled(): void
    {
        Storage::fake('public');
        [$run, [$a, $b]] = $this->plannedRun();
        $this->actingAs($this->courier)->post(route('delivery.runs.start', $run))->assertSessionHasNoErrors();

        // Sin señal: llega después y un reenvío no cuenta dos intentos.
        $payload = ['reason' => 'no_responde', 'note' => 'Toqué 3 veces', 'failed_at' => now()->subMinutes(5)->toIso8601String(), 'offline_ref' => 'f-1'];
        $this->postJson(route('delivery.fail', $a), $payload)->assertOk()->assertJson(['repeated' => false]);
        $this->postJson(route('delivery.fail', $a), $payload)->assertOk()->assertJson(['repeated' => true]);
        $a->refresh();
        $this->assertSame('no_entregado', $a->status);
        $this->assertSame(1, $a->delivery_attempts);
        $this->assertSame(DeliveryRun::IN_ROUTE, $run->fresh()->status);

        $this->postJson(route('delivery.complete', $b), ['evidence' => UploadedFile::fake()->image('e.jpg')])->assertOk();
        $this->assertSame(DeliveryRun::COMPLETED, $run->fresh()->status);

        $this->actingAs($this->dispatcher)->get(route('delivery.dispatch', ['date' => '2026-12-07']))
            ->assertInertia(fn ($page) => $page->where('failedOrders.0.id', $a->id)->where('failedOrders.0.reason', 'Cliente no responde'));

        $this->post(route('delivery.dispatch.orders.reschedule', $a))->assertSessionHasNoErrors();
        $a->refresh();
        $this->assertSame('aprobado_delivery', $a->status);
        $this->assertNull($a->delivery_run_id);
        $this->assertNull($a->repartidor_id);
        $this->assertNull($a->arrived_at);
        $this->assertSame(1, $a->delivery_attempts);
    }

    public function test_courier_cannot_fail_someone_elses_order_and_reason_is_required(): void
    {
        [$run, [$a]] = $this->plannedRun(1);
        $this->actingAs($this->courier)->post(route('delivery.runs.start', $run));

        $this->postJson(route('delivery.fail', $a), [])->assertStatus(422)->assertJsonValidationErrors('reason');
        $this->postJson(route('delivery.fail', $a), ['reason' => 'otro'])->assertJsonValidationErrors('note');
        $other = User::factory()->role('Repartidor')->create();
        $this->actingAs($other)->postJson(route('delivery.fail', $a), ['reason' => 'rechazo'])->assertForbidden();
    }

    public function test_finishing_a_run_marks_pending_stops_as_not_visited(): void
    {
        [$run, $orders] = $this->plannedRun();
        $this->actingAs($this->courier)->post(route('delivery.runs.start', $run));

        $this->post(route('delivery.runs.finish', $run))->assertSessionHasNoErrors();

        $this->assertSame(DeliveryRun::COMPLETED, $run->fresh()->status);
        foreach ($orders as $order) {
            $order->refresh();
            $this->assertSame('no_entregado', $order->status);
            $this->assertSame('no_visitado', $order->failure_reason);
        }
        $this->actingAs($this->dispatcher)->post(route('delivery.dispatch.orders.cancel', $orders[0]), ['note' => 'Cliente ya no lo quiere'])
            ->assertSessionHasNoErrors();
        $this->assertSame('cancelado', $orders[0]->fresh()->status);
    }

    public function test_only_loaded_orders_leave_with_the_run(): void
    {
        [$run, [$a, $b]] = $this->plannedRun();

        $this->actingAs($this->dispatcher)->post(route('delivery.runs.start', $run), ['loaded_order_ids' => [$a->id]])->assertSessionHasNoErrors();

        $a->refresh();
        $b->refresh();
        $this->assertSame('en_ruta', $a->status);
        $this->assertSame($this->dispatcher->id, $a->loaded_by);
        $this->assertNotNull($a->loaded_at);
        $this->assertSame('aprobado_delivery', $b->status);
        $this->assertNull($b->delivery_run_id);
    }

    public function test_cancelling_orders_inside_a_run(): void
    {
        [$run, [$a, $b]] = $this->plannedRun();

        // Antes de salir: el pedido cancelado se retira de la salida.
        $a->fresh()->update(['status' => 'cancelado']);
        $this->assertNull($a->fresh()->delivery_run_id);

        // En ruta: si era la última parada, la salida se cierra.
        $this->actingAs($this->courier)->post(route('delivery.runs.start', $run))->assertSessionHasNoErrors();
        $b->fresh()->update(['status' => 'cancelado']);
        $this->assertSame(DeliveryRun::COMPLETED, $run->fresh()->status);
    }
}
