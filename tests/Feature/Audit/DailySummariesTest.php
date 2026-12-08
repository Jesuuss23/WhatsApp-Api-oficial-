<?php

namespace Tests\Feature\Audit;

use App\Jobs\SummarizeDailyChatsJob;
use App\Models\AgentDailyMetric;
use App\Models\AiSetting;
use App\Models\AiTurn;
use App\Models\AuditSetting;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\DailyConversationSummary;
use App\Models\Message;
use App\Models\Order;
use App\Models\PeriodSummary;
use App\Models\PersonalAccount;
use App\Models\User;
use App\Services\Ai\AiEngine;
use App\Services\Audit\AgentMetricsService;
use App\Services\Audit\ChatSummarizer;
use App\Services\Audit\DailyChatMetrics;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia;
use Mockery;
use Tests\TestCase;

class DailySummariesTest extends TestCase
{
    use RefreshDatabase;

    private const DAY = '2026-12-06'; // domingo

    private array $prompts = [];

    private array $models = [];

    protected function setUp(): void
    {
        parent::setUp();
        AiSetting::current()->update(['provider' => 'anthropic', 'api_key' => 'sk-test', 'model' => 'claude-sonnet-5-5']);
    }

    private function enable(array $attrs = []): void
    {
        AuditSetting::current()->update(array_merge(['summaries_enabled' => true, 'summary_model' => 'claude-haiku-5-5', 'chats_per_request' => 8], $attrs));
    }

    /** IA falsa: responde a cada chat del lote con un resumen. */
    private function fakeAi(?callable $reply = null): void
    {
        $engine = Mockery::mock(AiEngine::class);
        $engine->shouldReceive('complete')->andReturnUsing(function (AiSetting $s, string $system, string $prompt) use ($reply) {
            $this->prompts[] = $prompt;
            $this->models[] = $s->resolvedModel();
            if ($reply) {
                return $reply($prompt);
            }
            preg_match_all('/### Chat (\d+)/', $prompt, $m);

            return "```json\n".json_encode(array_map(fn ($id) => [
                'id' => (int) $id, 'topic' => 'Precio del delivery', 'reason' => 'Delivery', 'sentiment' => 'negativo',
                'outcome' => 'reclamo', 'summary' => "Resumen del chat {$id}",
            ], $m[1]))."\n```";
        });
        $this->app->instance(AiEngine::class, $engine);
    }

    private function chat(?int $personalAccountId = null, array $contact = []): Conversation
    {
        $c = Contact::create(array_merge(['whatsapp_id' => '519'.random_int(10000000, 99999999), 'channel' => 'whatsapp', 'nombre_whatsapp' => 'Cliente'], $contact));

        return Conversation::create(['contact_id' => $c->id, 'estado' => 'humano', 'personal_account_id' => $personalAccountId]);
    }

    /** Mensaje a una hora de Lima del día de prueba. */
    private function msg(Conversation $conv, string $time, string $dir, array $attrs = [], string $day = self::DAY): Message
    {
        $m = new Message(array_merge([
            'conversation_id' => $conv->id, 'contact_id' => $conv->contact_id, 'direccion' => $dir,
            'tipo' => 'text', 'texto_cuerpo' => 'Hola, quisiera saber el precio del envío a Miraflores por favor',
        ], $attrs));
        $at = Carbon::parse("{$day} {$time}", 'America/Lima')->timezone(config('app.timezone'));
        $m->created_at = $at;
        $m->updated_at = $at;
        $m->save();

        return $m;
    }

