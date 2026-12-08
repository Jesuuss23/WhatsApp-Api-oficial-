<?php

namespace Tests\Feature\Audit;

use App\Jobs\GenerateAuditMinutesJob;
use App\Models\AgentDailyMetric;
use App\Models\AiSetting;
use App\Models\Audit;
use App\Models\AuditCommitment;
use App\Models\AuditQuestion;
use App\Models\User;
use App\Services\Ai\AiEngine;
use App\Services\Audit\AuditMinutes;
use App\Services\Audit\AuditToolbox;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia;
use Mockery;
use Tests\TestCase;

class AuditSessionsTest extends TestCase
{
    use RefreshDatabase;

    private array $prompts = [];

    protected function setUp(): void
    {
        parent::setUp();
        AiSetting::current()->update(['provider' => 'anthropic', 'api_key' => 'sk-test', 'transcription_api_key' => 'sk-whisper']);
    }

    private function fakeAi(string $reply): void
    {
        $engine = Mockery::mock(AiEngine::class);
        $engine->shouldReceive('complete')->andReturnUsing(function ($s, $system, $prompt) use ($reply) {
            $this->prompts[] = $prompt;

            return $reply;
        });
        $this->app->instance(AiEngine::class, $engine);
    }

    private function audit(array $participants, array $attrs = []): Audit
    {
        $audit = Audit::create(array_merge(['title' => 'Semana 49', 'period_from' => '2026-11-30', 'period_to' => '2026-12-06', 'started_at' => now()], $attrs));
        $audit->participants()->sync(collect($participants)->pluck('id'));

        return $audit;
    }

    public function test_a_supervisor_creates_and_opens_an_audit(): void
    {
        $carla = User::factory()->role('Asesor')->create(['nombre' => 'Carla']);
        AgentDailyMetric::create(['date' => '2026-12-02', 'user_id' => $carla->id, 'chats_attended' => 9]);
        $boss = User::factory()->role('Supervisor')->create();

        $this->actingAs($boss)->post(route('audits.store'), [
            'title' => 'Semana 49', 'period_from' => '2026-11-30', 'period_to' => '2026-12-06', 'participants' => [$carla->id],
        ])->assertRedirect();

        $audit = Audit::sole();
        $this->assertSame($boss->id, $audit->created_by);
        $this->actingAs($boss)->get(route('audits.show', $audit))->assertOk()
            ->assertInertia(fn (AssertableInertia $p) => $p->component('Audit/Show')
                ->where('participants.0.name', 'Carla')
                ->where('participants.0.metrics.chats_attended', 9)
                ->where('audit.status', 'open'));

        $this->actingAs(User::factory()->role('Asesor')->create())->get(route('audits.index'))->assertForbidden();
    }

    public function test_closing_transcribes_once_deletes_the_audio_and_builds_the_minutes(): void
    {
        Storage::fake('local');
        Http::fake(['api.openai.com/v1/audio/transcriptions' => Http::response(['text' => 'Carla se compromete a responder en menos de 5 minutos.'])]);
        $carla = User::factory()->role('Asesor')->create(['nombre' => 'Carla']);
        $audit = $this->audit([$carla]);
        $old = AuditCommitment::create(['audit_id' => $this->audit([$carla], ['title' => 'Anterior'])->id, 'user_id' => $carla->id, 'description' => 'Revisar pedidos atrasados']);
        AuditQuestion::create(['user_id' => User::factory()->create()->id, 'audit_id' => $audit->id, 'thread' => $audit->thread(), 'question' => '¿Cómo le fue a Carla?', 'answer' => 'Respondió en 9 minutos.', 'status' => 'ok']);
        $this->fakeAi(json_encode([
            'resumen' => 'Semana con demoras en la tarde.',
            'operadores' => [['user_id' => $carla->id, 'fortalezas' => ['Cierra ventas'], 'cuellos_de_botella' => ['Responde lento'], 'recomendaciones' => ['Usar respuestas rápidas']], ['user_id' => 999, 'fortalezas' => ['x']]],
            'compromisos' => [
                ['user_id' => $carla->id, 'descripcion' => 'Responder en menos de 5 minutos', 'fecha_limite' => '2099-01-15'],
                ['user_id' => 999, 'descripcion' => 'Ordenar el catálogo', 'fecha_limite' => '2000-01-01'],
            ],
        ]));
        Queue::fake();

        $this->actingAs(User::factory()->role('Supervisor')->create())->post(route('audits.close', $audit), [
            'notes' => 'Carla pidió apoyo en la tarde.',
            'audio' => UploadedFile::fake()->create('reunion.webm', 300, 'audio/webm'),
            'recording_seconds' => 1800,
        ])->assertRedirect(route('audits.show', $audit));

        $audit->refresh();
        $this->assertSame('closing', $audit->status);
        Storage::disk('local')->assertExists($audit->recording_path);
        Queue::assertPushed(GenerateAuditMinutesJob::class);

        (new GenerateAuditMinutesJob($audit->id))->handle(app(AuditMinutes::class));

        $audit->refresh();
        $this->assertSame('closed', $audit->status);
        $this->assertNull($audit->recording_path);
        $this->assertSame([], Storage::disk('local')->allFiles('audits'));
        $this->assertSame('Carla se compromete a responder en menos de 5 minutos.', $audit->transcript);
        $this->assertSame('Semana con demoras en la tarde.', $audit->summary);
        $this->assertCount(1, $audit->operators_review);
        $this->assertSame(['Responde lento'], $audit->operators_review[0]['bottlenecks']);

        $created = $audit->commitments()->orderBy('id')->get();
        $this->assertCount(2, $created);
        $this->assertSame($carla->id, $created[0]->user_id);
        $this->assertSame('2099-01-15', $created[0]->due_date);
        $this->assertNull($created[1]->user_id);
        $this->assertNull($created[1]->due_date);

        $prompt = $this->prompts[0];
        $this->assertStringContainsString('Carla pidió apoyo en la tarde.', $prompt);
        $this->assertStringContainsString('Respondió en 9 minutos.', $prompt);
        $this->assertStringContainsString('Revisar pedidos atrasados', $prompt);
        $this->assertStringContainsString('Carla se compromete', $prompt);
        $this->assertNotNull($old->fresh());
    }

