<?php

namespace Tests\Feature\Messaging;

use App\Jobs\ProcessWhatsAppWebhookJob;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\WhatsAppWebhookEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class IncomingWebhookTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.whatsapp.app_secret' => 'secreto']);
        Http::fake();
        Event::fake();
    }

    private function postWebhook(array $value)
    {
        $body = json_encode(['entry' => [['changes' => [['value' => $value]]]]]);

        return $this->call('POST', '/webhook/whatsapp', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, 'secreto'),
        ], $body);
    }

    private function incoming(string $id = 'wamid.IN1'): array
    {
        return [
            'contacts' => [['wa_id' => '51911111111', 'profile' => ['name' => 'Rosa']]],
            'messages' => [['from' => '51911111111', 'id' => $id, 'type' => 'text', 'text' => ['body' => 'Hola']]],
        ];
    }

    public function test_webhook_is_stored_and_processed_in_queue(): void
    {
        Queue::fake();

        $this->postWebhook($this->incoming())->assertOk();

        $this->assertDatabaseCount('whatsapp_webhook_events', 1);
        $this->assertDatabaseCount('messages', 0);
        Queue::assertPushed(ProcessWhatsAppWebhookJob::class);
    }

    public function test_repeated_delivery_from_meta_does_not_duplicate_messages(): void
    {
        $this->postWebhook($this->incoming())->assertOk();
        $this->postWebhook($this->incoming())->assertOk();

        $this->assertSame(1, Message::where('meta_message_id', 'wamid.IN1')->count());
        $this->assertSame(2, WhatsAppWebhookEvent::where('status', 'processed')->count());
    }

    private function outgoing(string $status = 'pending'): Message
    {
        $contact = Contact::create(['whatsapp_id' => '51911111111']);
        $conversation = Conversation::create(['contact_id' => $contact->id, 'estado' => 'humano']);

        return Message::create([
            'conversation_id' => $conversation->id,
            'contact_id' => $contact->id,
            'meta_message_id' => 'wamid.OUT1',
            'direccion' => 'outgoing',
            'tipo' => 'text',
            'estado' => $status,
            'texto_cuerpo' => 'Hola',
        ]);
    }

    private function statusPayload(string $status, array $extra = []): array
    {
        return ['statuses' => [array_merge(['id' => 'wamid.OUT1', 'status' => $status, 'timestamp' => (string) now()->timestamp], $extra)]];
    }

    public function test_statuses_update_outgoing_message(): void
    {
        $message = $this->outgoing('sent');

        $this->postWebhook($this->statusPayload('delivered'));
        $this->assertSame('delivered', $message->fresh()->estado);

        $this->postWebhook($this->statusPayload('read'));
        $this->assertSame('read', $message->fresh()->estado);
        $this->assertNotNull($message->fresh()->read_at);
    }

    public function test_late_status_never_moves_message_backwards(): void
    {
        $message = $this->outgoing('read');

        $this->postWebhook($this->statusPayload('delivered'));
        $this->postWebhook($this->statusPayload('sent'));

        $this->assertSame('read', $message->fresh()->estado);
    }

    public function test_failed_status_stores_readable_reason(): void
    {
        $message = $this->outgoing('sent');

        $this->postWebhook($this->statusPayload('failed', ['errors' => [['code' => 131047, 'title' => 'Re-engagement message']]]));

        $message->refresh();
        $this->assertSame('failed', $message->estado);
        $this->assertSame('131047', $message->error_code);
        $this->assertStringContainsString('24 horas', $message->error_message);
    }
}
