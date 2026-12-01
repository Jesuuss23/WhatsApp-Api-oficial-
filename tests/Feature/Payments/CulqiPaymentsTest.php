<?php

namespace Tests\Feature\Payments;

use App\Models\AiAlert;
use App\Models\AiSetting;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\CulqiEvent;
use App\Models\CulqiSetting;
use App\Models\Message;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentLink;
use App\Models\PaymentMethod;
use App\Models\User;
use App\Services\Payments\PaymentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class CulqiPaymentsTest extends TestCase
{
    use RefreshDatabase;

    private Order $order;

    private Conversation $conversation;

    protected function setUp(): void
    {
        parent::setUp();
        Event::fake();

        config([
            'services.whatsapp.token' => 'token-de-prueba-largo',
            'services.whatsapp.phone_number_id' => '123',
        ]);

        CulqiSetting::current()->update([
            'is_enabled' => true,
            'mode' => 'test',
            'public_key_test' => 'pk_test_123',
            'secret_key_test' => 'sk_test_secreta',
            'enabled_methods' => ['tarjeta'],
        ]);

        $contact = Contact::create(['whatsapp_id' => '51911111111', 'nombre_whatsapp' => 'Rosa']);
        $this->conversation = Conversation::create(['contact_id' => $contact->id, 'estado' => 'bot']);
        $method = PaymentMethod::create(['type' => 'culqi', 'title' => 'Pago en línea', 'is_active' => true]);

        $this->order = Order::create([
            'conversation_id' => $this->conversation->id,
            'contact_id' => $contact->id,
            'seller_type' => 'ia',
            'client_name' => 'Rosa Pérez',
            'phone' => '51911111111',
            'address' => 'Av. 1',
            'district' => 'SJL',
            'order_details' => '2 x Cuy',
            'items' => [['product_id' => 1, 'nombre' => 'Cuy', 'unidad' => 'unidad', 'cantidad' => 2, 'precio_unitario' => 45, 'total_linea' => 90]],
            'subtotal' => 90,
            'delivery_cost' => 1.5,
            'total' => 91.5,
            'payment_method_id' => $method->id,
            'status' => 'pendiente_pago',
        ]);
    }

    private function fakeCulqi(array $routes = []): void
    {
        Http::fake($routes + [
            'graph.facebook.com/*' => fn () => Http::response(['messages' => [['id' => 'wamid.'.uniqid('', true)]]]),
        ]);
    }

    private static function charge(string $id = 'chr_test_1', int $amount = 9150, string $outcome = 'venta_exitosa', array $metadata = []): array
    {
        return [
            'object' => 'charge',
            'id' => $id,
            'amount' => $amount,
            'currency_code' => 'PEN',
            'outcome' => ['type' => $outcome, 'user_message' => $outcome === 'venta_exitosa' ? 'Su compra ha sido exitosa.' : 'Tu tarjeta no tiene fondos suficientes.'],
            'metadata' => $metadata,
            'source' => ['id' => 'tkn_test_abc', 'card_number' => '411111******1111'],
        ];
    }

    private function link(): PaymentLink
    {
        return app(PaymentService::class)->linkFor($this->order);
    }

    private function culqiRequests(string $path = ''): array
    {
        return Http::recorded(fn (Request $r) => str_contains($r->url(), 'api.culqi.com/v2'.$path))->map(fn ($p) => $p[0])->values()->all();
    }

    // ------------------------------------------------------------------

    public function test_card_payment_marks_the_order_paid_and_notifies_the_customer(): void
    {
        $this->fakeCulqi(['api.culqi.com/v2/charges' => Http::response(self::charge(), 201)]);
        $link = $this->link();

        $this->get("/pagar/{$link->token}")->assertOk()
            ->assertInertia(fn ($page) => $page->component('Pay/Show')->where('state', 'payable')->where('checkout.amount', 9150)->missing('checkout.secret'));

        $this->postJson("/pagar/{$link->token}/cobrar", ['token_id' => 'tkn_test_abc', 'email' => 'rosa@example.com'])
            ->assertOk()->assertJson(['paid' => true]);

        $request = $this->culqiRequests('/charges')[0];
        $this->assertSame('Bearer sk_test_secreta', $request->header('Authorization')[0]);
        $this->assertSame(9150, $request->data()['amount']);
        $this->assertSame('tkn_test_abc', $request->data()['source_id']);
        $this->assertSame((string) $link->id, $request->data()['metadata']['payment_link_id']);

        $order = $this->order->fresh();
        $this->assertSame('aprobado_delivery', $order->status);
        $this->assertNotNull($order->paid_at);
        $this->assertSame('paid', $link->fresh()->status);
        $this->assertSame('paid', Payment::sole()->status);
        $this->assertSame('chr_test_1', Payment::sole()->external_id);
        $this->assertSame(1, AiAlert::where('type', 'pago_confirmado')->count());

        $notice = Message::where('origin', 'system')->sole();
        $this->assertStringContainsString('91.50', $notice->texto_cuerpo);
        $this->assertStringContainsString('#'.$order->id, $notice->texto_cuerpo);

        $this->get("/pagar/{$link->token}")->assertInertia(fn ($page) => $page->where('state', 'paid')->where('checkout', null));
    }

    public function test_a_paid_link_cannot_be_charged_twice(): void
    {
        $this->fakeCulqi(['api.culqi.com/v2/charges' => Http::response(self::charge(), 201)]);
        $link = $this->link();

        $this->postJson("/pagar/{$link->token}/cobrar", ['token_id' => 'tkn_test_abc', 'email' => 'rosa@example.com'])->assertOk();
        $this->postJson("/pagar/{$link->token}/cobrar", ['token_id' => 'tkn_test_def', 'email' => 'rosa@example.com'])->assertStatus(422);

        $this->assertCount(1, $this->culqiRequests('/charges'));
        $this->assertSame(1, Payment::count());
    }

    public function test_expired_link_shows_a_clear_message_and_cannot_be_paid(): void
    {
        $this->fakeCulqi();
        $link = $this->link();
        $link->update(['expires_at' => now()->subMinute()]);

        $this->get("/pagar/{$link->token}")->assertInertia(fn ($page) => $page->where('state', 'expired')->where('checkout', null));
        $this->postJson("/pagar/{$link->token}/cobrar", ['token_id' => 'tkn_test_abc', 'email' => 'rosa@example.com'])
            ->assertStatus(422)->assertJsonFragment(['message' => 'Este link de pago venció. Pide uno nuevo por WhatsApp.']);

        $this->assertCount(0, $this->culqiRequests());
    }

    public function test_unknown_token_is_not_found(): void
    {
        $this->get('/pagar/'.str_repeat('a', 48))->assertNotFound();
        $this->get('/pagar/../../etc')->assertNotFound();
    }

    public function test_declined_card_keeps_the_order_pending(): void
    {
        $this->fakeCulqi(['api.culqi.com/v2/charges' => Http::response(self::charge('chr_test_x', 9150, 'venta_denegada'), 201)]);
        $link = $this->link();

        $this->postJson("/pagar/{$link->token}/cobrar", ['token_id' => 'tkn_test_abc', 'email' => 'rosa@example.com'])
            ->assertStatus(422)->assertJsonFragment(['message' => 'Tu tarjeta no tiene fondos suficientes.']);

        $this->assertSame('pendiente_pago', $this->order->fresh()->status);
        $this->assertSame('failed', Payment::sole()->status);
        $this->assertSame('active', $link->fresh()->status);
    }

    public function test_culqi_rejection_error_is_shown_to_the_customer(): void
    {
        $this->fakeCulqi(['api.culqi.com/v2/charges' => Http::response(['object' => 'error', 'type' => 'card_error', 'user_message' => 'Tu tarjeta fue rechazada.', 'merchant_message' => 'stolen_card'], 402)]);
        $link = $this->link();

        $this->postJson("/pagar/{$link->token}/cobrar", ['token_id' => 'tkn_test_abc', 'email' => 'rosa@example.com'])
            ->assertStatus(422)->assertJsonFragment(['message' => 'Tu tarjeta fue rechazada.']);
        $this->assertSame('pendiente_pago', $this->order->fresh()->status);
    }

    public function test_amount_mismatch_never_marks_the_order_paid(): void
    {
        $this->fakeCulqi(['api.culqi.com/v2/charges' => Http::response(self::charge('chr_test_1', 100), 201)]);
        $link = $this->link();

        $this->postJson("/pagar/{$link->token}/cobrar", ['token_id' => 'tkn_test_abc', 'email' => 'rosa@example.com']);

        $this->assertSame('pendiente_pago', $this->order->fresh()->status);
        $this->assertSame('review', Payment::sole()->status);
        $this->assertSame(1, AiAlert::where('severity', 'critica')->count());
    }

    // ------------------------------------------------------------------
    // Órdenes (Yape, billeteras, PagoEfectivo) y webhook
    // ------------------------------------------------------------------

    public function test_prepare_creates_one_culqi_order_when_non_card_methods_are_enabled(): void
    {
        CulqiSetting::current()->update(['enabled_methods' => ['tarjeta', 'yape', 'agente']]);
        $this->fakeCulqi(['api.culqi.com/v2/orders' => Http::response(['object' => 'order', 'id' => 'ord_test_1', 'state' => 'pending', 'amount' => 9150], 201)]);
        $link = $this->link();

        $this->postJson("/pagar/{$link->token}/preparar", ['email' => 'rosa@example.com'])->assertOk()->assertJson(['order_id' => 'ord_test_1']);
        $this->postJson("/pagar/{$link->token}/preparar", ['email' => 'rosa@example.com'])->assertOk()->assertJson(['order_id' => 'ord_test_1']);

        $requests = $this->culqiRequests('/orders');
        $this->assertCount(1, $requests);
        $body = $requests[0]->data();
        $this->assertSame(9150, $body['amount']);
        $this->assertSame('rosa@example.com', $body['client_details']['email']);
        $this->assertSame('+51911111111', $body['client_details']['phone_number']);
        $this->assertSame($link->expires_at->getTimestamp(), $body['expiration_date']);
    }

    public function test_webhook_with_wrong_token_is_rejected(): void
    {
        $this->postJson('/webhook/culqi/token-falso', ['type' => 'order.status.changed', 'data' => ['id' => 'ord_test_1']])->assertNotFound();
        $this->assertDatabaseCount('culqi_events', 0);
    }

    public function test_forged_webhook_does_not_mark_anything_paid_unless_culqi_confirms(): void
    {
        $link = $this->link();
        $link->update(['culqi_order_id' => 'ord_test_1']);
        // El cuerpo dice "paid", pero la API de Culqi responde que sigue pendiente.
        $this->fakeCulqi(['api.culqi.com/v2/orders/ord_test_1' => Http::response(['object' => 'order', 'id' => 'ord_test_1', 'state' => 'pending', 'amount' => 9150])]);

        $token = CulqiSetting::current()->webhook_token;
        $this->postJson("/webhook/culqi/{$token}", [
            'object' => 'event', 'id' => 'evt_test_1', 'type' => 'order.status.changed',
            'data' => json_encode(['object' => 'order', 'id' => 'ord_test_1', 'state' => 'paid', 'amount' => 9150]),
        ])->assertOk();

        $this->assertSame('pendiente_pago', $this->order->fresh()->status);
        $this->assertDatabaseCount('payments', 0);
        $this->assertSame('ignored', CulqiEvent::sole()->status);
    }

    public function test_confirmed_order_webhook_pays_once_even_if_repeated(): void
    {
        $link = $this->link();
        $link->update(['culqi_order_id' => 'ord_test_1']);
        $this->fakeCulqi(['api.culqi.com/v2/orders/ord_test_1' => Http::response(['object' => 'order', 'id' => 'ord_test_1', 'state' => 'paid', 'amount' => 9150])]);

        $token = CulqiSetting::current()->webhook_token;
        $event = ['object' => 'event', 'id' => 'evt_test_2', 'type' => 'order.status.changed', 'data' => ['id' => 'ord_test_1']];
        $this->postJson("/webhook/culqi/{$token}", $event)->assertOk();
        $this->postJson("/webhook/culqi/{$token}", $event)->assertOk();

        $this->assertSame('aprobado_delivery', $this->order->fresh()->status);
        $this->assertSame(1, Payment::count());
        $this->assertSame('orden_culqi', Payment::sole()->method);
        $this->assertSame(1, Message::where('origin', 'system')->count());
        $this->assertNotNull(CulqiSetting::current()->last_webhook_at);
    }

    public function test_charge_webhook_is_verified_through_the_api(): void
    {
        $link = $this->link();
        $this->fakeCulqi(['api.culqi.com/v2/charges/chr_test_9' => Http::response(self::charge('chr_test_9', 9150, 'venta_exitosa', ['payment_link_id' => (string) $link->id]))]);

        $token = CulqiSetting::current()->webhook_token;
        $this->postJson("/webhook/culqi/{$token}", ['type' => 'charge.creation.succeeded', 'data' => json_encode(['id' => 'chr_test_9'])])->assertOk();

        $this->assertSame('aprobado_delivery', $this->order->fresh()->status);
        $this->assertSame('chr_test_9', Payment::sole()->external_id);
    }

    public function test_page_check_confirms_a_paid_culqi_order(): void
    {
        $link = $this->link();
        $link->update(['culqi_order_id' => 'ord_test_1']);
        $this->fakeCulqi(['api.culqi.com/v2/orders/ord_test_1' => Http::response(['object' => 'order', 'id' => 'ord_test_1', 'state' => 'paid', 'amount' => 9150])]);

        $this->postJson("/pagar/{$link->token}/verificar")->assertOk()->assertJson(['paid' => true]);
        $this->assertSame('aprobado_delivery', $this->order->fresh()->status);
    }

    // ------------------------------------------------------------------
    // Links
    // ------------------------------------------------------------------

    public function test_link_is_reused_while_valid_and_replaced_when_total_changes(): void
    {
        $first = $this->link();
        $this->assertSame($first->id, $this->link()->id);

        $this->order->update(['total' => 100]);
        $second = $this->link();

        $this->assertNotSame($first->id, $second->id);
        $this->assertSame('cancelled', $first->fresh()->status);
        $this->assertSame(100.0, $second->amount);
        $this->assertSame(48, strlen($second->token));
    }

    public function test_agent_can_create_a_link_for_a_pending_order(): void
    {
        $agent = User::factory()->role('Asesor')->create();

        $url = $this->actingAs($agent)->postJson("/orders/{$this->order->id}/payment-link")->assertOk()->json('url');
        $this->assertSame(PaymentLink::sole()->url(), $url);

        $this->order->update(['status' => 'entregado']);
        $this->actingAs($agent)->postJson("/orders/{$this->order->id}/payment-link")->assertStatus(422);
    }

    public function test_ai_sends_the_payment_link(): void
    {
        AiSetting::current()->update(['provider' => 'openai', 'api_key' => 'sk-test', 'debounce_seconds' => 0]);
        $this->fakeCulqi([
            'api.openai.com/*' => Http::sequence()
                ->push(['choices' => [['message' => ['content' => null, 'tool_calls' => [['id' => 'c1', 'type' => 'function', 'function' => ['name' => 'enviar_link_pago', 'arguments' => '{}']]]]]]])
                ->push(['choices' => [['message' => ['content' => 'Te envié el link de pago 👇']]]]),
        ]);

        $incoming = Message::create(['conversation_id' => $this->conversation->id, 'contact_id' => $this->conversation->contact_id, 'direccion' => 'incoming', 'tipo' => 'text', 'estado' => 'read', 'texto_cuerpo' => 'quiero pagar con tarjeta']);
        app()->call([new \App\Jobs\ProcessAiResponseJob($this->conversation->id, $incoming->id), 'handle']);

        $link = PaymentLink::sole();
        $sent = Message::where('origin', 'ai')->orderBy('id')->pluck('texto_cuerpo')->all();
        $this->assertSame('Te envié el link de pago 👇', $sent[0]);
        $this->assertStringContainsString($link->url(), $sent[1]);
        $this->assertStringContainsString('91.50', $sent[1]);
    }

    public function test_ai_does_not_offer_online_payment_when_culqi_is_off(): void
    {
        CulqiSetting::current()->update(['is_enabled' => false]);

        $result = app(\App\Services\Ai\AiToolbox::class)->execute('metodos_pago', [], new \App\Services\Ai\TurnContext($this->conversation));

        $this->assertSame([], collect($result['metodos'])->where('tipo', 'culqi')->all());
    }

    // ------------------------------------------------------------------
    // Pagos manuales, conciliación y reembolsos
    // ------------------------------------------------------------------

    public function test_manual_proof_can_be_approved_from_the_payments_panel(): void
    {
        $this->fakeCulqi();
        $supervisor = User::factory()->role('Supervisor')->create();
        $this->order->update(['status' => 'pago_revision', 'payment_proof_photo' => 'whatsapp/images/pago.jpg']);
        $payment = app(PaymentService::class)->registerProof($this->order, 'whatsapp/images/pago.jpg');

        $this->actingAs($supervisor)->get('/payments?status=review')->assertOk()
            ->assertInertia(fn ($page) => $page->component('Payments/Index')->has('payments.data', 1));

        $this->actingAs($supervisor)->post("/payments/{$payment->id}/approve")->assertRedirect();

        $this->assertSame('paid', $payment->fresh()->status);
        $this->assertSame($supervisor->id, $payment->fresh()->reviewed_by);
        $this->assertSame('aprobado_delivery', $this->order->fresh()->status);
        $this->assertSame(1, Message::where('origin', 'system')->count());
    }

    public function test_manual_proof_can_be_rejected(): void
    {
        $supervisor = User::factory()->role('Supervisor')->create();
        $payment = app(PaymentService::class)->registerProof($this->order, 'whatsapp/images/pago.jpg');

        $this->actingAs($supervisor)->post("/payments/{$payment->id}/reject", ['reason' => 'Monto incorrecto'])->assertRedirect();

        $this->assertSame('rejected', $payment->fresh()->status);
        $this->assertSame('rechazado', $this->order->fresh()->status);
    }

    public function test_refund_goes_to_culqi_and_updates_the_payment(): void
    {
        $this->fakeCulqi([
            'api.culqi.com/v2/charges' => Http::response(self::charge(), 201),
            'api.culqi.com/v2/refunds' => Http::response(['object' => 'refund', 'id' => 'ref_test_1', 'amount' => 9150], 201),
        ]);
        $link = $this->link();
        $this->postJson("/pagar/{$link->token}/cobrar", ['token_id' => 'tkn_test_abc', 'email' => 'rosa@example.com']);

        $admin = User::factory()->admin()->create();
        $supervisor = User::factory()->role('Supervisor')->create();
        $payment = Payment::sole();

        $this->actingAs($supervisor)->post("/payments/{$payment->id}/refund")->assertForbidden();
        $this->actingAs($admin)->post("/payments/{$payment->id}/refund", ['amount' => 50])->assertRedirect();

        $this->assertSame(5000, $this->culqiRequests('/refunds')[0]->data()['amount']);
        $this->assertSame('chr_test_1', $this->culqiRequests('/refunds')[0]->data()['charge_id']);
        $this->assertSame('partially_refunded', $payment->fresh()->status);
        $this->assertSame(50.0, $payment->fresh()->refunded_amount);
    }

    // ------------------------------------------------------------------
    // Configuración
    // ------------------------------------------------------------------

    public function test_culqi_settings_are_admin_only_encrypted_and_hidden(): void
    {
        $this->fakeCulqi();
        $supervisor = User::factory()->role('Supervisor')->create();
        $admin = User::factory()->admin()->create();

        $this->actingAs($supervisor)->get('/settings/culqi')->assertForbidden();

        $payload = [
            'is_enabled' => true, 'mode' => 'live',
            'public_key_test' => 'pk_test_123', 'public_key_live' => 'pk_live_456',
            'secret_key_live' => 'sk_live_super_secreta_789',
            'enabled_methods' => ['tarjeta', 'yape'], 'link_expiration_hours' => 12,
        ];
        $this->actingAs($admin)->put('/settings/culqi', $payload)->assertRedirect()->assertSessionHasNoErrors();

        $raw = DB::table('culqi_settings')->first();
        $this->assertStringNotContainsString('sk_live_super', $raw->secret_key_live);
        $this->assertSame('sk_live_super_secreta_789', CulqiSetting::current()->secretKey());
        $this->assertSame('pk_live_456', CulqiSetting::current()->publicKey());

        // En blanco conserva la llave guardada.
        $this->actingAs($admin)->put('/settings/culqi', ['secret_key_live' => ''] + $payload)->assertRedirect();
        $this->assertSame('sk_live_super_secreta_789', CulqiSetting::current()->secret_key_live);

        $page = $this->actingAs($admin)->get('/settings/culqi');
        $page->assertOk();
        $this->assertStringNotContainsString('sk_live_super_secreta_789', $page->getContent());
        $this->assertStringNotContainsString('sk_live_super_secreta_789', json_encode(\App\Models\AuditLog::all()));
    }

    public function test_live_mode_requires_live_keys(): void
    {
        CulqiSetting::current()->update(['public_key_live' => null, 'secret_key_live' => null]);
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)->put('/settings/culqi', [
            'is_enabled' => true, 'mode' => 'live', 'enabled_methods' => ['tarjeta'], 'link_expiration_hours' => 24,
        ])->assertSessionHasErrors('mode');

        $this->assertSame('test', CulqiSetting::current()->mode);
    }

    public function test_key_check_reports_invalid_keys(): void
    {
        $this->fakeCulqi(['api.culqi.com/v2/charges*' => Http::response(['object' => 'error', 'merchant_message' => 'Llave inválida'], 401)]);
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)->post('/settings/culqi/test')->assertSessionHas('error');
        $this->assertSame('Llave inválida', CulqiSetting::current()->last_error);
    }
}