    public function test_without_ai_the_minutes_keep_the_notes_and_close(): void
    {
        AiSetting::current()->update(['api_key' => null]);
        config(['services.anthropic.api_key' => null]);
        $audit = $this->audit([User::factory()->create()], ['notes' => 'Todo en orden.', 'status' => 'closing']);

        (new GenerateAuditMinutesJob($audit->id))->handle(app(AuditMinutes::class));

        $audit->refresh();
        $this->assertSame('closed', $audit->status);
        $this->assertSame('off', $audit->ai_status);
        $this->assertSame('Todo en orden.', $audit->summary);
    }

    public function test_a_bad_ai_reply_marks_the_minutes_as_error_and_can_be_regenerated(): void
    {
        $this->fakeAi('Lo siento, no puedo.');
        $audit = $this->audit([User::factory()->create()], ['status' => 'closing']);

        (new GenerateAuditMinutesJob($audit->id))->handle(app(AuditMinutes::class));
        $this->assertSame('error', $audit->fresh()->ai_status);
        $this->assertSame('closed', $audit->fresh()->status);

        Queue::fake();
        $this->actingAs(User::factory()->role('Supervisor')->create())->post(route('audits.minutes', $audit))->assertSessionHas('success');
        Queue::assertPushed(GenerateAuditMinutesJob::class);
    }

    public function test_commitments_are_managed_by_the_supervisor_and_marked_by_their_owner(): void
    {
        $carla = User::factory()->role('Asesor')->create();
        $audit = $this->audit([$carla]);
        $boss = User::factory()->role('Supervisor')->create();

        $id = $this->actingAs($boss)->postJson(route('audits.commitments.store', $audit), ['description' => 'Llamar a los clientes molestos', 'user_id' => $carla->id, 'due_date' => '2099-12-10'])
            ->assertOk()->json('id');

        $this->actingAs($carla)->get(route('commitments.mine'))->assertOk()
            ->assertInertia(fn (AssertableInertia $p) => $p->component('Audit/MyCommitments')->where('commitments.0.description', 'Llamar a los clientes molestos'));
        $this->actingAs($carla)->putJson(route('commitments.mine.update', $id), ['done' => true])->assertOk()->assertJson(['status' => 'done']);
        $this->assertNotNull(AuditCommitment::find($id)->done_at);

        $this->actingAs(User::factory()->role('Asesor')->create())->putJson(route('commitments.mine.update', $id), ['done' => false])->assertNotFound();
        $this->actingAs($carla)->putJson(route('audits.commitments.update', $id), ['status' => 'dropped'])->assertForbidden();

        $this->actingAs($boss)->putJson(route('audits.commitments.update', $id), ['status' => 'dropped', 'review_note' => 'Ya no aplica'])->assertJson(['status' => 'dropped', 'review_note' => 'Ya no aplica']);
        $this->assertNull(AuditCommitment::find($id)->done_at);
    }

    public function test_the_next_audit_shows_pending_commitments_and_the_assistant_can_read_them(): void
    {
        $carla = User::factory()->role('Asesor')->create(['nombre' => 'Carla']);
        $first = $this->audit([$carla], ['status' => 'closed']);
        AuditCommitment::create(['audit_id' => $first->id, 'user_id' => $carla->id, 'description' => 'Responder más rápido', 'due_date' => '2000-01-01']);
        $next = $this->audit([$carla]);

        $this->actingAs(User::factory()->role('Supervisor')->create())->get(route('audits.show', $next))
            ->assertInertia(fn (AssertableInertia $p) => $p->where('previous.0.description', 'Responder más rápido')->where('previous.0.overdue', true));

        $result = app(AuditToolbox::class)->execute('compromisos', ['operador_id' => $carla->id]);
        $this->assertSame('Responder más rápido', $result['compromisos'][0]['compromiso']);
        $this->assertTrue($result['compromisos'][0]['vencido']);
    }

    public function test_questions_inside_an_audit_use_its_thread_and_period(): void
    {
        $audit = $this->audit([User::factory()->create()]);
        $driver = new class implements \App\Services\Ai\Drivers\AiDriver
        {
            public array $messages = [];

            public function chat(string|array $system, array $messages, array $tools, array $options): \App\Services\Ai\AiResponse
            {
                $this->messages = $messages;

                return new \App\Services\Ai\AiResponse('Bien.', [], 10, 5);
            }
        };
        $engine = Mockery::mock(AiEngine::class);
        $engine->shouldReceive('driverFor')->andReturn($driver);
        $this->app->instance(AiEngine::class, $engine);

        $this->actingAs(User::factory()->role('Supervisor')->create())
            ->postJson(route('audit.ask'), ['question' => '¿Cómo vamos?', 'thread' => 'cualquiera', 'audit_id' => $audit->id])->assertOk();

        $q = AuditQuestion::sole();
        $this->assertSame($audit->id, $q->audit_id);
        $this->assertSame($audit->thread(), $q->thread);
        $this->assertStringContainsString('rango elegido en pantalla: 2026-11-30 a 2026-12-06', $driver->messages[0]['content']);
    }
}
