<?php

namespace Tests\Feature\Messaging;

use App\Jobs\MarkMessagesAsReadJob;
use App\Jobs\SendWhatsAppMessageJob;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\User;
use App\Models\WhatsAppAccount;
use App\Services\WhatsApp\MediaConverter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Plan 14 (parte 2): varios números de WhatsApp.
 */
class WhatsAppLinesTest extends TestCase
{
    use RefreshDatabase;

    private WhatsAppAccount $main;

    private WhatsAppAccount $store;

    private bool $subscribed = true;

    private string $platform = 'CLOUD_API';

    protected function setUp(): void
    {
        parent::setUp();
        Event::fake();
        Http::fake(fn (Request $r) => match (true) {
            str_contains($r->url(), '/messages') => Http::response(['messages' => [['id' => 'wamid.OUT'.Http::recorded()->count()]]]),
            str_contains($r->url(), '/subscribed_apps') => $r->method() === 'POST'
                ? Http::response(['success' => true])
                : Http::response(['data' => $this->subscribed ? [['whatsapp_business_api_data' => ['id' => '1', 'name' => 'CRM']]] : []]),
            default => Http::response(['display_phone_number' => '+51 987 000 111', 'verified_name' => 'Tienda', 'platform_type' => $this->platform, 'status' => 'CONNECTED']),
        });

        $this->main = WhatsAppAccount::create([
            'name' => 'Principal', 'phone_number_id' => '1111111111', 'business_account_id' => '9000000000',
            'access_token' => 'EAAG-token-principal-muy-largo', 'app_secret' => 'secreto-principal', 'verify_token' => 'verifica-principal',
            'is_default' => true, 'is_active' => true,
        ]);
        // Segundo número en la misma app: solo su Phone Number ID.
        $this->store = WhatsAppAccount::create(['name' => 'Tienda', 'phone_number_id' => '2222222222', 'is_default' => false, 'is_active' => true]);
    }

