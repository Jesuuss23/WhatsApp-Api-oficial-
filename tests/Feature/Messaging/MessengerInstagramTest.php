<?php

namespace Tests\Feature\Messaging;

use App\Jobs\DownloadMetaMediaJob;
use App\Jobs\FetchChannelProfileJob;
use App\Jobs\SendWhatsAppMessageJob;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\MetaPage;
use App\Models\User;
use App\Services\WhatsApp\MediaConverter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Plan 14 (parte 3): Messenger e Instagram en la misma bandeja.
 */
class MessengerInstagramTest extends TestCase
{
    use RefreshDatabase;

    private MetaPage $page;

    private ?array $metaError = null;

    private bool $serveImage = false;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.whatsapp.app_secret' => 'secreto']);
        Event::fake();
        Http::fake(fn (Request $r) => match (true) {
            $this->serveImage && str_contains($r->url(), 'fbcdn.net') => Http::response('JPEGDATA', 200, ['Content-Type' => 'image/jpeg']),
            $this->metaError !== null => Http::response(['error' => $this->metaError], 400),
            str_contains($r->url(), '/me/messages') => Http::response(['recipient_id' => '1', 'message_id' => 'm_'.Http::recorded()->count()]),
            str_contains($r->url(), '/PSID-1') => Http::response(['first_name' => 'Rosa', 'last_name' => 'Quispe']),
            str_contains($r->url(), '/IGSID-1') => Http::response(['name' => 'Rosa Q', 'username' => 'rosaq']),
            str_contains($r->url(), '/555000111') => Http::response(['name' => 'Don Guando', 'instagram_business_account' => ['id' => '1784000', 'username' => 'donguando']]),
            default => Http::response(['ok' => true]),
        });
        $this->page = MetaPage::create(['name' => 'Don Guando', 'page_id' => '555000111', 'access_token' => 'EAAG-token-de-pagina-largo', 'instagram_account_id' => '1784000']);
    }

    private function webhook(string $object, string $entryId, array $event)
    {
        $body = json_encode(['object' => $object, 'entry' => [['id' => $entryId, 'time' => 1, 'messaging' => [$event]]]]);

        return $this->call('POST', '/webhook/meta', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, 'secreto'),
        ], $body);
    }

    private function text(string $sender, string $mid, string $text = 'Hola, precio del cuy?'): array
    {
        return ['sender' => ['id' => $sender], 'recipient' => ['id' => 'x'], 'timestamp' => 1, 'message' => ['mid' => $mid, 'text' => $text]];
    }

    private function reply(Conversation $conversation, array $payload = ['type' => 'text', 'text' => 'Está S/ 38.50']): Message
    {
        $message = Message::create([
            'conversation_id' => $conversation->id, 'contact_id' => $conversation->contact_id,
            'direccion' => 'outgoing', 'tipo' => 'text', 'estado' => 'pending', 'texto_cuerpo' => 'x', 'outbound_payload' => $payload,
        ]);
        (new SendWhatsAppMessageJob($message->id))->handle(app(MediaConverter::class));

        return $message->fresh();
    }

    public function test_messenger_message_enters_the_inbox_and_is_answered_through_the_page(): void
    {
        $this->webhook('page', '555000111', $this->text('PSID-1', 'm.IN1'))->assertOk();

        $contact = Contact::sole();
        $this->assertSame('fb:PSID-1', $contact->whatsapp_id);
        $this->assertSame('messenger', $contact->channel);
        $this->assertSame('Rosa Quispe', $contact->fresh()->nombre_whatsapp, 'el nombre se trae de Meta');
        $conversation = Conversation::sole();
        $this->assertSame($this->page->id, $conversation->meta_page_id);
        $this->assertSame('Hola, precio del cuy?', Message::where('meta_message_id', 'm.IN1')->value('texto_cuerpo'));
        $this->assertNotNull($this->page->fresh()->last_webhook_at);

        $sent = $this->reply($conversation);
        $this->assertSame('sent', $sent->estado);
        Http::assertSent(fn (Request $r) => str_contains($r->url(), '/me/messages') && str_contains($r->url(), 'access_token=EAAG-token-de-pagina-largo')
            && $r['recipient']['id'] === 'PSID-1' && $r['message']['text'] === 'Está S/ 38.50' && $r['messaging_type'] === 'RESPONSE');
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), '/messages') && ! str_contains($r->url(), '/me/messages'));
    }

    public function test_instagram_messages_use_their_own_contact_and_buttons_become_quick_replies(): void
    {
        $this->webhook('instagram', '1784000', $this->text('IGSID-1', 'ig.IN1'))->assertOk();

        $contact = Contact::sole();
        $this->assertSame('ig:IGSID-1', $contact->whatsapp_id);
        $this->assertSame('instagram', $contact->channel);
        $this->assertSame('Rosa Q', $contact->fresh()->nombre_whatsapp);

        $this->reply(Conversation::sole(), ['type' => 'interactive', 'interactive' => ['type' => 'button', 'body' => ['text' => '¿Confirmas?'],
            'action' => ['buttons' => [['type' => 'reply', 'reply' => ['id' => 'si', 'title' => 'Sí']], ['type' => 'reply', 'reply' => ['id' => 'no', 'title' => 'No']]]]]]);
        Http::assertSent(fn (Request $r) => str_contains($r->url(), '/me/messages') && $r['message']['text'] === '¿Confirmas?'
            && $r['message']['quick_replies'][0]['title'] === 'Sí' && $r['message']['quick_replies'][1]['payload'] === 'no');
    }

    public function test_templates_fail_with_a_clear_reason_and_echoes_are_ignored(): void
    {
        $this->webhook('page', '555000111', $this->text('PSID-1', 'm.IN1'))->assertOk();
        $this->webhook('page', '555000111', ['sender' => ['id' => '555000111'], 'message' => ['mid' => 'm.ECHO', 'text' => 'nuestro', 'is_echo' => true]])->assertOk();
        $this->assertSame(1, Message::where('direccion', 'incoming')->count());

        $failed = $this->reply(Conversation::sole(), ['type' => 'template', 'template' => ['name' => 'promo', 'language' => 'es']]);
        $this->assertSame('failed', $failed->estado);
        $this->assertStringContainsString('no usan plantillas', $failed->error_message);
    }

    public function test_window_error_from_meta_is_explained(): void
    {
        $this->webhook('page', '555000111', $this->text('PSID-1', 'm.IN1'))->assertOk();
        $this->metaError = ['message' => 'outside window', 'code' => 10, 'error_subcode' => 2018278];

        $failed = $this->reply(Conversation::sole());
        $this->assertSame('failed', $failed->estado);
        $this->assertStringContainsString('24 horas', $failed->error_message);
    }

    public function test_quick_reply_postback_and_attachments_are_understood(): void
    {
        $qr = \App\Services\WebhookService::normalizeMessengerEvent(['sender' => ['id' => 'P'], 'message' => ['mid' => 'm1', 'text' => 'Sí', 'quick_reply' => ['payload' => 'si']]], 'messenger');
        $this->assertSame(['title' => 'Sí', 'id' => 'si'], $qr['interactive']['button_reply']);

        $pb = \App\Services\WebhookService::normalizeMessengerEvent(['sender' => ['id' => 'P'], 'postback' => ['mid' => 'm2', 'title' => 'Ver catálogo', 'payload' => 'CATALOGO']], 'messenger');
        $this->assertSame('Ver catálogo', $pb['interactive']['button_reply']['title']);

        $img = \App\Services\WebhookService::normalizeMessengerEvent(['sender' => ['id' => 'P'], 'message' => ['mid' => 'm3', 'attachments' => [['type' => 'image', 'payload' => ['url' => 'https://scontent.xx.fbcdn.net/v/foto.jpg']]]]], 'instagram');
        $this->assertSame('image', $img['type']);
        $this->assertSame('ig:P', $img['from']);

        $this->assertNull(\App\Services\WebhookService::normalizeMessengerEvent(['sender' => ['id' => 'P'], 'read' => ['watermark' => 1]], 'messenger'));
        $this->assertTrue(DownloadMetaMediaJob::isMetaCdn('https://scontent.xx.fbcdn.net/v/foto.jpg'));
        $this->assertTrue(DownloadMetaMediaJob::isMetaCdn('https://lookaside.fbsbx.com/ig_messaging_cdn/?asset_id=1'));
        $this->assertFalse(DownloadMetaMediaJob::isMetaCdn('https://evil.example/fbcdn.net'));
        $this->assertFalse(DownloadMetaMediaJob::isMetaCdn('http://169.254.169.254/'));
    }

    public function test_image_from_messenger_is_downloaded_from_meta_cdn(): void
    {
        \Illuminate\Support\Facades\Storage::fake('public');
        $this->serveImage = true;

        $this->webhook('page', '555000111', ['sender' => ['id' => 'PSID-1'], 'message' => ['mid' => 'm.IMG', 'attachments' => [['type' => 'image', 'payload' => ['url' => 'https://scontent.xx.fbcdn.net/v/foto.jpg']]]]])->assertOk();

        $attachment = Message::where('meta_message_id', 'm.IMG')->sole()->attachments()->sole();
        $this->assertSame('image/jpeg', $attachment->mime_type);
        \Illuminate\Support\Facades\Storage::disk('public')->assertExists($attachment->ruta_archivo);
    }

    public function test_events_for_unknown_pages_or_disabled_channels_are_ignored(): void
    {
        $this->webhook('page', '999', $this->text('PSID-1', 'm.X'))->assertOk();
        $this->page->update(['instagram_enabled' => false]);
        $this->webhook('instagram', '1784000', $this->text('IGSID-1', 'ig.X'))->assertOk();

        $this->assertSame(0, Message::count());
        $this->webhook('page', '555000111', $this->text('PSID-1', 'm.Y'))->assertOk();
        $this->assertSame(1, Message::where('direccion', 'incoming')->count());
    }

    public function test_webhook_requires_meta_signature(): void
    {
        $body = json_encode(['object' => 'page', 'entry' => []]);
        $this->call('POST', '/webhook/meta', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => 'sha256=malo'], $body)->assertForbidden();
    }

    public function test_campaigns_and_order_notices_skip_messenger_contacts(): void
    {
        Contact::create(['whatsapp_id' => '51911111111']);
        Contact::create(['whatsapp_id' => 'fb:PSID-9', 'channel' => 'messenger']);

        $this->assertSame(1, app(\App\Services\Messaging\CampaignService::class)->audience([])->count());
    }

    public function test_admin_connects_a_page_and_instagram_is_detected(): void
    {
        $admin = User::factory()->admin()->create();
        $this->page->delete();

        $this->actingAs($admin)->post(route('settings.meta.store'), ['page_id' => '555000111', 'access_token' => 'EAAG-otro-token-de-pagina'])
            ->assertSessionHasNoErrors()->assertSessionHas('success');
        $page = MetaPage::sole();
        $this->assertSame('Don Guando', $page->name);
        $this->assertSame('1784000', $page->instagram_account_id);
        $this->assertSame('donguando', $page->instagram_username);
        $this->assertNotSame('EAAG-otro-token-de-pagina', \DB::table('meta_pages')->value('access_token'), 'el token se guarda cifrado');

        $this->actingAs($admin)->get('/settings/meta')->assertOk()
            ->assertInertia(fn ($p) => $p->component('Settings/MetaPages')->where('pages.0.instagram_username', 'donguando')->missing('pages.0.access_token'));

        $this->actingAs(User::factory()->role('Asesor')->create())->get('/settings/meta')->assertForbidden();
    }

    public function test_inbox_shows_channel_and_filters_by_it(): void
    {
        $admin = User::factory()->admin()->create();
        Conversation::create(['contact_id' => Contact::create(['whatsapp_id' => '51911111111'])->id, 'estado' => 'bot']);
        $fb = Conversation::create(['contact_id' => Contact::create(['whatsapp_id' => 'fb:PSID-1', 'channel' => 'messenger'])->id, 'estado' => 'bot', 'meta_page_id' => $this->page->id]);

        $this->actingAs($admin)->get('/chat?canal=messenger')->assertOk()
            ->assertInertia(fn ($p) => $p->where('inbox.channels', ['whatsapp', 'messenger', 'instagram'])
                ->has('conversations.items', 1)->where('conversations.items.0.id', $fb->id)->where('conversations.items.0.channel', 'messenger'));
    }
}
