<?php

namespace Tests\Feature\Messaging;

use App\Jobs\SendWhatsAppMessageJob;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

class OutgoingMessagesTest extends TestCase
{
    use RefreshDatabase;

    private User $asesor;

    private Conversation $conversation;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.whatsapp.token' => 'token-de-prueba-largo',
            'services.whatsapp.phone_number_id' => '123456789',
        ]);
        Event::fake();

        $this->asesor = User::factory()->role('Asesor')->create();
        $contact = Contact::create(['whatsapp_id' => '51922222222']);
        $this->conversation = Conversation::create(['contact_id' => $contact->id, 'estado' => 'humano']);
    }

    private function send(array $data)
    {
        return $this->actingAs($this->asesor)->postJson("/chat/{$this->conversation->id}/send", $data);
    }

    public function test_message_is_saved_as_pending_and_queued_immediately(): void
    {
        Queue::fake();

        $response = $this->send(['client_id' => (string) Str::uuid(), 'message' => 'Hola'])
            ->assertCreated()
            ->assertJsonPath('message.status', 'pending');

        $this->assertDatabaseHas('messages', ['id' => $response->json('message.id'), 'estado' => 'pending']);
        Queue::assertPushed(SendWhatsAppMessageJob::class, 1);
    }

    public function test_double_click_with_same_client_id_sends_only_once(): void
    {
        Queue::fake();
        $clientId = (string) Str::uuid();

        $first = $this->send(['client_id' => $clientId, 'message' => 'Hola'])->assertCreated();
        $second = $this->send(['client_id' => $clientId, 'message' => 'Hola'])->assertOk();

        $this->assertSame($first->json('message.id'), $second->json('message.id'));
        $this->assertSame(1, Message::count());
        Queue::assertPushed(SendWhatsAppMessageJob::class, 1);
    }

    public function test_job_sends_to_meta_and_marks_sent(): void
    {
        Http::fake(['graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.NEW']]])]);

        $id = $this->send(['client_id' => (string) Str::uuid(), 'message' => 'Hola'])->json('message.id');

        $message = Message::find($id);
        $this->assertSame('sent', $message->estado);
        $this->assertSame('wamid.NEW', $message->meta_message_id);
        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => $request['text']['body'] === 'Hola' && $request['to'] === '51922222222');
    }

    public function test_permanent_error_marks_failed_with_reason(): void
    {
        Http::fake(['graph.facebook.com/*' => Http::response(['error' => ['code' => 190, 'message' => 'Invalid OAuth access token']], 401)]);

        $id = $this->send(['client_id' => (string) Str::uuid(), 'message' => 'Hola'])->json('message.id');

        $message = Message::find($id);
        $this->assertSame('failed', $message->estado);
        $this->assertSame('190', $message->error_code);
        $this->assertStringContainsString('token', $message->error_message);
    }

    public function test_failed_message_can_be_retried(): void
    {
        Http::fakeSequence('graph.facebook.com/*')
            ->push(['error' => ['code' => 190, 'message' => 'expired']], 401)
            ->push(['messages' => [['id' => 'wamid.RETRY']]]);

        $id = $this->send(['client_id' => (string) Str::uuid(), 'message' => 'Hola'])->json('message.id');
        $this->assertSame('failed', Message::find($id)->estado);

        $this->actingAs($this->asesor)->postJson("/chat/messages/{$id}/retry")->assertOk();

        $message = Message::find($id);
        $this->assertSame('sent', $message->estado);
        $this->assertSame('wamid.RETRY', $message->meta_message_id);
        $this->assertSame(1, Message::count());
    }

    public function test_job_never_resends_a_message_that_already_has_meta_id(): void
    {
        Http::fake();
        $message = Message::create([
            'conversation_id' => $this->conversation->id,
            'contact_id' => $this->conversation->contact_id,
            'meta_message_id' => 'wamid.YA',
            'direccion' => 'outgoing',
            'tipo' => 'text',
            'estado' => 'pending',
            'outbound_payload' => ['type' => 'text', 'text' => 'Hola'],
        ]);

        SendWhatsAppMessageJob::dispatchSync($message->id);

        Http::assertNothingSent();
    }

    public function test_gallery_file_must_belong_to_our_storage(): void
    {
        Queue::fake();

        $this->send(['client_id' => (string) Str::uuid(), 'tipo' => 'image', 'file_url' => 'https://evil.example.com/x.jpg'])
            ->assertStatus(422);

        $this->assertSame(0, Message::count());
    }

    public function test_reply_quotes_meta_message(): void
    {
        Http::fake(['graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.R']]])]);
        $original = Message::create([
            'conversation_id' => $this->conversation->id,
            'contact_id' => $this->conversation->contact_id,
            'meta_message_id' => 'wamid.ORIG',
            'direccion' => 'incoming',
            'tipo' => 'text',
            'estado' => 'delivered',
            'texto_cuerpo' => '¿Precio?',
        ]);

        $this->send(['client_id' => (string) Str::uuid(), 'message' => 'S/ 10', 'reply_to' => $original->id]);

        Http::assertSent(fn ($request) => ($request['context']['message_id'] ?? null) === 'wamid.ORIG');
    }

    public function test_chat_view_reports_24h_window(): void
    {
        $this->actingAs($this->asesor)->get("/chat/{$this->conversation->id}")
            ->assertInertia(fn ($page) => $page->component('Chat/Inbox')->where('active.window_open', false));

        Message::create([
            'conversation_id' => $this->conversation->id,
            'contact_id' => $this->conversation->contact_id,
            'direccion' => 'incoming',
            'tipo' => 'text',
            'estado' => 'delivered',
            'texto_cuerpo' => 'Hola',
        ]);

        Queue::fake();
        $this->actingAs($this->asesor)->get("/chat/{$this->conversation->id}")
            ->assertInertia(fn ($page) => $page->component('Chat/Inbox')->where('active.window_open', true));
    }
}