    private function webhook(string $phoneNumberId, string $id, string $secret = 'secreto-principal')
    {
        $body = json_encode(['entry' => [['changes' => [['value' => [
            'metadata' => ['phone_number_id' => $phoneNumberId, 'display_phone_number' => '51900000000'],
            'contacts' => [['wa_id' => '51911111111', 'profile' => ['name' => 'Rosa']]],
            'messages' => [['from' => '51911111111', 'id' => $id, 'type' => 'text', 'text' => ['body' => 'Hola']]],
        ]]]]]]);

        return $this->call('POST', '/webhook/whatsapp', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, $secret),
        ], $body);
    }

    private function reply(Conversation $conversation): Message
    {
        $message = Message::create([
            'conversation_id' => $conversation->id, 'contact_id' => $conversation->contact_id,
            'direccion' => 'outgoing', 'tipo' => 'text', 'estado' => 'pending', 'texto_cuerpo' => 'Gracias',
            'outbound_payload' => ['type' => 'text', 'text' => 'Gracias'],
        ]);
        (new SendWhatsAppMessageJob($message->id))->handle(app(MediaConverter::class));

        return $message->fresh();
    }

    private function sentTo(string $phoneNumberId): int
    {
        return count(Http::recorded(fn (Request $r) => str_contains($r->url(), "/{$phoneNumberId}/messages")));
    }

    public function test_chat_is_answered_from_the_number_the_customer_wrote_to(): void
    {
        $this->webhook('2222222222', 'wamid.IN1')->assertOk();

        $conversation = Conversation::sole();
        $this->assertSame($this->store->id, $conversation->whatsapp_account_id);
        $this->assertSame($this->store->id, Message::where('meta_message_id', 'wamid.IN1')->value('whatsapp_account_id'));
        $this->assertNotNull($this->store->fresh()->last_webhook_at);
        $this->assertNull($this->main->fresh()->last_webhook_at);

        $before = $this->sentTo('2222222222'); // la bienvenida automática ya salió por la tienda
        $this->assertSame(0, $this->sentTo('1111111111'));
        $sent = $this->reply($conversation);
        $this->assertSame('sent', $sent->estado);
        $this->assertSame($this->store->id, $sent->whatsapp_account_id);
        $this->assertSame($before + 1, $this->sentTo('2222222222'));
        Http::assertSent(fn (Request $r) => str_contains($r->url(), '/2222222222/messages') && $r->hasHeader('Authorization', 'Bearer EAAG-token-principal-muy-largo'));

        // Escribe luego al principal: el chat sigue por ahí.
        $this->webhook('1111111111', 'wamid.IN2')->assertOk();
        $this->assertSame($this->main->id, $conversation->fresh()->whatsapp_account_id);
        $before = $this->sentTo('1111111111');
        $this->reply($conversation);
        $this->assertSame($before + 1, $this->sentTo('1111111111'));
    }

    public function test_read_receipt_goes_through_the_line_that_received_the_message(): void
    {
        $this->webhook('2222222222', 'wamid.IN1')->assertOk();
        (new MarkMessagesAsReadJob(Conversation::sole()->id))->handle();

        Http::assertSent(fn (Request $r) => str_contains($r->url(), '/2222222222/messages') && ($r['status'] ?? null) === 'read');
    }

    public function test_each_line_can_sign_with_its_own_app_secret(): void
    {
        $this->store->update(['app_secret' => 'secreto-tienda', 'verify_token' => 'verifica-tienda']);

        $this->webhook('2222222222', 'wamid.IN1', 'secreto-tienda')->assertOk();
        $this->webhook('2222222222', 'wamid.IN2', 'secreto-principal')->assertOk();
        $this->webhook('2222222222', 'wamid.IN3', 'otro')->assertForbidden();

        $this->get('/webhook/whatsapp?hub_mode=subscribe&hub_verify_token=verifica-tienda&hub_challenge=ok')->assertOk()->assertSee('ok');
        $this->get('/webhook/whatsapp?hub_mode=subscribe&hub_verify_token=nada&hub_challenge=ok')->assertForbidden();
    }

    public function test_new_chat_starts_from_the_chosen_number(): void
    {
        $agent = User::factory()->admin()->create();

        $this->actingAs($agent)->post(route('chat.new-conversation'), [
            'phone' => '51922222222', 'template_name' => 'bienvenida', 'language' => 'es', 'whatsapp_account_id' => $this->store->id,
        ])->assertRedirect();

        $this->assertSame($this->store->id, Conversation::sole()->whatsapp_account_id);
        $this->assertSame(1, $this->sentTo('2222222222'));
        $this->assertSame(0, $this->sentTo('1111111111'));
    }

    public function test_inbox_shows_and_filters_by_line(): void
    {
        $agent = User::factory()->admin()->create();
        $mainChat = Conversation::create(['contact_id' => Contact::create(['whatsapp_id' => '51933333333'])->id, 'estado' => 'bot']);
        $storeChat = Conversation::create(['contact_id' => Contact::create(['whatsapp_id' => '51944444444'])->id, 'estado' => 'bot', 'whatsapp_account_id' => $this->store->id]);

        $this->actingAs($agent)->get('/chat?linea='.$this->store->id)->assertOk()
            ->assertInertia(fn ($page) => $page->has('inbox.lines', 2)->where('inbox.lines.0.name', 'Principal')
                ->has('conversations.items', 1)->where('conversations.items.0.id', $storeChat->id)->where('conversations.items.0.line_id', $this->store->id));

        $this->actingAs($agent)->get('/chat?linea='.$this->main->id)->assertOk()
            ->assertInertia(fn ($page) => $page->has('conversations.items', 1)->where('conversations.items.0.id', $mainChat->id));
    }

    public function test_admin_adds_edits_and_pauses_a_number(): void
    {
        $admin = User::factory()->admin()->create();
        $this->store->delete();

        $this->actingAs($admin)->post(route('settings.whatsapp.lines.store'), ['name' => 'Mayoristas', 'phone_number_id' => '3333333333'])
            ->assertSessionHas('success');
        $line = WhatsAppAccount::where('phone_number_id', '3333333333')->sole();
        $this->assertFalse($line->is_default);
        $this->assertNull($line->access_token);

        $this->actingAs($admin)->post(route('settings.whatsapp.lines.store'), ['name' => 'Otra', 'phone_number_id' => '1111111111'])
            ->assertSessionHasErrors('phone_number_id');

        $this->actingAs($admin)->get('/settings/whatsapp')->assertOk()
            ->assertInertia(fn ($page) => $page->has('lines', 1)->where('lines.0.name', 'Mayoristas')->where('lines.0.own_token', false)->missing('lines.0.access_token'));

        $chat = Conversation::create(['contact_id' => Contact::create(['whatsapp_id' => '51955555555'])->id, 'estado' => 'humano', 'whatsapp_account_id' => $line->id]);
        $this->actingAs($admin)->post(route('settings.whatsapp.lines.toggle', $line))->assertSessionHas('success');
        $this->assertFalse($line->fresh()->is_active);
        $this->assertNull($chat->fresh()->whatsapp_account_id, 'sus chats siguen por la principal');

        $this->reply($chat);
        $this->assertSame(1, $this->sentTo('1111111111'));

        $this->actingAs($admin)->post(route('settings.whatsapp.lines.toggle', $this->main))->assertStatus(422);
    }

    public function test_line_test_fetches_details_with_inherited_token(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)->post(route('settings.whatsapp.lines.test', $this->store))->assertSessionHas('success');
        $this->assertSame('+51 987 000 111', $this->store->fresh()->display_phone_number);
        Http::assertSent(fn (Request $r) => str_contains($r->url(), '/2222222222?') && $r->hasHeader('Authorization', 'Bearer EAAG-token-principal-muy-largo'));
    }

    public function test_line_test_subscribes_the_app_when_meta_is_not_sending_webhooks(): void
    {
        $this->subscribed = false;
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)->post(route('settings.whatsapp.lines.test', $this->store))
            ->assertSessionHas('success', fn ($msg) => str_contains($msg, 'ya quedó suscrita'));
        Http::assertSent(fn (Request $r) => $r->method() === 'POST' && str_contains($r->url(), '/9000000000/subscribed_apps'));
    }

    public function test_line_test_warns_when_the_number_is_not_on_the_cloud_api(): void
    {
        $this->platform = 'ON_PREMISE';
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)->post(route('settings.whatsapp.lines.test', $this->store))
            ->assertSessionHas('error', fn ($msg) => str_contains($msg, 'no va a recibir') && str_contains($msg, 'API de la nube'));
    }

    public function test_rejected_and_unknown_webhooks_show_up_in_settings(): void
    {
        $admin = User::factory()->admin()->create();
        $this->webhook('2222222222', 'wamid.IN1', 'secreto-de-otra-app')->assertForbidden();
        $this->webhook('5555555555', 'wamid.IN2')->assertOk();

        $this->actingAs($admin)->get('/settings/whatsapp')->assertOk()
            ->assertInertia(fn ($page) => $page->where('webhookDiagnostics.rejected.phone_ids', ['2222222222'])
                ->where('webhookDiagnostics.rejected.count', 1)
                ->where('webhookDiagnostics.unknown.phone_ids', ['5555555555']));
    }

    public function test_paused_line_is_reported_as_not_receiving(): void
    {
        $this->store->update(['is_active' => false]);
        $this->webhook('2222222222', 'wamid.IN1')->assertOk();

        $this->assertSame(['2222222222'], \App\Services\WhatsApp\WebhookDiagnostics::summary()['unknown']['phone_ids']);
    }

    public function test_extra_line_can_store_its_own_app_secret(): void
    {
        $admin = User::factory()->admin()->create();
        $route = route('settings.whatsapp.lines.update', $this->store);

        $this->actingAs($admin)->put($route, ['name' => 'Tienda', 'phone_number_id' => '2222222222', 'app_secret' => 'abcdef0123456789abcdef0123456789'])
            ->assertSessionHasNoErrors();
        $this->assertSame('abcdef0123456789abcdef0123456789', $this->store->fresh()->app_secret);

        $this->actingAs($admin)->put($route, ['name' => 'Tienda 2', 'phone_number_id' => '2222222222', 'app_secret' => ''])->assertSessionHasNoErrors();
        $this->assertSame('abcdef0123456789abcdef0123456789', $this->store->fresh()->app_secret, 'en blanco conserva el guardado');

        $this->actingAs($admin)->put($route, ['name' => 'Tienda', 'phone_number_id' => '2222222222', 'app_secret' => 'no válido!'])->assertSessionHasErrors('app_secret');

        $this->actingAs($admin)->get('/settings/whatsapp')->assertInertia(fn ($page) => $page->where('lines.0.own_secret', true)->missing('lines.0.app_secret'));
        $this->webhook('2222222222', 'wamid.IN1', 'abcdef0123456789abcdef0123456789')->assertOk();
    }

    public function test_only_admins_manage_numbers(): void
    {
        $agent = User::factory()->role('Asesor')->create();
        $this->actingAs($agent)->post(route('settings.whatsapp.lines.store'), ['name' => 'X', 'phone_number_id' => '4444444444'])->assertForbidden();
    }
}
