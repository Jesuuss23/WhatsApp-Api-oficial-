<?php

namespace Tests\Feature\Audit;

use App\Models\AgentDailyMetric;
use App\Models\AiSetting;
use App\Models\AiTurn;
use App\Models\AuditQuestion;
use App\Models\AuditSetting;
use App\Models\Call;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\DailyConversationSummary;
use App\Models\Message;
use App\Models\PersonalAccount;
use App\Models\User;
use App\Services\Ai\AiEngine;
use App\Services\Ai\AiResponse;
use App\Services\Ai\Drivers\AiDriver;
use App\Services\Audit\AuditAssistantService;
use App\Services\Audit\AuditToolbox;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia;
use Mockery;
use Tests\TestCase;

class AuditAssistantTest extends TestCase
{
    use RefreshDatabase;

    /** Llamadas que recibió el driver falso: [system, messages, tools]. */
    private array $calls = [];

    protected function setUp(): void
    {
        parent::setUp();
        AiSetting::current()->update(['provider' => 'anthropic', 'api_key' => 'sk-test', 'model' => 'claude-sonnet-5-5', 'business_name' => 'Pastelería Sol']);
    }

    /** Driver que responde en orden con las respuestas dadas. */
    private function fakeDriver(array $responses): void
    {
        $test = $this;
        $driver = new class($responses, $test) implements AiDriver
        {
            public function __construct(private array $responses, private $test) {}

            public function chat(string|array $system, array $messages, array $tools, array $options): AiResponse
            {
                $this->test->record([$system, $messages, $tools, $options]);

                return array_shift($this->responses);
            }
        };
        $engine = Mockery::mock(AiEngine::class);
        $engine->shouldReceive('driverFor')->andReturn($driver);
        $this->app->instance(AiEngine::class, $engine);
    }

    public function record(array $call): void
    {
        $this->calls[] = $call;
    }

    private function summary(array $attrs = []): DailyConversationSummary
    {
        $contact = Contact::create(['whatsapp_id' => '519'.random_int(10000000, 99999999), 'channel' => 'whatsapp', 'nombre_personalizado' => 'Rosa']);
        $conv = Conversation::create(['contact_id' => $contact->id, 'estado' => 'humano']);

        return DailyConversationSummary::create(array_merge([
            'date' => '2026-12-07', 'conversation_id' => $conv->id, 'contact_id' => $contact->id,
            'summary' => 'Reclamó que el delivery llegó tarde.', 'reason' => 'delivery', 'sentiment' => 'negativo', 'outcome' => 'reclamo', 'ai_status' => 'ok',
        ], $attrs));
    }

    public function test_the_assistant_uses_tools_and_answers_with_the_data(): void
    {
        $carlos = User::factory()->role('Asesor')->create(['nombre' => 'Carlos']);
        AgentDailyMetric::create(['date' => '2026-12-07', 'user_id' => $carlos->id, 'chats_attended' => 12, 'first_response_avg' => 240, 'first_response_count' => 10, 'negative' => 2]);
        $this->summary(['user_id' => $carlos->id]);
        $this->fakeDriver([
            new AiResponse(null, [
                ['id' => 't1', 'name' => 'metricas_operadores', 'arguments' => ['desde' => '2026-12-07', 'hasta' => '2026-12-07', 'operador_id' => $carlos->id]],
                ['id' => 't2', 'name' => 'resumenes_diarios', 'arguments' => ['desde' => '2026-12-07', 'hasta' => '2026-12-07', 'sentimiento' => 'negativo']],
            ], 1000, 50),
            new AiResponse('Carlos atendió 12 chats; hubo un reclamo por delivery tardío.', [], 2000, 80),
        ]);
        $boss = User::factory()->role('Supervisor')->create();

        $q = app(AuditAssistantService::class)->ask($boss, '¿Cómo le fue a Carlos ayer?', 'hilo-1', ['from' => '2026-12-07', 'to' => '2026-12-07', 'user_id' => $carlos->id]);

        $this->assertSame('ok', $q->status);
        $this->assertSame('Carlos atendió 12 chats; hubo un reclamo por delivery tardío.', $q->answer);
        $this->assertSame(['metricas_operadores', 'resumenes_diarios'], collect($q->tool_calls)->pluck('name')->all());
        $this->assertSame(3000, $q->input_tokens);
        $this->assertGreaterThan(0, $q->cost);
        $this->assertDatabaseHas('ai_turns', ['input_tokens' => 3000, 'model' => 'claude-sonnet-5-5']);

        [$system, $messages, $tools] = $this->calls[0];
        $this->assertStringContainsString('Pastelería Sol', $system['stable']);
        $this->assertStringContainsString("{$carlos->id}: Carlos", $system['dynamic']);
        $this->assertStringContainsString('operador elegido: Carlos', $messages[0]['content']);
        $this->assertSame(array_column(AuditToolbox::definitions(), 'name'), array_column($tools, 'name'));

        // La segunda vuelta recibe los resultados de las herramientas.
        $toolMessages = collect($this->calls[1][1])->where('role', 'tool')->values();
        $this->assertStringContainsString('"chats_attended":12', $toolMessages[0]['content']);
        $this->assertStringContainsString('Reclamó que el delivery llegó tarde.', $toolMessages[1]['content']);
    }

