<?php

namespace Tests\Feature\Delivery;

use App\Models\Contact;
use App\Models\Conversation;
use App\Models\DeliverySetting;
use App\Models\Message;
use App\Models\MessageLocation;
use App\Models\Order;
use App\Models\User;
use App\Services\Delivery\DeliveryRoute;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Mapa de reparto: pin confirmado, de dónde sale la ubicación y aviso de ubicaciones aproximadas. */
class DeliveryMapTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Conversation $conversation;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->admin()->create();
        $contact = Contact::create(['whatsapp_id' => '51911111111', 'nombre_whatsapp' => 'Rosa']);
        $this->conversation = Conversation::create(['contact_id' => $contact->id, 'estado' => 'humano']);
    }

    private function order(array $extra = []): Order
    {
        return Order::create($extra + [
            'conversation_id' => $this->conversation->id, 'contact_id' => $this->conversation->contact_id,
            'client_name' => 'Rosa', 'phone' => '51911111111', 'address' => 'Av. Arequipa 123', 'district' => 'Miraflores',
            'order_details' => '1 cuy', 'subtotal' => 45, 'delivery_cost' => 0, 'total' => 45, 'status' => 'aprobado_delivery',
        ]);
    }

    public function test_a_new_order_can_carry_a_confirmed_pin(): void
    {
        $this->actingAs($this->admin)->post(route('orders.store'), [
            'conversation_id' => $this->conversation->id, 'contact_id' => $this->conversation->contact_id,
            'client_name' => 'Rosa', 'phone' => '51911111111', 'address' => 'Av. Arequipa 123', 'district' => 'Miraflores',
            'order_details' => '1 cuy', 'subtotal' => 45, 'delivery_lat' => -12.1211, 'delivery_lng' => -77.0297,
        ])->assertSessionHasNoErrors();

        $order = Order::sole();
        $this->assertSame('pin', $order->location_source);
        $this->assertEqualsWithDelta(-12.1211, (float) $order->delivery_lat, 0.00001);
        $this->assertSame('-12.1211,-77.0297', DeliveryRoute::stop($order), 'Google Maps usa el pin exacto');
    }

    public function test_the_map_starts_from_the_whatsapp_location_a_link_or_the_district(): void
    {
        $this->actingAs($this->admin)->getJson(route('orders.location.suggest', ['district' => 'Miraflores']))->assertOk()
            ->assertJsonPath('source', 'distrito')->assertJsonPath('label', 'Centro del distrito');
        $this->actingAs($this->admin)->getJson(route('orders.location.suggest', ['address' => 'https://maps.google.com/?q=-12.1,-77.03']))->assertOk()
            ->assertJsonPath('source', 'enlace');

        $message = Message::create(['conversation_id' => $this->conversation->id, 'contact_id' => $this->conversation->contact_id, 'direccion' => 'incoming', 'tipo' => 'location', 'estado' => 'delivered']);
        MessageLocation::create(['message_id' => $message->id, 'latitud' => -12.05, 'longitud' => -77.04]);
        $this->actingAs($this->admin)->getJson(route('orders.location.suggest', ['conversation_id' => $this->conversation->id, 'district' => 'Miraflores']))->assertOk()
            ->assertJsonPath('source', 'whatsapp')->assertJsonPath('lat', -12.05);

        DeliverySetting::current()->update(['depot_lat' => -12.09, 'depot_lng' => -77.02]);
        $this->actingAs($this->admin)->getJson(route('orders.location.suggest'))->assertOk()->assertJsonPath('label', 'Base de reparto');
    }

    public function test_dispatch_can_pin_an_order_and_the_board_flags_approximate_ones(): void
    {
        $order = $this->order();

        $this->actingAs($this->admin)->get(route('delivery.dispatch'))->assertOk()
            ->assertInertia(fn ($page) => $page->where('availableOrders.0.location.source', 'distrito')->where('availableOrders.0.location.approximate', true));

        $this->actingAs($this->admin)->putJson(route('orders.location.update', $order), ['lat' => 40.4, 'lng' => -3.7])->assertStatus(422);
        $this->actingAs($this->admin)->putJson(route('orders.location.update', $order), ['lat' => -12.1211, 'lng' => -77.0297])->assertOk()
            ->assertJsonPath('location.source', 'pin')->assertJsonPath('location.approximate', false);

        $this->actingAs($this->admin)->get(route('delivery.dispatch'))->assertOk()
            ->assertInertia(fn ($page) => $page->where('availableOrders.0.location.label', 'Pin confirmado'));

        $courier = User::factory()->role('Repartidor')->create();
        $this->actingAs($courier)->putJson(route('orders.location.update', $order), ['lat' => -12.1, 'lng' => -77.0])->assertForbidden();

        $order->update(['status' => 'entregado']);
        $this->actingAs($this->admin)->putJson(route('orders.location.update', $order), ['lat' => -12.1, 'lng' => -77.0])->assertStatus(422);
    }
}
