<?php

namespace Tests\Feature\Evolution;

use App\Jobs\ProcessPersonalQueueJob;
use App\Models\EvolutionSetting;
use App\Models\PersonalAccount;
use App\Models\PersonalChat;
use App\Models\PersonalMessage;
use App\Models\User;
use App\Services\Evolution\EvolutionClient;
use App\Services\Evolution\PersonalChatSync;
use App\Services\Evolution\PersonalSender;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * WhatsApp personal, fase 2: cola con pausas humanas, «escribiendo…», límite
 * diario, chats y grupos, y estados de entrega.
 */
class PersonalQueueTest extends TestCase
{
    use RefreshDatabase;

    private PersonalAccount $account;

    private User $owner;

    private ?int $failStatus = null;

    protected function setUp(): void
    {
        parent::setUp();
        // Con una cola real (no «sync») los envíos siguientes se programan con demora en vez de dormir.
        config(['queue.default' => 'redis']);
        Queue::fake();
        Http::fake(fn (Request $r) => match (true) {
            $this->failStatus !== null => Http::response(['status' => $this->failStatus, 'response' => ['message' => [['exists' => false, 'jid' => '1@s.whatsapp.net', 'number' => '1']]]], $this->failStatus),
            str_contains($r->url(), '/message/send') => Http::response(['key' => ['remoteJid' => 'x', 'fromMe' => true, 'id' => 'EVO-'.Http::recorded()->count()], 'status' => 'PENDING'], 201),
            str_contains($r->url(), '/group/fetchAllGroups/') => Http::response([
                ['id' => '120363111@g.us', 'subject' => 'Familia', 'size' => 5],
                ['id' => '120363222@g.us', 'subject' => 'Proveedores', 'size' => 9],
            ]),
            str_contains($r->url(), '/chat/findChats/') => Http::response([
                ['remoteJid' => '51911111111@s.whatsapp.net', 'pushName' => 'Rosa', 'updatedAt' => '2026-11-30T15:00:00.000Z'],
                ['remoteJid' => 'status@broadcast', 'pushName' => null],
                ['remoteJid' => '120363111@g.us', 'pushName' => 'Familia'],
            ]),
            default => Http::response(['status' => 'SUCCESS']),
        });
        EvolutionSetting::create(['base_url' => 'https://evo.test', 'api_key' => 'GLOBAL-KEY']);
        $this->owner = User::factory()->role('Asesor')->create();
        $this->account = PersonalAccount::create([
            'name' => 'Ventas', 'user_id' => $this->owner->id, 'instance_token' => 'TOK', 'status' => 'connected',
            'min_delay_seconds' => 5, 'max_delay_seconds' => 9, 'daily_limit' => 3,
        ]);
    }

    private function process(): void
    {
        // Un worker real suelta el bloqueo de «único» al empezar a procesar el trabajo.
        Cache::lock('laravel_unique_job:'.ProcessPersonalQueueJob::class.':'.$this->account->id)->forceRelease();
        (new ProcessPersonalQueueJob($this->account->id))->handle(app(EvolutionClient::class));
    }

    private function sent(): array
    {
        return Http::recorded(fn (Request $r) => str_contains($r->url(), '/message/send'))->map(fn ($pair) => $pair[0])->values()->all();
    }

    public function test_messages_go_out_one_by_one_with_typing_and_a_random_human_pause(): void
    {
        $sender = app(PersonalSender::class);
        $first = $sender->queue($this->account, '+51 987-654-321', ['text' => 'Hola, te paso el pedido'], $this->owner);
        $second = $sender->queue($this->account, '51911111111', ['text' => 'Gracias']);
        Queue::assertPushed(ProcessPersonalQueueJob::class);

        $this->process();
        $this->assertCount(1, $this->sent(), 'de a uno por vez');
        $request = $this->sent()[0];
        $this->assertStringEndsWith('/message/sendText/'.$this->account->instance_name, $request->url());
        $this->assertSame('51987654321', $request['number']);
        $this->assertTrue($request->hasHeader('apikey', 'TOK'));
        $this->assertGreaterThanOrEqual(1200, $request['delay'], 'muestra «escribiendo…» antes de enviar');
        $this->assertLessThanOrEqual(7800, $request['delay']);

        $first->refresh();
        $this->assertSame('sent', $first->status);
        $this->assertStringStartsWith('EVO-', $first->evolution_message_id);
        $this->assertSame('queued', $second->fresh()->status);

        // El siguiente queda programado tras la pausa al azar entre 5 y 9 segundos.
        $wait = Cache::get(ProcessPersonalQueueJob::nextAllowedKey($this->account->id)) - now()->getTimestamp();
        $this->assertGreaterThanOrEqual(5, $wait);
        $this->assertLessThanOrEqual(9, $wait);
        Queue::assertPushed(ProcessPersonalQueueJob::class, fn ($job) => $job->delay !== null);

        // Antes de la pausa no sale nada.
        $this->process();
        $this->assertCount(1, $this->sent());

        $this->travel(10)->seconds();
        $this->process();
        $this->assertCount(2, $this->sent());
        $this->assertSame('sent', $second->fresh()->status);
    }

