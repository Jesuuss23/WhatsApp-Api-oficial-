<?php

namespace Tests\Feature\Inbox;

use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Order;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ReportsTest extends TestCase
{
    use RefreshDatabase;

    public function test_delivery_performance_counts_only_delivered_and_works_on_any_database(): void
    {
        $admin = User::factory()->role('Administrador')->create();
        $rep = User::factory()->role('Repartidor')->create();
        $contact = Contact::create(['whatsapp_id' => '51900000001', 'nombre_whatsapp' => 'Ana']);
        $conv = Conversation::create(['contact_id' => $contact->id, 'estado' => 'humano']);

        $base = ['conversation_id' => $conv->id, 'contact_id' => $contact->id, 'client_name' => 'Ana', 'phone' => '1',
            'address' => 'x', 'district' => 'y', 'order_details' => 'z', 'subtotal' => 10, 'total' => 10,
            'seller_type' => 'humano', 'repartidor_id' => $rep->id];
        Order::create($base + ['status' => 'entregado'])->forceFill(['delivered_at' => now()])->save();
        Order::create($base + ['status' => 'en_ruta']);

        $this->actingAs($admin)->get('/reports')
            ->assertOk()
            ->assertInertia(fn ($page) => $page->component('Reports/Index')
                ->where('metrics.deliveryPerformance.0.total_delivered', 1)
                ->where('metrics.deliveryPerformance.0.delivered_today', 1)
                ->where('metrics.deliveryPerformance.0.pending', 1));
    }

    public function test_repartidor_completes_only_own_orders_and_evidence_is_saved(): void
    {
        Storage::fake('public');
        Http::fake();
        $rep = User::factory()->role('Repartidor')->create();
        $other = User::factory()->role('Repartidor')->create();
        $contact = Contact::create(['whatsapp_id' => '51900000002', 'nombre_whatsapp' => 'Beto']);
        $conv = Conversation::create(['contact_id' => $contact->id, 'estado' => 'humano']);
        $order = Order::create(['conversation_id' => $conv->id, 'contact_id' => $contact->id, 'client_name' => 'Beto', 'phone' => '1',
            'address' => 'x', 'district' => 'y', 'order_details' => 'z', 'subtotal' => 10, 'total' => 10,
            'seller_type' => 'humano', 'repartidor_id' => $rep->id, 'status' => 'en_ruta']);

        $photo = fn () => UploadedFile::fake()->image('entrega.jpg');

        $this->actingAs($other)->post("/delivery/orders/{$order->id}/complete", ['evidence' => $photo()])->assertForbidden();

        $this->actingAs($rep)->post("/delivery/orders/{$order->id}/complete", ['evidence' => $photo()])->assertRedirect();
        $order->refresh();
        $this->assertSame('entregado', $order->status);
        $this->assertNotNull($order->delivered_at);
        $this->assertNotNull($order->delivery_evidence_photo);

        // No se puede volver a cerrar un pedido ya entregado.
        $this->actingAs($rep)->post("/delivery/orders/{$order->id}/complete", ['evidence' => $photo()])->assertSessionHasErrors('order');
    }
}