    public function test_follow_up_questions_carry_the_thread_history(): void
    {
        $boss = User::factory()->role('Supervisor')->create();
        AuditQuestion::create(['user_id' => $boss->id, 'thread' => 'h', 'question' => '¿Cuántos chats hubo ayer?', 'answer' => 'Hubo 40 chats.', 'status' => 'ok']);
        AuditQuestion::create(['user_id' => $boss->id, 'thread' => 'otro', 'question' => 'Otra cosa', 'answer' => 'Nada', 'status' => 'ok']);
        $this->fakeDriver([new AiResponse('El lunes hubo 35.', [], 100, 10)]);

        app(AuditAssistantService::class)->ask($boss, '¿Y el lunes?', 'h');

        $messages = $this->calls[0][1];
        $this->assertCount(3, $messages);
        $this->assertSame('Hubo 40 chats.', $messages[1]['content']);
        $this->assertSame('¿Y el lunes?', $messages[2]['content']);
    }

    public function test_the_assistant_stops_when_the_ai_budget_is_paused(): void
    {
        AiSetting::current()->update(['monthly_budget' => 1, 'budget_action' => 'pause']);
        AiTurn::create(['provider' => 'anthropic', 'status' => 'ok', 'cost' => 3]);
        $this->fakeDriver([]);

        $q = app(AuditAssistantService::class)->ask(User::factory()->role('Supervisor')->create(), 'Hola', 'h');

        $this->assertSame('budget', $q->status);
        $this->assertSame([], $this->calls);
    }

    public function test_an_assistant_model_can_be_chosen(): void
    {
        AuditSetting::current()->update(['assistant_model' => 'claude-opus-5-5']);
        $this->fakeDriver([new AiResponse('Listo.', [], 100, 10)]);

        app(AuditAssistantService::class)->ask(User::factory()->role('Supervisor')->create(), 'Hola', 'h');

        $this->assertSame('claude-opus-5-5', $this->calls[0][3]['model']);
    }

    public function test_the_assistant_introduces_itself_with_the_configured_name(): void
    {
        $system = app(AuditAssistantService::class)->system(\App\Models\AiSetting::current());
        $this->assertStringContainsString('Te llamas Jesy', $system['stable']);

        $admin = User::factory()->admin()->create();
        $this->actingAs($admin)->put(route('reports.summaries.settings'), [
            'summaries_enabled' => true, 'period_summaries_enabled' => true, 'chats_per_request' => 8, 'assistant_name' => 'Ana María',
        ])->assertSessionHasNoErrors();
        $this->assertSame('Ana María', AuditSetting::current()->assistantName());
        $this->assertStringContainsString('Te llamas Ana María', app(AuditAssistantService::class)->system(\App\Models\AiSetting::current())['stable']);

        $this->actingAs($admin)->put(route('reports.summaries.settings'), [
            'summaries_enabled' => true, 'period_summaries_enabled' => true, 'chats_per_request' => 8, 'assistant_name' => 'Jesy<script>',
        ])->assertSessionHasErrors('assistant_name');
    }