    public function test_daily_limit_and_disconnection_stop_the_queue_with_a_clear_reason(): void
    {
        $sender = app(PersonalSender::class);
        foreach (range(1, 4) as $i) {
            $sender->queue($this->account, '5191111111'.$i, ['text' => "Mensaje {$i}"]);
        }
        foreach (range(1, 3) as $i) {
            $this->process();
            $this->travel(10)->seconds();
        }
        $this->process();

        $this->assertCount(3, $this->sent());
        $last = PersonalMessage::latest('id')->first();
        $this->assertSame('failed', $last->status);
        $this->assertStringContainsString('límite', $last->error);

        $this->account->update(['status' => 'disconnected', 'daily_limit' => 100]);
        $msg = $sender->queue($this->account, '51911111119', ['text' => 'otro']);
        $this->travel(10)->seconds();
        $this->process();
        $this->assertSame('failed', $msg->fresh()->status);
        $this->assertStringContainsString('no está conectado', $msg->fresh()->error);
    }

    public function test_media_is_sent_from_the_existing_file_without_copying_it(): void
    {
        Storage::fake('public');
        Storage::disk('public')->put('chat/foto.jpg', 'JPEGDATA');
        $chat = PersonalChat::create(['personal_account_id' => $this->account->id, 'remote_jid' => '120363111@g.us', 'is_group' => true, 'name' => 'Familia']);

        $msg = app(PersonalSender::class)->queue($this->account, $chat, ['type' => 'image', 'text' => 'Mira', 'media_path' => 'chat/foto.jpg', 'mime_type' => 'image/jpeg']);
        $this->process();

        $request = $this->sent()[0];
        $this->assertStringContainsString('/message/sendMedia/', $request->url());
        $this->assertSame('120363111@g.us', $request['number']);
        $this->assertSame('image', $request['mediatype']);
        $this->assertSame(base64_encode('JPEGDATA'), $request['media']);
        $this->assertSame('Mira', $request['caption']);
        $this->assertSame('chat/foto.jpg', $msg->fresh()->media_path);
        $this->assertSame(['chat/foto.jpg'], Storage::disk('public')->allFiles(), 'no se duplica el archivo');
    }

    public function test_errors_are_explained_and_transient_ones_retry(): void
    {
        $sender = app(PersonalSender::class);
        $this->failStatus = 400;
        $msg = $sender->queue($this->account, '51900000000', ['text' => 'hola']);
        $this->process();
        $this->assertSame('failed', $msg->fresh()->status);
        $this->assertSame('Ese número no tiene WhatsApp.', $msg->fresh()->error);

        $this->failStatus = 500;
        $retry = $sender->queue($this->account, '51900000001', ['text' => 'hola']);
        $this->travel(10)->seconds();
        $this->process();
        $this->assertSame('queued', $retry->fresh()->status, 'un error del servidor se reintenta');
        $this->assertSame(1, $retry->fresh()->attempts);

        $this->expectException(\InvalidArgumentException::class);
        $sender->queue($this->account, '12', ['text' => 'x']);
    }

    public function test_delivery_statuses_arrive_by_webhook_and_never_go_back(): void
    {
        $msg = app(PersonalSender::class)->queue($this->account, '51911111111', ['text' => 'hola']);
        $this->process();
        $id = $msg->fresh()->evolution_message_id;
        $hook = fn (string $status) => $this->postJson(route('webhooks.evolution', $this->account->webhook_token), [
            'event' => 'messages.update', 'instance' => $this->account->instance_name,
            'data' => ['keyId' => $id, 'remoteJid' => '51911111111@s.whatsapp.net', 'fromMe' => true, 'status' => $status],
        ])->assertOk();

        $hook('DELIVERY_ACK');
        $this->assertSame('delivered', $msg->fresh()->status);
        $hook('READ');
        $this->assertSame('read', $msg->fresh()->status);
        $hook('DELIVERY_ACK');
        $this->assertSame('read', $msg->fresh()->status);
    }

    public function test_chats_and_groups_are_synced_and_searchable_only_by_allowed_users(): void
    {
        $result = app(PersonalChatSync::class)->sync($this->account);
        $this->assertSame(['groups' => 2, 'chats' => 1], $result);
        $this->assertSame(3, $this->account->chats()->count());
        $this->assertSame('Rosa', $this->account->chats()->where('remote_jid', '51911111111@s.whatsapp.net')->value('name'));

        $this->actingAs($this->owner)->getJson(route('personal-whatsapp.chats', [$this->account, 'q' => 'prove']))->assertOk()
            ->assertJsonCount(1)->assertJsonFragment(['name' => 'Proveedores', 'is_group' => true]);
        $this->actingAs(User::factory()->role('Asesor')->create())->getJson(route('personal-whatsapp.chats', $this->account))->assertForbidden();

        $this->actingAs($this->owner)->post(route('personal-whatsapp.chats.sync', $this->account))->assertSessionHas('success');
        $this->actingAs($this->owner)->post(route('personal-whatsapp.test', $this->account), ['to' => '51911111111', 'text' => 'Prueba'])->assertSessionHas('success');
        $this->assertSame('queued', PersonalMessage::sole()->status);
        $this->actingAs($this->owner)->get(route('personal-whatsapp.index'))->assertInertia(fn ($p) => $p->where('accounts.0.queued_count', 1)
            ->where('accounts.0.chats_count', 3)->where('accounts.0.recent.0.to', 'Rosa'));
    }
}
