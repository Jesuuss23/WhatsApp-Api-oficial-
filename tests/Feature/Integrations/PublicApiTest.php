<?php

namespace Tests\Feature\Integrations;

use App\Models\ApiClient;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\Order;
use App\Models\Tag;
use App\Models\User;
use App\Models\WebhookDelivery;
use App\Models\WebhookEndpoint;
use App\Services\Integrations\Webhooks;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Seguridad, PR 4: API pública /api/v1 con tokens por permisos (solo hash),
 * validación con esquemas JSON y webhooks salientes firmados.
 */
class PublicApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Event::fake([\App\Events\MessageSent::class, \App\Events\ConversationUpdated::class]);
        config([
            'services.whatsapp.token' => 'token-de-prueba-largo', 'services.whatsapp.phone_number_id' => '123',
            'catalog.allow_private_hosts' => true, // los dominios de prueba no resuelven
        ]);
        Http::fake([
            'graph.facebook.com/*' => fn () => Http::response(['messages' => [['id' => 'wamid.'.uniqid()]]]),
            'hooks.ejemplo.pe/*' => Http::response(['ok' => true]),
            'caido.ejemplo.pe/*' => Http::response('caído', 503),
        ]);
    }

    private function token(array $abilities, ?int $days = null, ?ApiClient &$client = null): string
    {
        $client = ApiClient::create(['name' => 'Facturación', 'abilities' => $abilities]);

        return $client->issueToken($days);
    }

    private function api(string $token)
    {
        app('auth')->forgetGuards(); // cada petición real resuelve el token desde cero
        $this->defaultHeaders = []; // sin cabeceras de la petición anterior (Idempotency-Key)

        return $this->withToken($token)->withHeader('Accept', 'application/json');
    }

    public function test_tokens_are_stored_hashed_and_limited_to_their_permissions(): void
    {
        $token = $this->token(['contacts:read'], client: $client);
        [, $plain] = explode('|', $token, 2);
        $this->assertNotSame($plain, DB::table('personal_access_tokens')->value('token'));
        $this->assertSame(hash('sha256', $plain), DB::table('personal_access_tokens')->value('token'));

        $this->getJson('/api/v1/me')->assertUnauthorized();
        $this->api('1|inventado')->getJson('/api/v1/me')->assertUnauthorized();
        $this->api($token)->getJson('/api/v1/me')->assertOk()->assertJsonPath('data.client', 'Facturación')->assertJsonPath('data.abilities', ['contacts:read']);
        $this->api($token)->getJson('/api/v1/contacts')->assertOk();
        $this->api($token)->postJson('/api/v1/messages', [])->assertForbidden()->assertJsonPath('required_ability', 'messages:send');
        $this->assertNotNull($client->fresh()->last_used_at);

        // Una sesión del panel no sirve como token.
        $this->actingAs(User::factory()->admin()->create())->getJson('/api/v1/me')->assertUnauthorized();
    }

    public function test_expired_rotated_or_disabled_tokens_stop_working(): void
    {
        $token = $this->token(['contacts:read'], 30, $client);
        $this->travel(31)->days();
        $this->api($token)->getJson('/api/v1/me')->assertUnauthorized();
        $this->travelBack();

        $new = $client->issueToken();
        $this->api($token)->getJson('/api/v1/me')->assertUnauthorized();
        $this->api($new)->getJson('/api/v1/me')->assertOk();

        $client->update(['is_active' => false]);
        $this->api($new)->getJson('/api/v1/me')->assertUnauthorized();
    }

    public function test_contacts_are_upserted_after_validating_against_the_json_schema(): void
    {
        $token = $this->token(['contacts:read', 'contacts:write']);
        Tag::create(['nombre' => 'Cliente frecuente', 'color_hex' => '#00aa00']);

        $this->api($token)->postJson('/api/v1/contacts', ['phone' => 'abc', 'extra' => 1])->assertUnprocessable()
            ->assertJsonStructure(['message', 'schema', 'errors' => ['phone']])
            ->assertJsonPath('schema', url('/api/v1/schemas/contact.upsert'));

        $this->api($token)->postJson('/api/v1/contacts', ['phone' => '+51987654321', 'name' => 'Rosa', 'tags' => ['Cliente frecuente', 'Inventada']])
            ->assertCreated()->assertJsonPath('data.phone', '51987654321')->assertJsonPath('data.name', 'Rosa')
            ->assertJsonPath('data.tags', ['Cliente frecuente'])->assertJsonCount(1, 'warnings');
        $this->api($token)->postJson('/api/v1/contacts', ['phone' => '51987654321', 'name' => 'Rosa Pérez'])->assertOk();
        $this->assertSame(1, Contact::count());

        $this->api($token)->getJson('/api/v1/contacts?search=pérez')->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.name', 'Rosa Pérez');
        $this->api($token)->getJson('/api/v1/schemas/message.send')->assertOk()->assertHeader('Content-Type', 'application/schema+json');
        $this->api($token)->getJson('/api/v1/schemas/..%2F..%2F.env')->assertNotFound();
    }

    public function test_messages_respect_the_24_hour_window_and_an_idempotency_key(): void
    {
        $token = $this->token(['messages:send', 'conversations:read']);

        $this->api($token)->postJson('/api/v1/messages', ['to' => '51987654321', 'type' => 'text'])->assertUnprocessable()->assertJsonStructure(['errors']);
        $this->api($token)->postJson('/api/v1/messages', ['to' => '51987654321', 'type' => 'text', 'text' => 'Hola'])
            ->assertUnprocessable()->assertJsonPath('message', fn ($m) => str_contains($m, '24 h'));

        $send = fn () => $this->api($token)->withHeader('Idempotency-Key', 'pedido-1024')->postJson('/api/v1/messages', [
            'to' => '51987654321', 'type' => 'template', 'template' => ['name' => 'pedido_listo', 'params' => ['Rosa']],
        ]);
        $first = $send()->assertStatus(202)->assertJsonPath('data.origin', 'api')->json('data.id');
        $send()->assertStatus(202)->assertJsonPath('data.id', $first)->assertJsonPath('idempotent_replay', true);
        $this->assertSame(1, Message::where('origin', 'api')->count());
        Http::assertSent(fn (HttpRequest $r) => str_contains($r->url(), 'graph.facebook.com') && ($r['template']['name'] ?? null) === 'pedido_listo');

        // Con el cliente escribiendo hace poco, se puede mandar texto.
        $conversation = Conversation::sole();
        Message::create(['conversation_id' => $conversation->id, 'contact_id' => $conversation->contact_id, 'direccion' => 'incoming', 'tipo' => 'text', 'estado' => 'delivered', 'texto_cuerpo' => 'Gracias']);
        $this->api($token)->postJson('/api/v1/messages', ['to' => '51987654321', 'type' => 'text', 'text' => 'De nada'])->assertStatus(202);

        $this->api($token)->getJson("/api/v1/conversations/{$conversation->id}/messages")->assertOk()
            ->assertJsonPath('data.0.text', 'De nada')->assertJsonPath('data.1.direction', 'in');
    }

    public function test_orders_use_the_same_shape_as_the_order_integration(): void
    {
        $token = $this->token(['orders:read']);
        $contact = Contact::create(['whatsapp_id' => '51911111111']);
        $conversation = Conversation::create(['contact_id' => $contact->id, 'estado' => 'humano']);
        $order = Order::create(['conversation_id' => $conversation->id, 'contact_id' => $contact->id, 'client_name' => 'Rosa', 'phone' => '51911111111', 'address' => 'Av. 1',
            'district' => 'SJL', 'order_details' => 'x', 'seller_type' => 'humano', 'subtotal' => 10, 'total' => 10, 'status' => 'pendiente_pago']);

        $this->api($token)->getJson('/api/v1/orders?status=pendiente_pago')->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.customer.name', 'Rosa');
        $this->api($token)->getJson("/api/v1/orders/{$order->id}")->assertOk()->assertJsonPath('data.total', 10);
    }

    public function test_webhooks_are_signed_and_retried(): void
    {
        $hook = WebhookEndpoint::create(['name' => 'CRM', 'url' => 'https://hooks.ejemplo.pe/crm', 'events' => ['message.received', 'contact.created']]);
        $down = WebhookEndpoint::create(['name' => 'Caído', 'url' => 'https://caido.ejemplo.pe/x', 'events' => ['message.received']]);
        WebhookEndpoint::create(['name' => 'Pedidos', 'url' => 'https://hooks.ejemplo.pe/pedidos', 'events' => ['order.created']]);

        $contact = Contact::create(['whatsapp_id' => '51922222222', 'nombre_whatsapp' => 'Luis']);
        $conversation = Conversation::create(['contact_id' => $contact->id, 'estado' => 'bot']);
        Message::create(['conversation_id' => $conversation->id, 'contact_id' => $contact->id, 'direccion' => 'incoming', 'tipo' => 'text', 'estado' => 'delivered', 'texto_cuerpo' => 'Hola']);
        Message::create(['conversation_id' => $conversation->id, 'contact_id' => $contact->id, 'direccion' => 'outgoing', 'tipo' => 'text', 'estado' => 'sent', 'texto_cuerpo' => 'No avisa']);

        $this->assertSame(['contact.created', 'message.received'], $hook->deliveries()->orderBy('id')->pluck('event')->all());
        $this->assertSame(['sent', 'sent'], $hook->deliveries()->pluck('status')->all());
        Http::assertSent(function (HttpRequest $r) use ($hook) {
            if ($r->url() !== 'https://hooks.ejemplo.pe/crm' || $r->header('X-Crm-Event')[0] !== 'message.received') {
                return false;
            }
            $expected = 'sha256='.hash_hmac('sha256', $r->header('X-Crm-Timestamp')[0].'.'.$r->body(), $hook->signing_secret);

            return hash_equals($expected, $r->header('X-Crm-Signature')[0]) && $r['data']['message']['text'] === 'Hola' && $r['data']['contact']['name'] === 'Luis';
        });
        Http::assertNotSent(fn (HttpRequest $r) => str_contains($r->url(), '/pedidos'));

        // El que falla queda para reintentar con espera creciente.
        $failed = $down->deliveries()->sole();
        $this->assertSame('pending', $failed->status);
        $this->assertSame(503, $failed->last_status);
        $this->assertEqualsWithDelta(now()->addMinute()->timestamp, $failed->next_attempt_at->timestamp, 5);
        $this->assertSame(1, $down->fresh()->consecutive_failures);

        $this->travel(2)->minutes();
        $this->assertSame(1, app(Webhooks::class)->retryDue());
        $this->assertSame(2, $failed->fresh()->attempts);
    }

    public function test_only_the_superadmin_manages_tokens_and_secrets_are_shown_once(): void
    {
        $admin = User::factory()->administrator()->create();
        $super = User::factory()->admin()->create();

        $this->actingAs($admin)->get(route('settings.api.index'))->assertForbidden();

        $this->actingAs($super)->post(route('settings.api.clients.store'), ['name' => 'ERP', 'abilities' => ['orders:read', 'inventado']])->assertSessionHasErrors('abilities.1');
        $this->actingAs($super)->post(route('settings.api.clients.store'), ['name' => 'ERP', 'abilities' => ['orders:read'], 'expires_in_days' => 365])
            ->assertSessionHas('secret', fn ($s) => str_contains($s['value'], '|'));
        $client = ApiClient::sole();
        $this->assertTrue($client->tokens()->sole()->expires_at->isFuture());

        config(['catalog.allow_private_hosts' => false]);
        $this->actingAs($super)->post(route('settings.api.webhooks.store'), ['name' => 'X', 'url' => 'http://127.0.0.1/hook', 'events' => ['order.created']])->assertSessionHasErrors('url');
        config(['catalog.allow_private_hosts' => true]);
        $this->actingAs($super)->post(route('settings.api.webhooks.store'), ['name' => 'X', 'url' => 'https://hooks.ejemplo.pe/x', 'events' => ['order.created']])
            ->assertSessionHas('secret', fn ($s) => str_starts_with($s['value'], 'whsec_'));
        $endpoint = WebhookEndpoint::sole();
        $this->actingAs($super)->post(route('settings.api.webhooks.test', $endpoint))->assertSessionHas('success', fn ($m) => str_contains($m, '200'));

        $this->actingAs($super)->get(route('settings.api.index'))->assertInertia(fn ($p) => $p->component('Settings/Api')
            ->where('clients.0.name', 'ERP')->missing('clients.0.token.token')->where('endpoints.0.url', 'https://hooks.ejemplo.pe/x')->missing('endpoints.0.signing_secret'));
        $this->actingAs($super)->get(route('settings.api.docs'))->assertOk();

        $this->actingAs($super)->delete(route('settings.api.clients.destroy', $client))->assertSessionHas('success');
        $this->assertSame(0, DB::table('personal_access_tokens')->count());
    }
}