    public function test_pending_lists_waiting_official_chats_but_not_personal_ones(): void
    {
        $waiting = Conversation::create(['contact_id' => Contact::create(['whatsapp_id' => '51911111111', 'nombre_personalizado' => 'Luis'])->id, 'estado' => 'humano']);
        Message::create(['conversation_id' => $waiting->id, 'contact_id' => $waiting->contact_id, 'direccion' => 'incoming', 'texto_cuerpo' => '¿Hola?']);
        $answered = Conversation::create(['contact_id' => Contact::create(['whatsapp_id' => '51922222222'])->id, 'estado' => 'humano']);
        Message::create(['conversation_id' => $answered->id, 'contact_id' => $answered->contact_id, 'direccion' => 'incoming', 'texto_cuerpo' => 'Hola']);
        Message::create(['conversation_id' => $answered->id, 'contact_id' => $answered->contact_id, 'direccion' => 'outgoing', 'origin' => 'agent', 'texto_cuerpo' => 'Dime']);
        $account = PersonalAccount::create(['name' => 'Celular', 'user_id' => User::factory()->create()->id, 'status' => 'connected']);
        $private = Conversation::create(['contact_id' => Contact::create(['whatsapp_id' => '51933333333'])->id, 'estado' => 'humano', 'personal_account_id' => $account->id]);
        Message::create(['conversation_id' => $private->id, 'contact_id' => $private->contact_id, 'direccion' => 'incoming', 'texto_cuerpo' => 'Privado']);

        $result = app(AuditToolbox::class)->execute('pendientes', []);

        $this->assertSame([$waiting->id], array_column($result['chats_sin_responder'], 'chat_id'));
        $this->assertSame('Luis', $result['chats_sin_responder'][0]['cliente']);
    }

    public function test_call_summaries_are_only_shown_to_who_can_listen_to_recordings(): void
    {
        Call::create(['provider_sid' => 'CA1', 'from' => '+51911111111', 'to' => '+5112345', 'status' => 'completed', 'outcome' => 'answered',
            'started_at' => now(), 'summary' => 'Pidió una torta para el sábado.']);
        $toolbox = app(AuditToolbox::class);
        $args = ['desde' => now('America/Lima')->toDateString(), 'hasta' => now('America/Lima')->toDateString()];

        $this->assertSame('Pidió una torta para el sábado.', $toolbox->forUser(User::factory()->role('Supervisor')->create())->execute('resumenes_llamadas', $args)['filas'][0]['resumen']);
        $this->assertNull($toolbox->forUser(User::factory()->role('Asesor')->create())->execute('resumenes_llamadas', $args)['filas'][0]['resumen']);
    }

    public function test_daily_summary_and_reason_tools_filter_and_count(): void
    {
        $this->summary();
        $this->summary(['reason' => 'precio', 'sentiment' => 'positivo', 'outcome' => 'venta', 'summary' => 'Compró una torta.']);
        $toolbox = app(AuditToolbox::class);

        $rows = $toolbox->execute('resumenes_diarios', ['desde' => '2026-12-01', 'hasta' => '2026-12-07', 'motivo' => 'deliv']);
        $this->assertSame(1, $rows['total']);
        $this->assertSame('Rosa', $rows['filas'][0]['cliente']);

        $counts = $toolbox->execute('motivos_frecuentes', ['desde' => '2026-12-07', 'hasta' => '2026-12-07']);
        $this->assertSame(['delivery' => 1, 'precio' => 1], collect($counts['motivos'])->sortKeys()->all());
        $this->assertSame(2, $counts['chats']);

        $this->assertArrayHasKey('error', $toolbox->execute('borrar_todo', []));
    }

