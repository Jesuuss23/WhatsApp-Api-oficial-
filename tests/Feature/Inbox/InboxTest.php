<?php

namespace Tests\Feature\Inbox;

use App\Models\Contact;
use App\Models\ContactNote;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\Order;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class InboxTest extends TestCase
{
    use RefreshDatabase;

    private User $asesor;

    protected function setUp(): void
    {
        parent::setUp();
        Event::fake();
        Queue::fake();
        $this->asesor = User::factory()->role('Asesor')->create();
    }

    private function conversation(string $name = 'Cliente', string $estado = 'humano', string $phone = null): Conversation
    {
        $contact = Contact::create(['whatsapp_id' => $phone ?? '519'.random_int(10000000, 99999999), 'nombre_whatsapp' => $name]);

        return Conversation::create(['contact_id' => $contact->id, 'estado' => $estado]);
    }

    private function message(Conversation $c, string $text, string $dir = 'incoming'): Message
    {
        return Message::create([
            'conversation_id' => $c->id,
            'contact_id' => $c->contact_id,
            'direccion' => $dir,
            'tipo' => 'text',
            'estado' => $dir === 'incoming' ? 'delivered' : 'sent',
            'texto_cuerpo' => $text,
        ]);
    }

    public function test_inbox_lists_conversations_with_filters(): void
    {
        $bot = $this->conversation('Ana Bot', 'bot');
        $human = $this->conversation('Beto Humano', 'humano');
        $this->message($human, 'Hola, quiero precio');

        $this->actingAs($this->asesor)->get('/chat')
            ->assertInertia(fn ($page) => $page->component('Chat/Inbox')
                ->has('conversations.items', 2)
                ->where('active', null));

        $this->actingAs($this->asesor)->getJson('/chat/list?estado=bot')
            ->assertOk()
            ->assertJsonCount(1, 'items')
            ->assertJsonPath('items.0.id', $bot->id);

        // La búsqueda también encuentra por texto del mensaje.
        $this->actingAs($this->asesor)->getJson('/chat/list?search=precio')
            ->assertJsonCount(1, 'items')
            ->assertJsonPath('items.0.id', $human->id)
            ->assertJsonPath('items.0.last_message', 'Hola, quiero precio')
            ->assertJsonPath('items.0.last_from', 'contact');
    }

    public function test_conversation_list_is_paginated(): void
    {
        for ($i = 0; $i < 55; $i++) {
            $this->conversation("Cliente {$i}");
        }

        $this->actingAs($this->asesor)->getJson('/chat/list')
            ->assertJsonCount(50, 'items')
            ->assertJsonPath('next_page', 2);

        $this->actingAs($this->asesor)->getJson('/chat/list?page=2')
            ->assertJsonCount(5, 'items')
            ->assertJsonPath('next_page', null);
    }

    public function test_long_chat_loads_latest_messages_and_older_on_demand(): void
    {
        $c = $this->conversation('Carla');
        for ($i = 1; $i <= 95; $i++) {
            $this->message($c, "Mensaje {$i}");
        }

        $response = $this->actingAs($this->asesor)->get("/chat/{$c->id}");
        $response->assertInertia(fn ($page) => $page->component('Chat/Inbox')
            ->where('active.id', $c->id)
            ->has('messages', 40)
            ->where('messages.0.body', 'Mensaje 56')
            ->where('messages.39.body', 'Mensaje 95')
            ->where('hasMoreMessages', true)
            ->has('panel.notes')
            ->has('panel.orders'));

        $first = Message::where('texto_cuerpo', 'Mensaje 56')->value('id');
        $this->actingAs($this->asesor)->getJson("/chat/{$c->id}/messages?before={$first}")
            ->assertJsonCount(40, 'messages')
            ->assertJsonPath('messages.0.body', 'Mensaje 16')
            ->assertJsonPath('has_more', true);

        $oldest = Message::where('texto_cuerpo', 'Mensaje 16')->value('id');
        $this->actingAs($this->asesor)->getJson("/chat/{$c->id}/messages?before={$oldest}")
            ->assertJsonCount(15, 'messages')
            ->assertJsonPath('has_more', false);
    }

    public function test_quick_search_finds_clients(): void
    {
        $c = $this->conversation('Daniela Pérez', 'bot', '51911122233');

        $this->actingAs($this->asesor)->getJson('/api/inbox/search?q=Daniela')
            ->assertJsonPath('0.id', $c->id)
            ->assertJsonPath('0.phone', '51911122233');

        $this->actingAs($this->asesor)->getJson('/api/inbox/search?q=11122')->assertJsonCount(1);
        $this->actingAs($this->asesor)->getJson('/api/inbox/search?q=x')->assertJsonCount(0);
    }

    public function test_notes_and_assignment(): void
    {
        $c = $this->conversation('Elena');

        $id = $this->actingAs($this->asesor)
            ->postJson("/contacts/{$c->contact_id}/notes", ['body' => 'Prefiere entrega en la tarde'])
            ->assertCreated()
            ->json('note.id');
        $this->assertDatabaseHas('contact_notes', ['id' => $id, 'user_id' => $this->asesor->id]);

        // Otro asesor no puede borrar la nota ajena.
        $other = User::factory()->role('Asesor')->create();
        $this->actingAs($other)->deleteJson("/contact-notes/{$id}")->assertForbidden();
        $this->actingAs($this->asesor)->deleteJson("/contact-notes/{$id}")->assertOk();
        $this->assertSame(0, ContactNote::count());

        $this->actingAs($this->asesor)->postJson("/chat/{$c->id}/assign", ['user_id' => $other->id])
            ->assertJsonPath('asignado_id', $other->id);
        $this->assertSame($other->id, $c->fresh()->user_id);
    }

    public function test_manual_order_total_is_calculated_by_server(): void
    {
        $c = $this->conversation('Fabio');

        $this->actingAs($this->asesor)->post('/orders', [
            'conversation_id' => $c->id,
            'contact_id' => $c->contact_id,
            'client_name' => 'Fabio',
            'phone' => '51900000000',
            'address' => 'Av. Siempre Viva 123',
            'district' => 'Miraflores',
            'order_details' => '2u de Producto',
            'subtotal' => 40,
            'delivery_cost' => 8,
            'total' => 1, // se ignora
        ])->assertSessionHasNoErrors()->assertRedirect();

        $order = Order::first();
        $this->assertSame(48.0, $order->total);
        $this->assertSame('humano', $order->seller_type);
        $this->assertSame('pendiente_pago', $order->status);

        $this->actingAs($this->asesor)->get('/orders?search=Fabio')
            ->assertInertia(fn ($page) => $page->component('Orders/Index')
                ->has('orders.data', 1)
                ->where('orders.data.0.total', 48));
    }

    public function test_repartidor_cannot_open_inbox(): void
    {
        $repartidor = User::factory()->role('Repartidor')->create();
        $this->actingAs($repartidor)->get('/chat')->assertForbidden();
        $this->actingAs($repartidor)->getJson('/api/inbox/search?q=ana')->assertForbidden();
        $this->actingAs($repartidor)->get('/orders')->assertForbidden();
    }

    public function test_dashboard_shows_daily_indicators(): void
    {
        $this->travelTo(now()->setTime(12, 0)); // a medianoche los mensajes de hace 10 minutos serían de ayer
        $c = $this->conversation('Gina');
        $in = $this->message($c, 'Hola');
        $in->forceFill(['created_at' => now()->subMinutes(10)])->save();
        $out = $this->message($c, 'Hola, ¿en qué te ayudo?', 'outgoing');
        $out->forceFill(['created_at' => now()->subMinutes(6)])->save();
        Order::create([
            'conversation_id' => $c->id, 'contact_id' => $c->contact_id, 'client_name' => 'Gina', 'phone' => '1',
            'address' => 'x', 'district' => 'y', 'order_details' => 'z', 'subtotal' => 50, 'total' => 50,
            'status' => 'pendiente_pago', 'seller_type' => 'ia',
        ]);

        $this->actingAs($this->asesor)->get('/dashboard')
            ->assertInertia(fn ($page) => $page->component('Dashboard')
                ->where('chat.open', 1)
                ->where('chat.first_response_minutes', 4)
                ->where('sales.orders_today', 1)
                ->where('sales.revenue_today', 50)
                ->where('sales.pending_payments', 1)
                ->has('sales.week', 7)
                ->where('delivery', null));

        $repartidor = User::factory()->role('Repartidor')->create();
        $this->actingAs($repartidor)->get('/dashboard')
            ->assertInertia(fn ($page) => $page->where('chat', null)->where('sales', null)->has('delivery'));
    }
}
