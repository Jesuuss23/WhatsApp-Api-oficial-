<?php

namespace Tests\Feature\Audit;

use App\Events\AuditRoomUpdated;
use App\Models\AgentDailyMetric;
use App\Models\AiSetting;
use App\Models\Audit;
use App\Models\AuditQuestion;
use App\Models\User;
use App\Services\Audit\AuditAssistantService;
use App\Services\Audit\LiveKit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia;
use Mockery;
use Tests\TestCase;

class AuditVoiceRoomTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.livekit' => ['url' => 'wss://crm-test.livekit.cloud', 'api_key' => 'APIkey123', 'api_secret' => 'secret-de-prueba-0123456789']]);
        AiSetting::current()->update(['provider' => 'anthropic', 'api_key' => 'sk-test', 'transcription_api_key' => 'sk-whisper']);
    }

    private function audit(array $participants, array $attrs = []): Audit
    {
        $audit = Audit::create(array_merge(['title' => 'Semana 49', 'period_from' => '2026-11-30', 'period_to' => '2026-12-06', 'started_at' => now()], $attrs));
        $audit->participants()->sync(collect($participants)->pluck('id'));

        return $audit;
    }

    /** Verifica la firma del pase y devuelve sus datos. */
    private function decode(string $jwt): array
    {
        [$head, $body, $sig] = explode('.', $jwt);
        $b64 = fn ($s) => base64_decode(strtr($s, '-_', '+/'));
        $this->assertSame(['alg' => 'HS256', 'typ' => 'JWT'], json_decode($b64($head), true));
        $this->assertTrue(hash_equals(hash_hmac('sha256', "$head.$body", 'secret-de-prueba-0123456789', true), $b64($sig)), 'Firma inválida');

        return json_decode($b64($body), true);
    }

    public function test_an_invited_operator_gets_a_signed_pass_for_that_room_only(): void
    {
        $carla = User::factory()->role('Asesor')->create(['nombre' => 'Carla']);
        $audit = $this->audit([$carla]);

        $res = $this->actingAs($carla)->postJson(route('audits.room.token', $audit))->assertOk();
        $this->assertSame('wss://crm-test.livekit.cloud', $res->json('url'));
        $this->assertSame('user-'.$carla->id, $res->json('identity'));

        $claims = $this->decode($res->json('token'));
        $this->assertSame('APIkey123', $claims['iss']);
        $this->assertSame('user-'.$carla->id, $claims['sub']);
        $this->assertSame('Carla', $claims['name']);
        $this->assertSame(app(LiveKit::class)->roomName($audit), $claims['video']['room']);
        $this->assertStringStartsWith('crm-audit-'.$audit->id.'-', $claims['video']['room']);
        $this->assertTrue($claims['video']['roomJoin']);
        $this->assertFalse($claims['video']['roomAdmin']);
        $this->assertContains('screen_share', $claims['video']['canPublishSources']);
        $this->assertGreaterThan(time(), $claims['exp']);
    }

    public function test_the_supervisor_joins_as_host(): void
    {
        $boss = User::factory()->role('Supervisor')->create();
        $audit = $this->audit([User::factory()->role('Asesor')->create()]);

        $claims = $this->decode($this->actingAs($boss)->postJson(route('audits.room.token', $audit))->assertOk()->json('token'));
        $this->assertTrue($claims['video']['roomAdmin']);
    }

    public function test_the_session_page_carries_the_wake_word_name(): void
    {
        $boss = User::factory()->role('Supervisor')->create();
        $audit = $this->audit([User::factory()->role('Asesor')->create()]);

        $this->actingAs($boss)->get(route('audits.show', $audit))->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('voice.assistant_name', 'Jesy')->where('voice.configured', true));
    }

    public function test_outsiders_closed_sessions_and_missing_credentials_are_refused(): void
    {
        $carla = User::factory()->role('Asesor')->create();
        $other = User::factory()->role('Asesor')->create();
        $audit = $this->audit([$carla]);

        $this->actingAs($other)->postJson(route('audits.room.token', $audit))->assertForbidden();
        $this->actingAs($other)->get(route('audits.room', $audit))->assertForbidden();

        config(['services.livekit.api_secret' => null]);
        $this->actingAs($carla)->postJson(route('audits.room.token', $audit))->assertStatus(503);

        config(['services.livekit.api_secret' => 'secret-de-prueba-0123456789']);
        $audit->update(['status' => 'closed']);
        $this->actingAs($carla)->postJson(route('audits.room.token', $audit))->assertStatus(422);
    }

    public function test_the_operator_room_shows_only_their_own_numbers(): void
    {
        $carla = User::factory()->role('Asesor')->create(['nombre' => 'Carla']);
        $luis = User::factory()->role('Asesor')->create(['nombre' => 'Luis']);
        AgentDailyMetric::create(['date' => '2026-12-02', 'user_id' => $carla->id, 'chats_attended' => 9]);
        AgentDailyMetric::create(['date' => '2026-12-02', 'user_id' => $luis->id, 'chats_attended' => 4]);
        $boss = User::factory()->role('Supervisor')->create();
        $audit = $this->audit([$carla, $luis], ['created_by' => $boss->id]);
        AuditQuestion::create(['user_id' => $boss->id, 'audit_id' => $audit->id, 'thread' => $audit->thread(), 'question' => '¿Quién vendió más?', 'answer' => 'Carla.', 'status' => 'ok', 'cost' => 0.01]);

        $this->actingAs($carla)->get(route('audits.room', $audit))->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->component('Audit/Room')
                ->where('me.user_id', $carla->id)
                ->where('me.chats_attended', 9)
                ->where('voice.configured', true)
                ->where('answers.0.question', '¿Quién vendió más?')
                ->missing('answers.0.cost'));

        $this->actingAs($boss)->get(route('audits.room', $audit))->assertRedirect(route('audits.show', $audit));
    }

    public function test_only_participants_and_supervisors_can_listen_to_the_room_channel(): void
    {
        $carla = User::factory()->role('Asesor')->create();
        $audit = $this->audit([$carla]);

        $this->assertTrue($audit->canJoin($carla));
        $this->assertTrue($audit->canJoin(User::factory()->role('Supervisor')->create()));
        $this->assertFalse($audit->canJoin(User::factory()->role('Asesor')->create()));
    }

    public function test_an_answer_inside_an_open_session_reaches_the_whole_room(): void
    {
        Event::fake([AuditRoomUpdated::class]);
        $boss = User::factory()->role('Supervisor')->create(['nombre' => 'Ana']);
        $audit = $this->audit([User::factory()->role('Asesor')->create()]);
        $assistant = Mockery::mock(AuditAssistantService::class);
        $assistant->shouldReceive('ask')->once()->andReturnUsing(fn ($user, $question, $thread, $ctx, $a) => AuditQuestion::create([
            'user_id' => $user->id, 'audit_id' => $a->id, 'thread' => $thread, 'question' => $question, 'answer' => 'Carla atendió 9 chats.', 'status' => 'ok', 'cost' => 0.02,
        ]));
        $this->app->instance(AuditAssistantService::class, $assistant);

        $this->actingAs($boss)->postJson(route('audit.ask'), ['question' => '¿Cómo le fue a Carla?', 'thread' => $audit->thread(), 'audit_id' => $audit->id])->assertOk();

        Event::assertDispatched(AuditRoomUpdated::class, function (AuditRoomUpdated $e) use ($audit) {
            return $e->auditId === $audit->id && $e->broadcastAs() === 'room.answer'
                && $e->payload['answer'] === 'Carla atendió 9 chats.' && $e->payload['asked_by'] === 'Ana'
                && ! array_key_exists('cost', $e->payload)
                && $e->broadcastOn()[0]->name === 'private-audit.'.$audit->id;
        });
    }

    public function test_closing_the_session_closes_the_voice_room(): void
    {
        Queue::fake();
        Event::fake([AuditRoomUpdated::class]);
        Http::fake(['crm-test.livekit.cloud/*' => Http::response([], 200)]);
        $boss = User::factory()->role('Supervisor')->create();
        $audit = $this->audit([User::factory()->role('Asesor')->create()]);

        $this->actingAs($boss)->post(route('audits.close', $audit))->assertRedirect();

        Event::assertDispatched(AuditRoomUpdated::class, fn ($e) => $e->broadcastAs() === 'room.closed');
        Http::assertSent(function (HttpRequest $r) use ($audit) {
            if ($r->url() !== 'https://crm-test.livekit.cloud/twirp/livekit.RoomService/DeleteRoom') {
                return false;
            }
            $claims = $this->decode(substr($r->header('Authorization')[0], 7));

            return $r['room'] === app(LiveKit::class)->roomName($audit) && $claims['video']['roomCreate'] === true;
        });
    }

    public function test_a_livekit_failure_does_not_block_closing(): void
    {
        Queue::fake();
        Http::fake(fn () => throw new \Illuminate\Http\Client\ConnectionException('sin red'));
        $boss = User::factory()->role('Supervisor')->create();
        $audit = $this->audit([User::factory()->role('Asesor')->create()]);

        $this->actingAs($boss)->post(route('audits.close', $audit))->assertRedirect();
        $this->assertSame('closing', $audit->fresh()->status);
    }

    public function test_my_commitments_lists_open_sessions_i_was_invited_to(): void
    {
        $carla = User::factory()->role('Asesor')->create();
        $open = $this->audit([$carla], ['title' => 'Abierta']);
        $this->audit([$carla], ['title' => 'Cerrada', 'status' => 'closed']);
        $this->audit([User::factory()->role('Asesor')->create()], ['title' => 'Ajena']);

        $this->actingAs($carla)->get(route('commitments.mine'))->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->has('rooms', 1)->where('rooms.0.id', $open->id));
    }
}