    public function test_chat_messages_tool_reads_what_the_operator_wrote(): void
    {
        $carla = User::factory()->create(['nombre' => 'Carla']);
        $other = User::factory()->create(['nombre' => 'Pedro']);
        $at = now('America/Lima')->startOfDay()->addHours(10)->utc();
        $say = fn (Conversation $c, string $dir, string $text, ?int $user = null, ?string $origin = null) => tap(Message::create([
            'conversation_id' => $c->id, 'contact_id' => $c->contact_id, 'direccion' => $dir, 'texto_cuerpo' => $text, 'user_id' => $user, 'origin' => $origin,
        ]), fn ($m) => $m->forceFill(['created_at' => $at->copy()->addMinutes($m->id)])->save());

        $chat = Conversation::create(['contact_id' => Contact::create(['whatsapp_id' => '51911111111', 'nombre_personalizado' => 'Rosa'])->id, 'estado' => 'humano']);
        $say($chat, 'incoming', 'Mi pedido llegó tarde');
        $say($chat, 'outgoing', 'Hola, soy el asistente', null, 'ai');
        $say($chat, 'outgoing', 'Disculpe la demora, le enviamos un descuento', $carla->id, 'agent');
        $notHers = Conversation::create(['contact_id' => Contact::create(['whatsapp_id' => '51922222222'])->id, 'estado' => 'humano']);
        $say($notHers, 'outgoing', 'Hola', $other->id, 'agent');
        $account = PersonalAccount::create(['name' => 'Celular', 'user_id' => $carla->id, 'status' => 'connected']);
        $private = Conversation::create(['contact_id' => Contact::create(['whatsapp_id' => '51933333333'])->id, 'estado' => 'humano', 'personal_account_id' => $account->id]);
        $say($private, 'outgoing', 'Mensaje privado', $carla->id, 'agent');

        $today = now('America/Lima')->toDateString();
        $result = app(AuditToolbox::class)->execute('mensajes_chats', ['desde' => $today, 'hasta' => $today, 'operador_id' => $carla->id]);

        $this->assertSame([$chat->id], array_column($result['chats'], 'chat_id'));
        $this->assertSame('Rosa', $result['chats'][0]['cliente']);
        $this->assertSame(['cliente', 'bot', 'Carla'], array_column($result['chats'][0]['mensajes'], 'de'));
        $this->assertSame('Disculpe la demora, le enviamos un descuento', $result['chats'][0]['mensajes'][2]['texto']);

        $one = app(AuditToolbox::class)->execute('mensajes_chats', ['desde' => $today, 'hasta' => $today, 'chat_id' => $private->id]);
        $this->assertSame([], $one['chats'], 'nunca lee números personales');
    }

    public function test_the_page_and_endpoints_require_the_audit_permission(): void
    {
        $this->actingAs(User::factory()->role('Asesor')->create())->get(route('audit.index'))->assertForbidden();

        $boss = User::factory()->role('Supervisor')->create();
        $this->actingAs($boss)->get(route('audit.index'))->assertOk()
            ->assertInertia(fn (AssertableInertia $p) => $p->component('Audit/Assistant')->where('ready', true)->has('thread'));

        $this->fakeDriver([new AiResponse('Todo bien.', [], 10, 5)]);
        $this->actingAs($boss)->postJson(route('audit.ask'), ['question' => '¿Cómo vamos?', 'thread' => 'abc', 'from' => '2026-12-01', 'to' => '2026-12-07'])
            ->assertOk()->assertJson(['answer' => 'Todo bien.', 'status' => 'ok']);
        $this->assertEqualsCanonicalizing(['from' => '2026-12-01', 'to' => '2026-12-07'], AuditQuestion::sole()->context);
    }

    public function test_dictation_is_transcribed_with_whisper(): void
    {
        AiSetting::current()->update(['transcription_api_key' => 'sk-whisper']);
        Http::fake(['api.openai.com/v1/audio/transcriptions' => Http::response(['text' => ' ¿Quién vendió más esta semana? '])]);

        $this->actingAs(User::factory()->role('Supervisor')->create())
            ->post(route('audit.transcribe'), ['audio' => UploadedFile::fake()->create('pregunta.webm', 20, 'audio/webm')])
            ->assertOk()->assertJson(['text' => '¿Quién vendió más esta semana?']);
    }
}