    public function test_metrics_are_computed_without_ai_for_official_line_chats_of_that_day(): void
    {
        $agent = User::factory()->role('Asesor')->create();
        $conv = $this->chat();
        $this->msg($conv, '09:00', 'incoming', [], '2026-12-05'); // día anterior
        $this->msg($conv, '10:00', 'incoming');
        $this->msg($conv, '10:01', 'outgoing', ['origin' => 'ai', 'texto_cuerpo' => 'Hola, te ayudo']);
        $this->msg($conv, '10:05', 'outgoing', ['origin' => 'agent', 'user_id' => $agent->id, 'texto_cuerpo' => 'El envío cuesta 10 soles']);
        $this->msg($conv, '23:50', 'incoming', ['texto_cuerpo' => '¿Y llega hoy?']);
        $order = Order::create(['conversation_id' => $conv->id, 'contact_id' => $conv->contact_id, 'client_name' => 'Cliente', 'phone' => '51911111111',
            'address' => 'Av. 1', 'district' => 'Miraflores', 'order_details' => 'Torta', 'subtotal' => 85.5, 'total' => 85.5]);
        $order->forceFill(['created_at' => Carbon::parse(self::DAY.' 11:00', 'America/Lima')])->save();

        $private = $this->chat(PersonalAccount::create(['name' => 'Celular', 'user_id' => $agent->id, 'status' => 'connected'])->id);
        $this->msg($private, '12:00', 'incoming');
        $group = $this->chat(null, ['channel' => 'group', 'whatsapp_id' => 'grp:1']);
        $this->msg($group, '12:00', 'incoming');

        $this->assertSame(1, app(DailyChatMetrics::class)->build(self::DAY));

        $row = DailyConversationSummary::sole();
        $this->assertSame($conv->id, $row->conversation_id);
        $this->assertSame(2, $row->customer_messages);
        $this->assertSame(1, $row->agent_messages);
        $this->assertSame(1, $row->ai_messages);
        $this->assertTrue($row->human_intervened);
        $this->assertSame([$agent->id], $row->agent_ids);
        $this->assertSame($agent->id, $row->user_id);
        $this->assertSame(60, $row->first_response_seconds);
        $this->assertSame(300, $row->first_agent_response_seconds);
        $this->assertTrue($row->unanswered);
        $this->assertSame(1, $row->orders_created);
        $this->assertEquals(85.5, $row->orders_amount);
        $this->assertSame('pending', $row->ai_status);
    }

    public function test_trivial_chats_are_not_sent_to_the_ai(): void
    {
        $this->enable();
        $this->fakeAi();
        $thanks = $this->chat();
        $this->msg($thanks, '10:00', 'incoming', ['texto_cuerpo' => 'Gracias!']);
        $campaign = $this->chat();
        $this->msg($campaign, '10:00', 'outgoing', ['origin' => 'automation', 'texto_cuerpo' => 'Promo de diciembre']);

        (new SummarizeDailyChatsJob(self::DAY))->handle(app(DailyChatMetrics::class), app(ChatSummarizer::class), app(AgentMetricsService::class), app(\App\Services\Audit\PeriodSummarizer::class));

        $this->assertSame([], $this->prompts);
        $this->assertSame(['skipped'], DailyConversationSummary::pluck('ai_status')->unique()->values()->all());
        $this->assertSame('sin_respuesta', DailyConversationSummary::where('conversation_id', $campaign->id)->value('outcome'));
    }

    public function test_chats_are_summarized_in_batches_with_the_cheap_model(): void
    {
        $this->enable(['chats_per_request' => 2]);
        $this->fakeAi();
        foreach (range(1, 3) as $i) {
            $c = $this->chat();
            $this->msg($c, '10:00', 'incoming');
        }

        app(DailyChatMetrics::class)->build(self::DAY);
        $result = app(ChatSummarizer::class)->summarize(self::DAY);

        $this->assertSame(3, $result['summarized']);
        $this->assertCount(2, $this->prompts);
        $this->assertSame(['claude-haiku-5-5'], array_values(array_unique($this->models)));
        $row = DailyConversationSummary::first();
        $this->assertSame('ok', $row->ai_status);
        $this->assertSame('delivery', $row->reason);
        $this->assertSame('negativo', $row->sentiment);
        $this->assertSame('reclamo', $row->outcome);
        $this->assertSame("Resumen del chat {$row->id}", $row->summary);
    }

    public function test_the_transcript_is_compact_and_carries_the_previous_summary(): void
    {
        $agent = User::factory()->role('Asesor')->create(['nombre' => 'Carla']);
        $conv = $this->chat();
        DailyConversationSummary::create(['date' => '2026-12-05', 'conversation_id' => $conv->id, 'contact_id' => $conv->contact_id, 'summary' => 'Pidió precios de tortas.', 'ai_status' => 'ok']);
        $this->msg($conv, '10:00', 'incoming', ['tipo' => 'audio', 'texto_cuerpo' => null, 'transcripcion' => 'quiero la torta de chocolate']);
        $this->msg($conv, '10:02', 'incoming', ['tipo' => 'image', 'texto_cuerpo' => 'así la quiero']);
        $this->msg($conv, '10:03', 'outgoing', ['origin' => 'agent', 'user_id' => $agent->id, 'texto_cuerpo' => str_repeat('a', 900)]);

        $row = app(DailyChatMetrics::class)->buildOne($conv, self::DAY);
        $text = app(ChatSummarizer::class)->transcript($row, self::DAY);

        $this->assertStringContainsString('Resumen del día anterior: Pidió precios de tortas.', $text);
        $this->assertStringContainsString('[10:00] Cliente: (audio) quiero la torta de chocolate', $text);
        $this->assertStringContainsString('[10:02] Cliente: [imagen] así la quiero', $text);
        $this->assertStringContainsString('Asesor Carla: '.str_repeat('a', 400), $text);
        $this->assertStringNotContainsString(str_repeat('a', 501), $text);
    }

