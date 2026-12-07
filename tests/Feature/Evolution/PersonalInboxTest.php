<?php

namespace Tests\Feature\Evolution;

use App\Jobs\ProcessAiResponseJob;
use App\Jobs\SendWhatsAppMessageJob;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\EvolutionSetting;
use App\Models\EvolutionWebhookEvent;
use App\Models\Message;
use App\Models\MessageAttachment;
use App\Models\PersonalAccount;
use App\Models\PersonalMessage;
use App\Models\User;
use App\Services\Evolution\PersonalInbox;
use App\Services\WhatsApp\MediaConverter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Bandeja única: los números personales (Evolution) entran al chat como una
 * línea más, los atiende el equipo (sin IA) y las respuestas salen por el mismo número.
 */
class PersonalInboxTest extends TestCase
{
    use RefreshDatabase;

    private PersonalAccount $account;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        Event::fake([\App\Events\MessageReceived::class, \App\Events\MessageSent::class, \App\Events\MessageStatusUpdated::class, \App\Events\ConversationUpdated::class]);
        Storage::fake('public');
        Http::fake(fn (Request $r) => match (true) {
            str_contains($r->url(), '/message/send') => Http::response(['key' => ['id' => 'EVO-OUT-1', 'fromMe' => true]], 201),
            str_contains($r->url(), 'graph.facebook.com') => Http::response(['messages' => [['id' => 'wamid.1']]]),
            str_contains($r->url(), '/chat/getBase64FromMediaMessage/') => Http::response(['base64' => base64_encode('JPEGDATA'), 'mimetype' => 'image/jpeg', 'fileName' => null]),
            default => Http::response(['status' => 'SUCCESS']),
        });
        EvolutionSetting::create(['base_url' => 'https://evo.test', 'api_key' => 'GLOBAL-KEY']);
        $this->owner = User::factory()->role('Asesor')->create();
        $this->account = PersonalAccount::create([
            'name' => 'Celular ventas', 'user_id' => $this->owner->id, 'instance_token' => 'TOK', 'status' => 'connected',
            'min_delay_seconds' => 5, 'max_delay_seconds' => 9, 'daily_limit' => 100,
        ]);
    }

    private function upsert(array $item)
    {
        $response = $this->postJson(route('webhooks.evolution', $this->account->webhook_token), [
            'event' => 'messages.upsert', 'instance' => $this->account->instance_name, 'data' => $item,
        ], ['x-crm-token' => $this->account->webhook_token])->assertOk();
        $this->assertNull(EvolutionWebhookEvent::latest('id')->value('error'), 'el aviso se procesa sin errores');

        return $response;
    }

    private function text(string $id, string $body, string $jid = '51987654321@s.whatsapp.net', bool $fromMe = false, array $key = []): array
    {
        return ['key' => ['remoteJid' => $jid, 'fromMe' => $fromMe, 'id' => $id] + $key, 'pushName' => 'Rosa', 'message' => ['conversation' => $body], 'messageTimestamp' => now()->timestamp];
    }

    public function test_an_incoming_message_opens_a_chat_for_the_team_without_ai(): void
    {
        Bus::fake([ProcessAiResponseJob::class]);

        $this->upsert($this->text('AAA1', 'Hola, ¿tienen pollo entero?'));

        $conversation = Conversation::firstOrFail();
        $this->assertSame('humano', $conversation->estado, 'lo atiende el equipo');
        $this->assertSame($this->account->id, $conversation->personal_account_id);
        $message = Message::firstOrFail();
        $this->assertSame('incoming', $message->direccion);
        $this->assertSame('Hola, ¿tienen pollo entero?', $message->texto_cuerpo);
        $this->assertSame('evo:AAA1', $message->meta_message_id);
        $this->assertSame($this->account->id, $message->personal_account_id);
        $this->assertSame('Rosa', Contact::first()->nombre_whatsapp);
        Bus::assertNotDispatched(ProcessAiResponseJob::class);

        // El mismo aviso repetido no duplica el mensaje.
        $this->upsert($this->text('AAA1', 'Hola, ¿tienen pollo entero?'));
        $this->assertSame(1, Message::count());
    }

    public function test_groups_status_and_lid_chats_are_handled(): void
    {
        $this->upsert($this->text('G1', 'Hola grupo', '120363111@g.us'));
        $this->upsert($this->text('S1', 'estado', 'status@broadcast'));
        $this->assertSame(0, Message::count(), 'grupos y estados no entran');

        $this->upsert($this->text('L1', 'Escribo desde un chat nuevo', '1234567890@lid', key: ['remoteJidAlt' => '51911111111@s.whatsapp.net']));
        $this->assertSame('51911111111', Contact::sole()->whatsapp_id);

        // Reacciones y avisos del sistema no son mensajes del chat.
        $this->upsert(['key' => ['remoteJid' => '51911111111@s.whatsapp.net', 'fromMe' => false, 'id' => 'R1'], 'message' => ['reactionMessage' => ['text' => '👍']]]);
        $this->assertSame(1, Message::count());
    }

    public function test_photos_are_downloaded_from_evolution(): void
    {
        $this->upsert(['key' => ['remoteJid' => '51987654321@s.whatsapp.net', 'fromMe' => false, 'id' => 'IMG1'], 'message' => [
            'imageMessage' => ['caption' => 'Mi comprobante', 'mimetype' => 'image/jpeg'],
        ]]);

        $message = Message::sole();
        $this->assertSame('image', $message->tipo);
        $attachment = MessageAttachment::sole();
        $this->assertSame($message->id, $attachment->message_id);
        $this->assertStringStartsWith('evolution/received/images/', $attachment->ruta_archivo);
        $this->assertSame('JPEGDATA', Storage::disk('public')->get($attachment->ruta_archivo));
        Http::assertSent(fn (Request $r) => str_contains($r->url(), '/chat/getBase64FromMediaMessage/') && $r['message']['key']['id'] === 'IMG1');
    }

    public function test_a_reply_from_the_inbox_goes_out_by_the_same_number_and_its_status_comes_back(): void
    {
        $this->upsert($this->text('AAA1', 'Hola'));
        $conversation = Conversation::sole();

        $response = $this->actingAs($this->owner)->postJson(route('chat.send', $conversation->id), ['message' => 'Sí, a S/ 25 el kilo'])->assertSuccessful();
        $message = Message::findOrFail($response->json('message.id'));

        $queued = PersonalMessage::sole();
        $this->assertSame($message->id, $queued->message_id);
        $this->assertSame('Sí, a S/ 25 el kilo', $queued->body);
        $this->assertSame('51987654321', $queued->remote_jid);
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'graph.facebook.com'));

        // La cola del número lo envía (aquí la cola es inmediata) y el estado vuelve al chat.
        $message->refresh();
        $this->assertSame('sent', $message->estado);
        $this->assertSame('evo:EVO-OUT-1', $message->meta_message_id);

        // Entregado y leído llegan por MESSAGES_UPDATE.
        $this->postJson(route('webhooks.evolution', $this->account->webhook_token), [
            'event' => 'messages.update', 'instance' => $this->account->instance_name,
            'data' => ['keyId' => 'EVO-OUT-1', 'remoteJid' => '51987654321@s.whatsapp.net', 'fromMe' => true, 'status' => 'READ'],
        ], ['x-crm-token' => $this->account->webhook_token])->assertOk();
        $this->assertSame('read', $message->fresh()->estado);

        // El aviso de «mensaje enviado desde el teléfono» de ese mismo envío no se duplica.
        $this->upsert($this->text('EVO-OUT-1', 'Sí, a S/ 25 el kilo', fromMe: true));
        $this->assertSame(2, Message::count());
    }

    public function test_messages_written_on_the_phone_are_kept_in_the_chat(): void
    {
        $this->upsert($this->text('AAA1', 'Hola'));
        $this->upsert($this->text('PHONE1', 'Te escribo desde el celular', fromMe: true));

        $message = Message::where('meta_message_id', 'evo:PHONE1')->sole();
        $this->assertSame('outgoing', $message->direccion);
        $this->assertSame('phone', $message->origin);
        $this->assertSame('Te escribo desde el celular', $message->texto_cuerpo);

        // Un chat que no empezó el cliente no se abre.
        $this->upsert($this->text('PHONE2', 'Hola primo', '51900000000@s.whatsapp.net', fromMe: true));
        $this->assertSame(1, Conversation::count());
    }

    public function test_a_disconnected_number_fails_the_reply_with_a_clear_reason(): void
    {
        $this->upsert($this->text('AAA1', 'Hola'));
        $this->account->update(['status' => 'disconnected']);

        $response = $this->actingAs($this->owner)->postJson(route('chat.send', Conversation::sole()->id), ['message' => 'Hola'])->assertSuccessful();

        $message = Message::findOrFail($response->json('message.id'));
        $this->assertSame('failed', $message->estado);
        $this->assertStringContainsString('desconectado', $message->error_message);
        $this->assertSame(0, PersonalMessage::count());
    }

    public function test_automatic_notices_keep_using_the_official_line(): void
    {
        config(['services.whatsapp.token' => 'token-de-prueba-largo', 'services.whatsapp.phone_number_id' => '123']);
        $this->upsert($this->text('AAA1', 'Hola'));
        $conversation = Conversation::sole();

        [$message] = app(\App\Services\WhatsApp\OutboundMessageService::class)->queue($conversation, ['type' => 'text', 'text' => 'Tu pedido salió']);
        (new SendWhatsAppMessageJob($message->id))->handle(app(MediaConverter::class));

        $this->assertSame(0, PersonalMessage::count());
        $this->assertSame('wamid.1', $message->fresh()->meta_message_id);
    }

    public function test_the_official_line_takes_over_when_the_customer_writes_there(): void
    {
        $this->upsert($this->text('AAA1', 'Hola'));
        $conversation = Conversation::sole();

        app(\App\Services\WebhookService::class)->processPersonal($this->account, PersonalInbox::normalize(['conversation' => 'otra'], 'AAA2', '51987654321'), null);
        $this->assertSame($this->account->id, $conversation->fresh()->personal_account_id);

        app(\App\Services\WebhookService::class)->process(['entry' => [['changes' => [['value' => [
            'contacts' => [['profile' => ['name' => 'Rosa'], 'wa_id' => '51987654321']],
            'messages' => [['from' => '51987654321', 'id' => 'wamid.IN', 'timestamp' => now()->timestamp, 'type' => 'text', 'text' => ['body' => 'Ahora por la oficial']]],
        ]]]]]]);
        $this->assertTrue(Message::where('meta_message_id', 'wamid.IN')->exists());
        $this->assertNull($conversation->fresh()->personal_account_id, 'se responde por la oficial');
    }

    public function test_only_users_of_the_number_see_its_chats(): void
    {
        $this->upsert($this->text('AAA1', 'Hola'));
        $conversation = Conversation::sole();
        $other = User::factory()->role('Asesor')->create();
        $admin = User::factory()->admin()->create();

        $this->actingAs($other)->getJson(route('chat.list'))->assertOk()->assertJsonCount(0, 'items');
        $this->actingAs($other)->get(route('chat.show', $conversation->id))->assertNotFound();
        $this->actingAs($other)->postJson(route('chat.send', $conversation->id), ['message' => 'x'])->assertNotFound();

        $this->actingAs($this->owner)->getJson(route('chat.list'))->assertOk()->assertJsonPath('items.0.personal_line', 'Celular ventas');
        $this->actingAs($this->owner)->getJson(route('chat.list', ['linea' => 1]))->assertOk()->assertJsonCount(0, 'items');
        $this->actingAs($this->owner)->getJson(route('chat.list', ['personal' => $this->account->id]))->assertOk()->assertJsonCount(1, 'items');

        $this->account->users()->attach($other->id);
        $this->actingAs($other)->getJson(route('chat.list'))->assertOk()->assertJsonCount(1, 'items');
        $this->actingAs($admin)->get(route('chat.show', $conversation->id))->assertOk()
            ->assertInertia(fn ($page) => $page->where('active.personal_line_id', $this->account->id)->where('active.window_open', true));
    }

    public function test_the_webhooks_of_existing_numbers_can_be_updated_to_receive_messages(): void
    {
        $this->artisan('personal-whatsapp:sync-webhooks')->assertSuccessful();

        Http::assertSent(fn (Request $r) => str_contains($r->url(), '/webhook/set/'.$this->account->instance_name)
            && in_array('MESSAGES_UPSERT', $r['webhook']['events'], true));
    }

    public function test_line_tabs_count_unread_chats_per_line_for_each_user(): void
    {
        $this->upsert($this->text('AAA1', 'Hola'));
        $official = Contact::create(['whatsapp_id' => '51922222222', 'contador_sin_leer' => 2]);
        Conversation::create(['contact_id' => $official->id, 'estado' => 'bot']);
        $other = User::factory()->role('Asesor')->create();

        $this->actingAs($this->owner)->getJson(route('chat.line-counts'))->assertOk()
            ->assertJsonPath('all', 2)
            ->assertJsonPath('personal.'.$this->account->id, 1);
        $this->actingAs($other)->getJson(route('chat.line-counts'))->assertOk()
            ->assertJsonPath('all', 1)
            ->assertJsonMissingPath('personal.'.$this->account->id);

        $this->actingAs($this->owner)->get(route('chat.index'))->assertOk()
            ->assertInertia(fn ($page) => $page->where('inbox.personal.0.name', 'Celular ventas')->where('inbox.unread', 2));
        $this->actingAs($other)->get(route('chat.index'))->assertOk()
            ->assertInertia(fn ($page) => $page->where('inbox.personal', [])->where('inbox.unread', 1));
    }
}
