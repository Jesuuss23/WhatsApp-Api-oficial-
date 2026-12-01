<?php

namespace Tests\Feature\Messaging;

use App\Jobs\ProcessAiResponseJob;
use App\Jobs\SendWhatsAppMessageJob;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\User;
use App\Models\WhatsAppAccount;
use App\Models\WhatsAppGroup;
use App\Services\WhatsApp\MediaConverter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Grupos de WhatsApp (Groups API): crear, avisos de Meta, chat en la bandeja.
 */
class WhatsAppGroupsTest extends TestCase
{
    use RefreshDatabase;

    private WhatsAppAccount $main;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Event::fake();
        Http::fake(fn (Request $r) => match (true) {
            str_contains($r->url(), '/messages') => Http::response(['messages' => [['id' => 'wamid.OUT'.Http::recorded()->count()]]]),
            str_ends_with(parse_url($r->url(), PHP_URL_PATH), '/1111111111/groups') && $r->method() === 'POST' => Http::response(['request_id' => 'req-1']),
            str_contains($r->url(), '/invite_link') => Http::response(['invite_link' => 'https://chat.whatsapp.com/NUEVO']),
            str_contains($r->url(), '/join_requests') && $r->method() === 'GET' => Http::response(['data' => [['join_request_id' => 'jr-9', 'wa_id' => '51933333333', 'creation_timestamp' => 1700000000]]]),
            str_contains($r->url(), '/GRP-1?') || str_ends_with(parse_url($r->url(), PHP_URL_PATH), '/GRP-1') && $r->method() === 'GET' => Http::response([
                'subject' => 'Clientes VIP', 'description' => 'Ofertas', 'join_approval_mode' => 'approval_required', 'suspended' => false,
                'participants' => [['wa_id' => '51911111111'], ['wa_id' => '51922222222']],
            ]),
            default => Http::response(['success' => true]),
        });
        $this->main = WhatsAppAccount::create([
            'name' => 'Principal', 'phone_number_id' => '1111111111', 'business_account_id' => '9000000000',
            'access_token' => 'EAAG-token-principal-muy-largo', 'app_secret' => 'secreto-principal', 'verify_token' => 'verifica-principal',
            'is_default' => true, 'is_active' => true,
        ]);
        $this->admin = User::factory()->admin()->create();
    }

    private function webhook(array $value)
    {
        $body = json_encode(['object' => 'whatsapp_business_account', 'entry' => [['changes' => [['field' => 'x', 'value' => [
            'messaging_product' => 'whatsapp',
            'metadata' => ['phone_number_id' => '1111111111', 'display_phone_number' => '51900000000'],
        ] + $value]]]]]);

        return $this->call('POST', '/webhook/whatsapp', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, 'secreto-principal'),
        ], $body);
    }

    private function groupEvent(array $event)
    {
        return $this->webhook(['groups' => [$event + ['timestamp' => 1700000000, 'group_id' => 'GRP-1']]]);
    }

    private function activeGroup(): WhatsAppGroup
    {
        $this->actingAs($this->admin)->post(route('groups.store'), ['subject' => 'Clientes VIP', 'approval_required' => true])->assertSessionHas('success');
        $this->groupEvent(['type' => 'group_create', 'request_id' => 'req-1', 'subject' => 'Clientes VIP', 'invite_link' => 'https://chat.whatsapp.com/ABC', 'join_approval_mode' => 'approval_required'])->assertOk();

        return WhatsAppGroup::sole();
    }

    private function send(Conversation $conversation, array $payload): Message
    {
        $message = Message::create([
            'conversation_id' => $conversation->id, 'contact_id' => $conversation->contact_id,
            'direccion' => 'outgoing', 'tipo' => $payload['type'], 'estado' => 'pending', 'texto_cuerpo' => 'x', 'outbound_payload' => $payload,
        ]);
        (new SendWhatsAppMessageJob($message->id))->handle(app(MediaConverter::class));

        return $message->fresh();
    }

    public function test_group_is_created_and_activated_by_the_webhook(): void
    {
        $this->actingAs($this->admin)->post(route('groups.store'), ['subject' => 'Clientes VIP', 'description' => 'Ofertas', 'approval_required' => true])
            ->assertSessionHasNoErrors()->assertSessionHas('success');

        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/1111111111/groups') && $r['subject'] === 'Clientes VIP'
            && $r['join_approval_mode'] === 'approval_required' && $r['messaging_product'] === 'whatsapp');
        $group = WhatsAppGroup::sole();
        $this->assertSame('creating', $group->status);
        $this->assertSame('req-1', $group->request_id);
        $this->assertSame($this->main->id, $group->whatsapp_account_id);

        $this->groupEvent(['type' => 'group_create', 'request_id' => 'req-1', 'subject' => 'Clientes VIP', 'invite_link' => 'https://chat.whatsapp.com/ABC', 'join_approval_mode' => 'approval_required'])->assertOk();

        $group->refresh();
        $this->assertSame('active', $group->status);
        $this->assertSame('GRP-1', $group->group_id);
        $this->assertSame('https://chat.whatsapp.com/ABC', $group->invite_link);
        $contact = Contact::where('whatsapp_id', 'grp:GRP-1')->sole();
        $this->assertSame('group', $contact->channel);
        $this->assertSame('Clientes VIP', $contact->nombre_whatsapp);
        $this->assertSame($contact->id, $group->contact_id);
    }

    public function test_create_without_request_id_matches_by_subject_and_a_failed_create_is_reported(): void
    {
        WhatsAppGroup::create(['subject' => 'Sin id', 'status' => 'creating', 'whatsapp_account_id' => $this->main->id]);
        WhatsAppGroup::create(['subject' => 'Falla', 'status' => 'creating', 'whatsapp_account_id' => $this->main->id]);

        $this->groupEvent(['type' => 'group_create', 'request_id' => 'otro', 'subject' => 'Sin id', 'invite_link' => 'https://chat.whatsapp.com/X']);
        $this->webhook(['groups' => [['type' => 'group_create', 'timestamp' => 1, 'request_id' => 'r2', 'subject' => 'Falla',
            'errors' => [['code' => 131000, 'message' => 'Something went wrong']]]]]);

        $this->assertSame('active', WhatsAppGroup::where('subject', 'Sin id')->value('status'));
        $failed = WhatsAppGroup::where('subject', 'Falla')->sole();
        $this->assertSame('failed', $failed->status);
        $this->assertNotNull($failed->last_error);
    }

    public function test_participants_join_requests_settings_and_suspension_follow_the_webhooks(): void
    {
        $group = $this->activeGroup();

        $this->groupEvent(['type' => 'group_join_request_created', 'join_request_id' => 'jr-1', 'wa_id' => '51911111111']);
        $this->assertSame('jr-1', $group->fresh()->join_requests[0]['id']);
        $this->assertDatabaseHas('notifications', ['type' => \App\Notifications\SystemAlert::class]);

        $this->groupEvent(['type' => 'group_participants_add', 'reason' => 'invite_link', 'added_participants' => [['wa_id' => '51911111111'], ['wa_id' => '51922222222']]]);
        $group->refresh();
        $this->assertSame(['51911111111', '51922222222'], array_column($group->participants, 'wa_id'));
        $this->assertSame([], $group->join_requests, 'quien entra deja de estar en solicitudes');

        $this->groupEvent(['type' => 'group_participants_remove', 'initiated_by' => 'participant', 'removed_participants' => [['wa_id' => '51911111111']]]);
        $this->assertSame(['51922222222'], array_column($group->fresh()->participants, 'wa_id'));

        $this->groupEvent(['type' => 'group_settings_update', 'group_subject' => ['text' => 'VIP 2026'], 'group_description' => ['text' => 'Nuevas ofertas']]);
        $this->assertSame('VIP 2026', $group->fresh()->subject);
        $this->assertSame('VIP 2026', Contact::where('whatsapp_id', 'grp:GRP-1')->value('nombre_whatsapp'));

        $this->groupEvent(['type' => 'group_suspend']);
        $this->assertSame('suspended', $group->fresh()->status);
        $this->groupEvent(['type' => 'group_suspend_cleared']);
        $this->assertSame('active', $group->fresh()->status);

        $this->groupEvent(['type' => 'group_delete']);
        $this->assertSame('deleted', $group->fresh()->status);
    }

    public function test_group_message_lands_in_the_group_chat_with_its_sender_and_the_ai_stays_out(): void
    {
        Bus::fake([ProcessAiResponseJob::class]);
        $this->activeGroup();

        $this->webhook([
            'contacts' => [['wa_id' => '51911111111', 'profile' => ['name' => 'Rosa']]],
            'messages' => [['from' => '51911111111', 'group_id' => 'GRP-1', 'id' => 'wamid.G1', 'timestamp' => '1', 'type' => 'text', 'text' => ['body' => 'Hola grupo']]],
        ])->assertOk();

        $message = Message::where('meta_message_id', 'wamid.G1')->sole();
        $this->assertSame('51911111111', $message->sender_wa_id);
        $this->assertSame('Rosa', $message->sender_name);
        $conversation = $message->conversation;
        $this->assertSame('grp:GRP-1', $conversation->contact->whatsapp_id);
        $this->assertSame('humano', $conversation->estado);
        $this->assertSame(0, Contact::where('whatsapp_id', '51911111111')->count(), 'quien escribe en el grupo no se vuelve un chat aparte');
        $this->assertSame('Rosa', WhatsAppGroup::sole()->participantName('51911111111'));
        Bus::assertNotDispatched(ProcessAiResponseJob::class);

        $this->actingAs($this->admin)->get(route('chat.show', $conversation->id))->assertOk()
            ->assertInertia(fn ($p) => $p->where('active.channel', 'group')->where('messages.0.author', 'Rosa'));
    }

    public function test_replies_go_to_the_group_and_buttons_are_refused(): void
    {
        $group = $this->activeGroup();
        $conversation = Conversation::create(['contact_id' => $group->contact_id, 'estado' => 'humano']);

        $sent = $this->send($conversation, ['type' => 'text', 'text' => 'Hola a todos']);
        $this->assertSame('sent', $sent->estado);
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/1111111111/messages') && $r['recipient_type'] === 'group' && $r['to'] === 'GRP-1' && $r['text']['body'] === 'Hola a todos');

        $template = $this->send($conversation, ['type' => 'template', 'text' => 'x', 'template' => ['name' => 'oferta', 'language' => 'es']]);
        $this->assertSame('sent', $template->estado);
        Http::assertSent(fn (Request $r) => str_contains($r->url(), '/messages') && ($r['type'] ?? null) === 'template' && $r['recipient_type'] === 'group' && $r['to'] === 'GRP-1');

        $buttons = $this->send($conversation, ['type' => 'interactive', 'text' => 'x', 'interactive' => ['type' => 'button']]);
        $this->assertSame('failed', $buttons->estado);
        $this->assertStringContainsString('botones', $buttons->error_message);

        $group->update(['status' => 'suspended']);
        $this->assertSame('failed', $this->send($conversation, ['type' => 'text', 'text' => 'otra'])->estado);
    }

    public function test_one_participant_failing_does_not_fail_the_group_message(): void
    {
        $group = $this->activeGroup();
        $conversation = Conversation::create(['contact_id' => $group->contact_id, 'estado' => 'humano']);
        $message = $this->send($conversation, ['type' => 'text', 'text' => 'Hola']);

        $this->webhook(['statuses' => [
            ['id' => $message->meta_message_id, 'status' => 'delivered', 'timestamp' => '2', 'recipient_type' => 'group', 'recipient_id' => 'GRP-1', 'recipient_participant_id' => '51911111111'],
            ['id' => $message->meta_message_id, 'status' => 'failed', 'timestamp' => '3', 'recipient_type' => 'group', 'recipient_id' => 'GRP-1', 'participant_recipient_id' => '51922222222', 'errors' => [['code' => 131026]]],
        ]]);

        $this->assertSame('delivered', $message->fresh()->estado);
    }

    public function test_admin_manages_the_group_from_the_panel(): void
    {
        $group = $this->activeGroup();
        $this->actingAs($this->admin);

        $this->post(route('groups.sync', $group))->assertSessionHas('success');
        $group->refresh();
        $this->assertSame(['51911111111', '51922222222'], array_column($group->participants, 'wa_id'));
        $this->assertSame('jr-9', $group->join_requests[0]['id']);
        $this->assertSame('https://chat.whatsapp.com/NUEVO', $group->invite_link);

        $this->post(route('groups.requests', $group), ['id' => 'jr-9', 'approve' => true])->assertSessionHas('success');
        Http::assertSent(fn (Request $r) => $r->method() === 'POST' && str_ends_with($r->url(), '/GRP-1/join_requests') && $r['join_requests'] === ['jr-9']);
        $this->assertSame([], $group->fresh()->join_requests);

        $this->post(route('groups.remove', $group), ['wa_id' => '51922222222'])->assertSessionHas('success');
        Http::assertSent(fn (Request $r) => $r->method() === 'DELETE' && str_ends_with($r->url(), '/GRP-1/participants') && $r['participants'] === [['user' => '51922222222']]);
        $this->assertSame(['51911111111'], array_column($group->fresh()->participants, 'wa_id'));

        $this->put(route('groups.update', $group), ['subject' => 'VIP', 'description' => 'Hola'])->assertSessionHas('success');
        Http::assertSent(fn (Request $r) => $r->method() === 'POST' && str_ends_with($r->url(), '/GRP-1') && $r['subject'] === 'VIP');

        $this->post(route('groups.link', $group))->assertSessionHas('success');
        Http::assertSent(fn (Request $r) => $r->method() === 'POST' && str_ends_with($r->url(), '/GRP-1/invite_link'));

        $this->get(route('groups.chat', $group))->assertRedirect();
        $chat = Conversation::where('contact_id', $group->contact_id)->sole();
        $this->assertSame('humano', $chat->estado);

        $this->get(route('groups.index'))->assertOk()->assertInertia(fn ($p) => $p->component('Settings/WhatsAppGroups')
            ->where('groups.0.subject', 'VIP')->where('groups.0.chat_id', $chat->id)->where('maxParticipants', 8));

        $this->delete(route('groups.destroy', $group))->assertSessionHas('success');
        Http::assertSent(fn (Request $r) => $r->method() === 'DELETE' && str_ends_with($r->url(), '/GRP-1'));
        $this->assertSame('deleted', $group->fresh()->status);
        $this->assertSame('cerrada', $chat->fresh()->estado);

        $this->actingAs(User::factory()->role('Asesor')->create())->get(route('groups.index'))->assertForbidden();
    }

    public function test_invite_link_is_sent_to_a_customer_inside_the_window(): void
    {
        $group = $this->activeGroup();
        $customer = Contact::create(['whatsapp_id' => '51944444444', 'nombre_whatsapp' => 'Luis']);
        $conversation = Conversation::create(['contact_id' => $customer->id, 'estado' => 'humano']);

        $this->actingAs($this->admin)->post(route('groups.invite', $group), ['contact_id' => $customer->id])->assertSessionHas('error');

        Message::create(['conversation_id' => $conversation->id, 'contact_id' => $customer->id, 'direccion' => 'incoming', 'tipo' => 'text', 'estado' => 'delivered', 'texto_cuerpo' => 'Hola', 'meta_message_id' => 'wamid.C1']);
        $this->actingAs($this->admin)->post(route('groups.invite', $group), ['contact_id' => $customer->id])->assertSessionHas('success');

        $this->assertStringContainsString('https://chat.whatsapp.com/ABC', Message::where('conversation_id', $conversation->id)->where('direccion', 'outgoing')->value('texto_cuerpo'));
        Http::assertSent(fn (Request $r) => str_contains($r->url(), '/messages') && ($r['to'] ?? null) === '51944444444' && ($r['recipient_type'] ?? null) === 'individual');
    }
}