    public function test_nothing_goes_to_the_ai_while_disabled_or_paused_by_budget(): void
    {
        $this->fakeAi();
        $c = $this->chat();
        $this->msg($c, '10:00', 'incoming');
        app(DailyChatMetrics::class)->build(self::DAY);

        app(ChatSummarizer::class)->summarize(self::DAY);
        $this->assertSame('off', DailyConversationSummary::value('ai_status'));

        $this->enable();
        DailyConversationSummary::query()->update(['ai_status' => 'pending']);
        AiSetting::current()->update(['monthly_budget' => 1, 'budget_action' => 'pause']);
        AiTurn::create(['provider' => 'anthropic', 'status' => 'ok', 'cost' => 5]);

        $result = app(ChatSummarizer::class)->summarize(self::DAY);
        $this->assertTrue($result['paused']);
        $this->assertSame('budget', DailyConversationSummary::value('ai_status'));
        $this->assertSame([], $this->prompts);
    }

    public function test_rerunning_a_day_only_resummarizes_chats_with_new_messages(): void
    {
        $this->enable();
        $this->fakeAi();
        $a = $this->chat();
        $this->msg($a, '10:00', 'incoming');
        $b = $this->chat();
        $this->msg($b, '10:00', 'incoming');

        app(DailyChatMetrics::class)->build(self::DAY);
        app(ChatSummarizer::class)->summarize(self::DAY);
        $this->assertCount(1, $this->prompts);

        $this->msg($b, '11:00', 'incoming', ['texto_cuerpo' => 'Ya pagué, adjunto el comprobante del pedido']);
        app(DailyChatMetrics::class)->build(self::DAY);
        $this->assertSame('ok', DailyConversationSummary::where('conversation_id', $a->id)->value('ai_status'));
        $this->assertSame('pending', DailyConversationSummary::where('conversation_id', $b->id)->value('ai_status'));

        app(ChatSummarizer::class)->summarize(self::DAY);
        $this->assertCount(2, $this->prompts);
        $this->assertStringNotContainsString('### Chat '.DailyConversationSummary::where('conversation_id', $a->id)->value('id')."\n", $this->prompts[1]);
    }

    public function test_a_malformed_ai_reply_marks_the_batch_as_error_and_keeps_the_metrics(): void
    {
        $this->enable();
        $this->fakeAi(fn () => 'No puedo ayudar con eso.');
        $c = $this->chat();
        $this->msg($c, '10:00', 'incoming');

        app(DailyChatMetrics::class)->build(self::DAY);
        $result = app(ChatSummarizer::class)->summarize(self::DAY);

        $this->assertSame(1, $result['errors']);
        $row = DailyConversationSummary::sole();
        $this->assertSame('error', $row->ai_status);
        $this->assertSame(1, $row->customer_messages);
    }

    public function test_agent_metrics_add_up_by_day_and_range(): void
    {
        $ana = User::factory()->role('Asesor')->create(['nombre' => 'Ana']);
        foreach (['2026-12-05', self::DAY] as $i => $day) {
            $c = $this->chat();
            $this->msg($c, '10:00', 'incoming', [], $day);
            $this->msg($c, $i ? '10:10' : '10:02', 'outgoing', ['origin' => 'agent', 'user_id' => $ana->id], $day);
            app(DailyChatMetrics::class)->build($day);
            app(AgentMetricsService::class)->build($day);
        }
        \App\Models\Call::create(['provider_sid' => 'CA1', 'from' => '+5191', 'to' => '+5192', 'status' => 'completed', 'user_id' => $ana->id,
            'answered_at' => Carbon::parse(self::DAY.' 15:00', 'America/Lima'), 'talk_seconds' => 120, 'started_at' => now()]);
        app(AgentMetricsService::class)->build(self::DAY);

        $this->assertSame(2, AgentDailyMetric::count());
        $day = AgentDailyMetric::where('date', self::DAY)->sole();
        $this->assertSame(600, $day->first_response_median);
        $this->assertSame(1, $day->calls_answered);

        $range = app(AgentMetricsService::class)->range('2026-12-05', self::DAY)->sole();
        $this->assertSame('Ana', $range['name']);
        $this->assertSame(2, $range['chats_attended']);
        $this->assertSame(2, $range['messages_sent']);
        $this->assertSame(360, $range['first_response_avg']);
        $this->assertSame(2, $range['call_minutes']);
    }

