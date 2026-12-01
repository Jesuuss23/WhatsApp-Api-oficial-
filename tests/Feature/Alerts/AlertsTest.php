<?php

namespace Tests\Feature\Alerts;

use App\Jobs\SendAlertExternallyJob;
use App\Jobs\SendWebPushJob;
use App\Models\AiAlert;
use App\Models\AlertRule;
use App\Models\AlertSetting;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Order;
use App\Models\PushSubscription;
use App\Models\User;
use App\Models\WhatsAppAccount;
use App\Notifications\SystemAlert;
use App\Services\Alerts\AlertService;
use App\Services\Alerts\HealthMonitor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class AlertsTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $supervisor;

    private User $asesor;

    private User $repartidor;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->admin()->create();
        $this->supervisor = User::factory()->role('Supervisor')->create();
        $this->asesor = User::factory()->role('Asesor')->create();
        $this->repartidor = User::factory()->role('Repartidor')->create();

        config([
            'services.whatsapp.token' => 'token-de-prueba-largo',
            'services.whatsapp.phone_number_id' => '123',
        ]);
    }

    private function conversation(): Conversation
    {
        $contact = Contact::create(['whatsapp_id' => '51911111111', 'nombre_whatsapp' => 'Rosa']);

        return Conversation::create(['contact_id' => $contact->id, 'estado' => 'bot']);
    }

    public function test_alert_reaches_users_by_role_and_admin(): void
    {
        Notification::fake();
        Bus::fake();

        $count = app(AlertService::class)->send('payment_review', 'Pago por validar', 'Pedido #1');

        $this->assertSame(3, $count);
        Notification::assertSentTo([$this->admin, $this->supervisor, $this->asesor], SystemAlert::class);
        Notification::assertNotSentTo($this->repartidor, SystemAlert::class);
        Bus::assertDispatched(SendWebPushJob::class, fn ($job) => count($job->userIds) === 3);
    }

    public function test_alert_is_stored_and_broadcast_instantly(): void
    {
        app(AlertService::class)->send('payment_confirmed', 'Pago confirmado', 'S/ 91.50', ['url' => '/chat/1']);

        $notification = $this->asesor->notifications()->first();
        $this->assertNotNull($notification);
        $this->assertSame('payment_confirmed', $notification->data['alert_type']);
        $this->assertSame('/chat/1', $notification->data['url']);

        $broadcast = (new SystemAlert(['title' => 'x']))->toBroadcast($this->asesor);
        $this->assertSame('sync', $broadcast->connection);
    }

    public function test_muted_type_is_not_delivered(): void
    {
        Notification::fake();
        $this->asesor->update(['muted_alert_types' => ['payment_review']]);

        app(AlertService::class)->send('payment_review', 'Pago por validar', 'x');

        Notification::assertNotSentTo($this->asesor, SystemAlert::class);
        Notification::assertSentTo($this->supervisor, SystemAlert::class);
    }

    public function test_inactive_users_and_disabled_rules_get_nothing(): void
    {
        Notification::fake();
        $this->asesor->update(['activo' => false]);
        AlertRule::create(['type' => 'order_created', 'is_active' => false, 'roles' => ['Asesor'], 'user_ids' => [], 'channels' => ['panel'], 'severity' => 'media']);

        $this->assertSame(0, app(AlertService::class)->send('order_created', 'Pedido', 'x'));
        app(AlertService::class)->send('payment_review', 'Pago', 'x');

        Notification::assertNotSentTo($this->asesor, SystemAlert::class);
    }

    public function test_rule_can_add_specific_users_and_channels(): void
    {
        Notification::fake();
        Bus::fake();
        AlertRule::create(['type' => 'customer_upset', 'is_active' => true, 'roles' => [], 'user_ids' => [$this->repartidor->id], 'channels' => ['panel', 'email'], 'severity' => 'alta']);

        app(AlertService::class)->send('customer_upset', 'Reclamo', 'x');

        Notification::assertSentTo([$this->admin, $this->repartidor], SystemAlert::class);
        Notification::assertNotSentTo($this->supervisor, SystemAlert::class);
        Bus::assertNotDispatched(SendWebPushJob::class);
        Bus::assertDispatched(SendAlertExternallyJob::class, fn ($job) => $job->channel === 'email');
    }

    public function test_throttle_avoids_repeated_alerts(): void
    {
        Notification::fake();
        $service = app(AlertService::class);

        $this->assertSame(1, $service->send('queue_stuck', 'Cola', 'x', ['throttle_key' => 'stuck']));
        $this->assertSame(0, $service->send('queue_stuck', 'Cola', 'x', ['throttle_key' => 'stuck']));
    }

    public function test_ai_alert_triggers_team_alert(): void
    {
        Notification::fake();
        $conversation = $this->conversation();

        AiAlert::create([
            'conversation_id' => $conversation->id, 'type' => 'riesgo_reclamo', 'severity' => 'alta',
            'key_message' => 'Llegó frío', 'ai_context' => 'Cliente molesto por la demora', 'is_resolved' => false,
        ]);

        Notification::assertSentTo($this->supervisor, SystemAlert::class, fn ($n) => $n->payload['alert_type'] === 'customer_upset'
            && str_contains($n->payload['title'], 'Rosa')
            && $n->payload['url'] === "/chat/{$conversation->id}");
        Notification::assertNotSentTo($this->asesor, SystemAlert::class);
    }

    public function test_payment_mismatch_is_reported_as_failed_payment(): void
    {
        Notification::fake();
        $conversation = $this->conversation();

        AiAlert::create([
            'conversation_id' => $conversation->id, 'type' => 'pago_revision', 'severity' => 'critica',
            'key_message' => 'Pago Culqi', 'ai_context' => 'Monto distinto', 'is_resolved' => false,
        ]);

        Notification::assertSentTo($this->supervisor, SystemAlert::class, fn ($n) => $n->payload['alert_type'] === 'payment_failed' && $n->payload['severity'] === 'critica');
    }

    public function test_new_order_alerts_the_team(): void
    {
        Notification::fake();
        $conversation = $this->conversation();

        Order::create([
            'conversation_id' => $conversation->id, 'contact_id' => $conversation->contact_id, 'seller_type' => 'ia',
            'client_name' => 'Rosa Pérez', 'phone' => '51911111111', 'address' => 'Av. 1', 'district' => 'SJL',
            'order_details' => '2 x Cuy', 'subtotal' => 90, 'delivery_cost' => 0, 'total' => 90, 'status' => 'pendiente_pago',
        ]);

        Notification::assertSentTo($this->asesor, SystemAlert::class, fn ($n) => $n->payload['alert_type'] === 'order_created'
            && str_contains($n->payload['body'], '90.00'));
    }

    public function test_revoked_whatsapp_token_raises_critical_alert(): void
    {
        Notification::fake();
        Http::fake(['graph.facebook.com/*' => Http::response(['error' => ['code' => 190, 'message' => 'Error validating access token']], 401)]);

        $result = app(HealthMonitor::class)->checkWhatsApp();

        $this->assertSame('fail', $result['status']);
        Notification::assertSentTo($this->admin, SystemAlert::class, fn ($n) => $n->payload['alert_type'] === 'whatsapp_token_invalid' && $n->payload['severity'] === 'critica');
        Notification::assertNotSentTo($this->asesor, SystemAlert::class);
    }

    public function test_meta_outage_does_not_raise_token_alert(): void
    {
        Notification::fake();
        Http::fake(['graph.facebook.com/*' => Http::response(['error' => ['code' => 2, 'message' => 'Service unavailable']], 503)]);

        $this->assertSame('warn', app(HealthMonitor::class)->checkWhatsApp()['status']);
        Notification::assertNothingSent();
    }

    public function test_failed_send_with_invalid_token_alerts(): void
    {
        Notification::fake();
        Http::fake(['graph.facebook.com/*' => Http::response(['error' => ['code' => 190, 'message' => 'Invalid token']], 401)]);
        $conversation = $this->conversation();

        app(\App\Services\WhatsApp\OutboundMessageService::class)->queue($conversation, ['type' => 'text', 'text' => 'Hola']);

        Notification::assertSentTo($this->admin, SystemAlert::class, fn ($n) => $n->payload['alert_type'] === 'whatsapp_token_invalid');
    }

    public function test_silent_webhook_and_stuck_queue_are_detected(): void
    {
        Notification::fake();
        $account = WhatsAppAccount::create([
            'name' => 'Principal', 'phone_number_id' => '123', 'access_token' => 'token', 'app_secret' => 'secreto', 'verify_token' => 'verificar', 'is_active' => true,
            'is_default' => true, 'last_webhook_at' => now()->subHours(20),
        ]);
        AlertSetting::current()->update(['webhook_silence_hours' => 12]);

        $this->assertSame('fail', app(HealthMonitor::class)->checkWebhook(AlertSetting::current())['status']);

        // La prueba de vida de la cola se envió hace 10 minutos y nadie la procesó.
        \Illuminate\Support\Facades\Cache::forever('heartbeat:queue_sent', now()->subMinutes(10)->getTimestamp());
        \Illuminate\Support\Facades\Cache::forever('heartbeat:queue', now()->subMinutes(11)->getTimestamp());
        $this->assertSame('fail', app(HealthMonitor::class)->checkQueue()['status']);

        Notification::assertSentTo($this->admin, SystemAlert::class, fn ($n) => $n->payload['alert_type'] === 'webhook_silent');
        Notification::assertSentTo($this->admin, SystemAlert::class, fn ($n) => $n->payload['alert_type'] === 'queue_stuck');
        $this->assertNotNull($account->id);
    }

    public function test_invalid_culqi_keys_raise_alert(): void
    {
        Notification::fake();
        \App\Models\CulqiSetting::current()->update([
            'is_enabled' => true, 'mode' => 'live', 'public_key_live' => 'pk_live_1', 'secret_key_live' => 'sk_live_mala', 'enabled_methods' => ['tarjeta'],
        ]);
        Http::fake(['api.culqi.com/*' => Http::response(['object' => 'error', 'merchant_message' => 'Llave inválida'], 401)]);

        $this->assertSame('fail', app(HealthMonitor::class)->checkCulqi()['status']);
        Notification::assertSentTo($this->admin, SystemAlert::class, fn ($n) => $n->payload['alert_type'] === 'culqi_keys_invalid');
    }

    public function test_health_command_stores_results(): void
    {
        Http::fake(['graph.facebook.com/*' => Http::response(['display_phone_number' => '+51 1', 'verified_name' => 'Tienda'])]);

        $this->artisan('system:health')->assertSuccessful();

        $settings = AlertSetting::current();
        $this->assertSame('ok', $settings->health['whatsapp']['status']);
        $this->assertNotNull($settings->last_health_at);
    }

    public function test_bell_feed_and_mark_as_read(): void
    {
        app(AlertService::class)->send('payment_review', 'Pago por validar', 'x');
        app(AlertService::class)->send('order_created', 'Pedido', 'y');

        $this->actingAs($this->asesor)->getJson(route('notifications.feed'))
            ->assertOk()->assertJsonPath('unread', 2)->assertJsonCount(2, 'items');

        $id = $this->asesor->notifications()->first()->id;
        $this->actingAs($this->asesor)->postJson(route('notifications.read', $id))->assertOk();
        $this->assertSame(1, $this->asesor->unreadNotifications()->count());

        // No puede tocar las alertas de otro usuario.
        $other = $this->supervisor->notifications()->first()->id;
        $this->actingAs($this->asesor)->postJson(route('notifications.read', $other))->assertOk();
        $this->assertSame(2, $this->supervisor->unreadNotifications()->count());

        $this->actingAs($this->asesor)->postJson(route('notifications.read-all'))->assertOk();
        $this->assertSame(0, $this->asesor->unreadNotifications()->count());
    }

    public function test_user_can_mute_types_and_toggle_sound(): void
    {
        $this->actingAs($this->asesor)->put(route('notifications.preferences'), ['muted' => ['order_created'], 'sound' => false])
            ->assertRedirect();

        $this->asesor->refresh();
        $this->assertTrue($this->asesor->mutes('order_created'));
        $this->assertFalse($this->asesor->alert_sound);

        $this->actingAs($this->asesor)->put(route('notifications.preferences'), ['muted' => ['no_existe'], 'sound' => true])
            ->assertSessionHasErrors('muted.0');
    }

    public function test_push_subscription_is_saved_and_removed(): void
    {
        $payload = ['endpoint' => 'https://fcm.googleapis.com/fcm/send/abc', 'keys' => ['p256dh' => 'BPkey', 'auth' => 'authkey']];

        $this->actingAs($this->asesor)->postJson(route('push-subscriptions.store'), $payload)->assertOk();
        $this->assertSame($this->asesor->id, PushSubscription::first()->user_id);

        // El mismo navegador con otro usuario pasa al usuario nuevo.
        $this->actingAs($this->supervisor)->postJson(route('push-subscriptions.store'), $payload)->assertOk();
        $this->assertSame(1, PushSubscription::count());
        $this->assertSame($this->supervisor->id, PushSubscription::first()->user_id);

        $this->actingAs($this->supervisor)->deleteJson(route('push-subscriptions.destroy'), ['endpoint' => $payload['endpoint']])->assertOk();
        $this->assertSame(0, PushSubscription::count());

        $this->actingAs($this->asesor)->postJson(route('push-subscriptions.store'), ['endpoint' => 'http://inseguro.test', 'keys' => ['p256dh' => 'a', 'auth' => 'b']])
            ->assertUnprocessable();
    }

    public function test_vapid_keys_are_generated_and_private_key_hidden(): void
    {
        $settings = AlertSetting::current();

        $this->assertNotEmpty($settings->vapid_public_key);
        $this->assertNotEmpty($settings->vapid_private_key);
        $this->assertArrayNotHasKey('vapid_private_key', $settings->toArray());
        $this->assertNotSame($settings->vapid_private_key, DB::table('alert_settings')->value('vapid_private_key'));
    }

    public function test_only_admin_manages_rules(): void
    {
        $this->actingAs($this->supervisor)->get(route('settings.alerts.edit'))->assertForbidden();

        $rules = collect(config('alerts.types'))->map(fn ($t, $key) => [
            'type' => $key, 'is_active' => true, 'roles' => $t['roles'], 'user_ids' => [], 'channels' => $t['channels'], 'severity' => $t['severity'],
        ])->values()->all();
        $rules[0]['channels'] = ['panel'];
        $rules[0]['roles'] = ['Supervisor'];

        $this->actingAs($this->admin)->put(route('settings.alerts.update'), [
            'rules' => $rules,
            'settings' => ['whatsapp_number' => '+51987654321', 'email' => 'alertas@example.com', 'webhook_silence_hours' => 6],
        ])->assertSessionHasNoErrors();

        $rule = AlertRule::for($rules[0]['type']);
        $this->assertSame(['panel'], $rule->channels);
        $this->assertSame(['Supervisor'], $rule->roles);
        $this->assertSame('51987654321', AlertSetting::current()->whatsapp_number);
        $this->assertSame(6, AlertSetting::current()->webhook_silence_hours);
    }

    public function test_unread_count_is_shared_with_pages(): void
    {
        app(AlertService::class)->send('payment_review', 'Pago por validar', 'x');

        $this->actingAs($this->asesor)->get('/dashboard')
            ->assertInertia(fn ($page) => $page->where('alerts.unread', 1)->where('alerts.sound', true));
    }

    public function test_customer_message_pushes_to_the_assigned_agent_once_per_window(): void
    {
        Bus::fake([SendWebPushJob::class]);
        $conversation = $this->conversation();
        $conversation->update(['user_id' => $this->asesor->id, 'estado' => 'humano']);

        $incoming = fn (array $attrs) => \App\Models\Message::create($attrs + [
            'conversation_id' => $conversation->id, 'contact_id' => $conversation->contact_id,
            'direccion' => 'incoming', 'estado' => 'delivered', 'meta_message_id' => 'wamid.'.uniqid(),
        ]);

        $incoming(['tipo' => 'image']);
        $incoming(['tipo' => 'text', 'texto_cuerpo' => 'Hola otra vez']);

        Bus::assertDispatchedTimes(SendWebPushJob::class, 1);
        Bus::assertDispatched(SendWebPushJob::class, fn ($job) => $job->userIds === [$this->asesor->id]
            && $job->payload['title'] === 'Rosa' && $job->payload['body'] === '📷 Foto'
            && $job->payload['url'] === '/chat/'.$conversation->id);
        // Solo push: no llena la campana del panel.
        $this->assertSame(0, $this->asesor->notifications()->count());
    }

    public function test_customer_message_without_agent_or_closed_chat_does_not_push(): void
    {
        Bus::fake([SendWebPushJob::class]);
        $conversation = $this->conversation();

        \App\Models\Message::create(['conversation_id' => $conversation->id, 'contact_id' => $conversation->contact_id,
            'direccion' => 'incoming', 'tipo' => 'text', 'estado' => 'delivered', 'texto_cuerpo' => 'Hola', 'meta_message_id' => 'wamid.X1']);
        $conversation->update(['user_id' => $this->asesor->id, 'estado' => 'cerrada']);
        \App\Models\Message::create(['conversation_id' => $conversation->id, 'contact_id' => $conversation->contact_id,
            'direccion' => 'incoming', 'tipo' => 'text', 'estado' => 'delivered', 'texto_cuerpo' => 'Hola', 'meta_message_id' => 'wamid.X2']);

        Bus::assertNotDispatched(SendWebPushJob::class);
    }

    public function test_assigning_a_delivery_notifies_the_courier(): void
    {
        Bus::fake([SendWebPushJob::class]);
        $conversation = $this->conversation();
        $order = Order::create([
            'conversation_id' => $conversation->id, 'contact_id' => $conversation->contact_id, 'seller_type' => 'humano',
            'client_name' => 'Rosa Pérez', 'phone' => '51911111111', 'address' => 'Av. 1', 'district' => 'SJL',
            'order_details' => '2 x Cuy', 'subtotal' => 90, 'delivery_cost' => 0, 'total' => 90, 'status' => 'aprobado_delivery',
        ]);

        $order->update(['repartidor_id' => $this->repartidor->id]);

        Bus::assertDispatched(SendWebPushJob::class, fn ($job) => $job->userIds === [$this->repartidor->id]
            && $job->payload['alert_type'] === 'delivery_assigned' && $job->payload['body'] === 'Rosa Pérez · SJL · Av. 1');
        $this->assertSame(1, $this->repartidor->notifications()->count());
    }
}