    public function test_sunday_closes_the_week_with_one_report_per_operator_and_the_team(): void
    {
        $this->enable();
        $this->fakeAi(fn ($prompt) => str_contains($prompt, '### Chat')
            ? json_encode([['id' => (int) preg_replace('/\D.*/s', '', explode('### Chat ', $prompt)[1]), 'topic' => 'x', 'reason' => 'precio', 'sentiment' => 'positivo', 'outcome' => 'venta', 'summary' => 'Compró.']])
            : 'Buena semana. Fortalezas: rapidez.');
        $agent = User::factory()->role('Asesor')->create();
        $c = $this->chat();
        $this->msg($c, '10:00', 'incoming');
        $this->msg($c, '10:03', 'outgoing', ['origin' => 'agent', 'user_id' => $agent->id]);

        (new SummarizeDailyChatsJob(self::DAY))->handle(app(DailyChatMetrics::class), app(ChatSummarizer::class), app(AgentMetricsService::class), app(\App\Services\Audit\PeriodSummarizer::class));

        $weeks = PeriodSummary::where('period', 'week')->get();
        $this->assertCount(2, $weeks);
        $team = $weeks->firstWhere('user_id', null);
        $this->assertSame('2026-11-30', $team->period_start);
        $this->assertSame('2026-12-06', $team->period_end);
        $this->assertSame('ok', $team->ai_status);
        $this->assertSame(['precio' => 1], $team->top_reasons);
        $this->assertSame(1, $team->metrics['with_human']);
        $this->assertStringContainsString('Compró.', end($this->prompts));
        $this->assertSame(self::DAY, AuditSetting::current()->last_run_date);
    }

    public function test_the_month_report_reads_the_weeks_not_the_chats(): void
    {
        $this->enable();
        $this->fakeAi(fn () => 'Mes correcto.');
        $agent = User::factory()->role('Asesor')->create();
        AgentDailyMetric::create(['date' => '2026-11-20', 'user_id' => $agent->id, 'chats_attended' => 3]);
        DailyConversationSummary::create(['date' => '2026-11-20', 'conversation_id' => $this->chat()->id, 'contact_id' => Contact::first()->id, 'user_id' => $agent->id, 'summary' => 'Chat suelto', 'ai_status' => 'ok']);
        PeriodSummary::create(['period' => 'week', 'period_start' => '2026-11-16', 'period_end' => '2026-11-22', 'user_id' => $agent->id, 'summary' => 'Semana con demoras en la tarde.', 'ai_status' => 'ok']);

        app(\App\Services\Audit\PeriodSummarizer::class)->generateOne('month', '2026-11-01', '2026-11-30', $agent->id);

        $this->assertStringContainsString('Semana con demoras en la tarde.', $this->prompts[0]);
        $this->assertStringNotContainsString('Chat suelto', $this->prompts[0]);
    }

    public function test_page_permissions_and_actions(): void
    {
        Queue::fake();
        $this->actingAs(User::factory()->role('Asesor')->create())->get(route('reports.summaries.index'))->assertForbidden();

        $c = $this->chat();
        DailyConversationSummary::create(['date' => self::DAY, 'conversation_id' => $c->id, 'contact_id' => $c->contact_id, 'summary' => 'Consultó precios', 'sentiment' => 'neutral', 'outcome' => 'consulta', 'ai_status' => 'ok', 'customer_messages' => 2]);

        $supervisor = User::factory()->role('Supervisor')->create();
        $this->actingAs($supervisor)->get(route('reports.summaries.index', ['date' => self::DAY]))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $p) => $p->component('Reports/DailySummaries')
                ->where('kpis.chats', 1)
                ->where('rows.data.0.summary', 'Consultó precios')
                ->where('canManage', false));
        $this->actingAs($supervisor)->put(route('reports.summaries.settings'), ['summaries_enabled' => true, 'period_summaries_enabled' => true, 'chats_per_request' => 8])->assertForbidden();

        $admin = User::factory()->admin()->create();
        $this->actingAs($admin)->put(route('reports.summaries.settings'), ['summaries_enabled' => true, 'period_summaries_enabled' => false, 'summary_model' => 'claude-haiku-5-5', 'chats_per_request' => 6])
            ->assertSessionHas('success');
        $this->assertTrue(AuditSetting::current()->summaries_enabled);
        $this->assertSame(6, AuditSetting::current()->chats_per_request);

        $this->actingAs($admin)->post(route('reports.summaries.run'), ['date' => self::DAY])->assertSessionHas('success');
        Queue::assertPushed(SummarizeDailyChatsJob::class, fn ($job) => $job->date === self::DAY);
    }
}
