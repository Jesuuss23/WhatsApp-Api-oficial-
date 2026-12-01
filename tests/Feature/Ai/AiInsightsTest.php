<?php

namespace Tests\Feature\Ai;

use App\Jobs\ProcessAiResponseJob;
use App\Models\AiAlert;
use App\Models\AiPromptVersion;
use App\Models\AiSetting;
use App\Models\AiTestCase;
use App\Models\AiTestRun;
use App\Models\AiTurn;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\Order;
use App\Models\User;
use App\Services\Ai\AiBudget;
use App\Services\Ai\AiInsights;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Plan 12: gasto y tope mensual, motivos de derivación, embudo y conversaciones de prueba.
 */
class AiInsightsTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Event::fake();
        config(['services.whatsapp.token' => 'token-de-prueba-largo', 'services.whatsapp.phone_number_id' => '123']);
        AiSetting::current()->update(['provider' => 'openai', 'api_key' => 'sk-test', 'debounce_seconds' => 0]);
        $this->admin = User::factory()->admin()->create();
    }

    private function conversation(string $phone = '51911111111'): Conversation
    {
        $contact = Contact::create(['whatsapp_id' => $phone, 'nombre_whatsapp' => 'Rosa']);

        return Conversation::create(['contact_id' => $contact->id, 'estado' => 'bot']);
    }

    private function turn(float $cost, ?Conversation $c = null, array $attrs = []): AiTurn
    {
        $turn = AiTurn::create(array_merge([
            'conversation_id' => $c?->id, 'provider' => 'anthropic', 'model' => 'claude-sonnet-5-5', 'status' => 'ok', 'cost' => $cost,
        ], $attrs));
        if (isset($attrs['created_at'])) {
            $turn->forceFill(['created_at' => $attrs['created_at']])->saveQuietly();
        }
        AiBudget::afterTurn($turn);

        return $turn;
    }

    private function message(Conversation $c, string $dir, string $text, ?string $origin = null, array $attrs = []): Message
    {
        $m = Message::create(array_merge([
            'conversation_id' => $c->id, 'contact_id' => $c->contact_id, 'direccion' => $dir, 'tipo' => 'text',
            'estado' => 'read', 'texto_cuerpo' => $text, 'origin' => $origin,
        ], $attrs));
        if (isset($attrs['created_at'])) {
            $m->forceFill(['created_at' => $attrs['created_at']])->saveQuietly();
        }

        return $m;
    }

    private function order(Conversation $c, array $attrs = []): Order
    {
        return Order::create(array_merge([
            'conversation_id' => $c->id, 'contact_id' => $c->contact_id, 'seller_type' => 'ia', 'client_name' => 'Rosa',
            'phone' => '51911111111', 'address' => 'Av. 1', 'district' => 'SJL', 'order_details' => '1 Cuy',
            'subtotal' => 40, 'delivery_cost' => 5, 'total' => 45, 'status' => 'pendiente_pago',
        ], $attrs));
    }

    private $sequence = null;

    /** Respuestas de OpenAI en orden; llamadas sucesivas agregan a la misma secuencia. */
    private function fakeOpenAi(array ...$responses): void
    {
        $first = $this->sequence === null;
        $this->sequence ??= Http::sequence();
        foreach ($responses as $r) {
            $this->sequence->push($r);
        }
        if (! $first) {
            return;
        }
        $sequence = $this->sequence;
        Http::fake(['api.openai.com/*' => $sequence, 'graph.facebook.com/*' => fn () => Http::response(['messages' => [['id' => 'wamid.'.uniqid('', true)]]])]);
    }

    private static function text(string $text): array
    {
        return ['choices' => [['message' => ['content' => $text]]], 'usage' => ['prompt_tokens' => 100, 'completion_tokens' => 10]];
    }

    private static function toolCall(string $name, array $args = []): array
    {
        return ['choices' => [['message' => ['content' => null, 'tool_calls' => [['id' => 'c1', 'type' => 'function', 'function' => ['name' => $name, 'arguments' => json_encode($args)]]]]]], 'usage' => ['prompt_tokens' => 100, 'completion_tokens' => 10]];
    }

    // ------------------------------------------------------------------
    // Gasto y tope mensual
    // ------------------------------------------------------------------

    public function test_list_prices_are_used_when_the_panel_has_none(): void
    {
        $settings = AiSetting::current();
        $settings->update(['provider' => 'anthropic', 'model' => 'claude-sonnet-5-5', 'price_input_per_million' => 0, 'price_output_per_million' => 0]);

        $this->assertSame(['input' => 2.0, 'output' => 10.0, 'cache_read' => 0.10, 'cache_write' => 2.5], $settings->prices());
        $this->assertEqualsWithDelta(0.000010 + 0.000020, $settings->costFor(5, 2), 1e-9);

        $settings->update(['price_input_per_million' => 3, 'price_output_per_million' => 15]);
        $this->assertSame(['input' => 3.0, 'output' => 15.0, 'cache_read' => 0.3, 'cache_write' => 3.75], $settings->fresh()->prices());
    }

    public function test_budget_alerts_once_at_threshold_and_once_at_the_cap(): void
    {
        AiSetting::current()->update(['monthly_budget' => 10, 'budget_alert_percent' => 80]);

        $this->turn(5);
        $this->assertSame(0, $this->admin->notifications()->count());

        $this->turn(3.5);   // 85 %
        $this->turn(0.2);   // sigue en 87 %: no repite
        $this->assertSame(1, $this->admin->notifications()->where('data->alert_type', 'ai_budget')->count());

        $this->turn(2);     // 107 %
        $this->turn(1);
        $alerts = $this->admin->notifications()->where('data->alert_type', 'ai_budget')->get();
        $this->assertCount(2, $alerts);
        $this->assertStringContainsString('tope', $alerts->sortBy('created_at')->last()->data['title']);
        $this->assertEquals([80, 100], AiSetting::current()->budget_alerts[now('America/Lima')->format('Y-m')]);
    }

    public function test_paused_budget_hands_chats_to_an_agent_without_calling_the_model(): void
    {
        AiSetting::current()->update(['monthly_budget' => 1, 'budget_action' => 'pause']);
        $this->turn(1.5);
        $this->fakeOpenAi(self::text('no debería'));

        $c = $this->conversation();
        $m = $this->message($c, 'incoming', 'hola');
        app()->call([new ProcessAiResponseJob($c->id, $m->id), 'handle']);

        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'openai'));
        $this->assertSame('humano', $c->fresh()->estado);
        $alert = AiAlert::sole();
        $this->assertSame('presupuesto_ia', $alert->type);
        $this->assertSame('presupuesto', $alert->reason);
        $this->assertTrue(AiBudget::summary()['paused']);
    }

    public function test_engine_settings_save_budget_and_reset_the_month_alerts(): void
    {
        AiSetting::current()->update(['budget_alerts' => [now('America/Lima')->format('Y-m') => [80]]]);

        $this->actingAs($this->admin)->put('/ai-settings/engine', [
            'provider' => 'anthropic', 'model' => 'claude-sonnet-5-5', 'temperature' => 0.4, 'max_output_tokens' => 800,
            'history_messages' => 20, 'debounce_seconds' => 8, 'price_input_per_million' => 0, 'price_output_per_million' => 0,
            'ai_effort' => 'medium', 'monthly_budget' => 50, 'budget_alert_percent' => 75, 'budget_action' => 'pause',
        ])->assertSessionHasNoErrors();

        $s = AiSetting::current();
        $this->assertSame('medium', $s->ai_effort);
        $this->assertSame(50.0, $s->monthly_budget);
        $this->assertSame('pause', $s->budget_action);
        $this->assertNull($s->budget_alerts);
    }

    public function test_dashboard_shows_live_ai_spend_only_to_managers(): void
    {
        AiSetting::current()->update(['monthly_budget' => 20]);
        $c = $this->conversation();
        $this->turn(2, $c, ['cache_read_tokens' => 900, 'input_tokens' => 100]);
        $this->turn(0.5, null, ['is_simulation' => true]);
        $this->order($c, ['status' => 'aprobado_delivery']);

        $data = $this->actingAs($this->admin)->getJson('/dashboard/ai-spend')->assertOk()->json();
        $this->assertEquals(2.5, $data['month']);
        $this->assertSame(13, $data['percent']);
        $this->assertSame(90, $data['cache_hit']);
        $this->assertEquals(2.5, $data['cost_per_sale']);
        $this->assertSame(1, $data['turns_today']);

        $this->actingAs($this->admin)->get('/dashboard')->assertInertia(fn ($p) => $p->where('aiSpend.month', 2.5));

        $agent = User::factory()->role('Asesor')->create();
        $this->actingAs($agent)->getJson('/dashboard/ai-spend')->assertForbidden();
        $this->actingAs($agent)->get('/dashboard')->assertInertia(fn ($p) => $p->where('aiSpend', null));
    }

    // ------------------------------------------------------------------
    // Motivos
    // ------------------------------------------------------------------

    public function test_handoff_reason_is_chosen_from_a_fixed_list(): void
    {
        $c = $this->conversation();
        $this->fakeOpenAi(self::toolCall('derivar_a_asesor', ['motivo' => 'sin_cobertura', 'resumen' => 'Vive en Chosica']), self::text('Te paso con un asesor.'));
        $m = $this->message($c, 'incoming', 'llegan a chosica?');
        app()->call([new ProcessAiResponseJob($c->id, $m->id), 'handle']);

        $alert = AiAlert::sole();
        $this->assertSame('sin_cobertura', $alert->reason);
        $this->assertStringContainsString('Sin cobertura', $alert->ai_context);

        $tool = collect(\App\Services\Ai\AiToolbox::definitions())->firstWhere('name', 'derivar_a_asesor');
        $this->assertSame(AiAlert::AI_REASONS, $tool['parameters']['properties']['motivo']['enum']);
    }

    public function test_keyword_and_limit_handoffs_get_their_reason(): void
    {
        $this->fakeOpenAi(self::text('x'));
        $c = $this->conversation();
        $m = $this->message($c, 'incoming', 'quiero poner un reclamo');
        app()->call([new ProcessAiResponseJob($c->id, $m->id), 'handle']);
        $this->assertSame('molesto', AiAlert::latest('id')->first()->reason);

        $c2 = $this->conversation('51922222222');
        $m2 = $this->message($c2, 'incoming', 'pásame con un asesor');
        app()->call([new ProcessAiResponseJob($c2->id, $m2->id), 'handle']);
        $this->assertSame('pide_persona', AiAlert::latest('id')->first()->reason);
    }

    // ------------------------------------------------------------------
    // Embudo y reporte
    // ------------------------------------------------------------------

    public function test_report_builds_funnels_weekly_conversion_and_loss_reasons(): void
    {
        // Ganada por la IA y entregada.
        $won = $this->conversation('51900000001');
        $this->turn(0.02, $won);
        $this->message($won, 'outgoing', 'El cuy cuesta S/ 45.00', 'ai');
        $this->order($won, ['status' => 'entregado']);

        // Cotizada por la IA, el cliente dice que está caro y se va.
        $price = $this->conversation('51900000002');
        $this->turn(0.02, $price, ['created_at' => now()->subDays(2)]);
        $this->message($price, 'incoming', 'uy muy caro, lo dejo', null, ['created_at' => now()->subDays(2)]);
        $this->message($price, 'outgoing', 'Cuesta S/ 45', 'ai', ['created_at' => now()->subDays(2)]);

        // Sin cobertura según la herramienta.
        $zone = $this->conversation('51900000003');
        $this->turn(0.02, $zone, ['created_at' => now()->subDays(2), 'tool_calls' => [['name' => 'consultar_delivery', 'arguments' => ['distrito' => 'Chosica'], 'result' => ['cobertura' => false]]]]);
        $this->message($zone, 'incoming', 'llegan a chosica', null, ['created_at' => now()->subDays(2)]);

        // Derivada y cerrada por un asesor.
        $rescued = $this->conversation('51900000004');
        $this->turn(0.02, $rescued);
        AiAlert::create(['conversation_id' => $rescued->id, 'type' => 'derivacion_humana', 'reason' => 'pedido_especial', 'severity' => 'media', 'key_message' => 'x', 'ai_context' => 'x', 'is_resolved' => false]);
        $this->message($rescued, 'outgoing', 'Te lo armo por S/ 120', 'agent');
        $this->order($rescued, ['seller_type' => 'humano', 'status' => 'aprobado_delivery']);

        // Alerta antigua sin motivo: se clasifica por el texto.
        AiAlert::create(['conversation_id' => $rescued->id, 'type' => 'limite_intercambios', 'severity' => 'baja', 'key_message' => 'x', 'ai_context' => 'Llegó al límite', 'is_resolved' => false]);

        $report = app(AiInsights::class)->report(30);

        $ia = collect($report['funnels']['ia'])->pluck('count', 'key');
        $this->assertEquals(['saludo' => 4, 'cotizacion' => 2, 'pedido' => 1, 'pago' => 1, 'entrega' => 1], $ia->all());
        $agent = collect($report['funnels']['asesor'])->pluck('count', 'key');
        $this->assertEquals(['saludo' => 1, 'cotizacion' => 1, 'pedido' => 1, 'pago' => 1, 'entrega' => 0], $agent->all());

        $this->assertSame(['total' => 1, 'rescued' => 1], $report['handoff']);
        $this->assertEqualsCanonicalizing(['pedido_especial', 'sin_cierre'], collect($report['handoff_reasons']['items'])->pluck('key')->all());

        $loss = collect($report['loss_reasons']['items'])->pluck('count', 'key');
        $this->assertSame(1, $loss['precio']);
        $this->assertSame(1, $loss['sin_cobertura']);

        $this->assertEqualsWithDelta(0.08, $report['cost']['total'], 1e-6);
        $this->assertEqualsWithDelta(0.08, $report['cost']['per_sale'], 1e-6);

        $this->assertCount(8, $report['weekly']);
        $this->assertSame(4, collect($report['weekly'])->sum('handled'));
        $this->assertSame(1, collect($report['weekly'])->sum('won'));

        $this->actingAs($this->admin)->get('/reports/ai?days=7')->assertOk()
            ->assertInertia(fn ($p) => $p->component('Reports/AiPerformance')->where('report.days', 7));
        $this->actingAs(User::factory()->role('Asesor')->create())->get('/reports/ai')->assertForbidden();
    }

    public function test_chat_panel_shows_the_conversation_stage(): void
    {
        $c = $this->conversation();
        $this->assertSame('Sin responder', AiInsights::stageFor($c)['label']);
        $this->message($c, 'outgoing', 'Hola, ¿qué buscas?', 'ai');
        $this->assertSame(['stage' => 'saludo', 'label' => 'Saludo', 'by' => 'ia'], AiInsights::stageFor($c));
        $this->message($c, 'outgoing', 'Son S/ 90', 'agent');
        $this->assertSame('cotizacion', AiInsights::stageFor($c)['stage']);
        $this->order($c, ['status' => 'en_ruta']);
        $this->assertSame(['stage' => 'pago', 'label' => 'Pago', 'by' => 'ia'], AiInsights::stageFor($c));
    }

    // ------------------------------------------------------------------
    // Conversaciones de prueba
    // ------------------------------------------------------------------

    private function sections(string $business = 'Vendemos cuyes.'): array
    {
        return ['business' => $business] + AiPromptVersion::defaults();
    }

    private function testCase(): AiTestCase
    {
        return AiTestCase::create([
            'name' => 'Pregunta el precio',
            'turns' => ['cuánto cuesta el cuy?'],
            'expect' => ['tools_called' => ['buscar_productos'], 'not_contains' => ['validado'], 'max_chars' => 100],
        ]);
    }

    public function test_test_cases_can_be_created_and_examples_loaded(): void
    {
        $this->actingAs($this->admin)->postJson('/ai-tests', [
            'name' => 'Ya pagó sin foto', 'turns' => ['ya pagué'],
            'expect' => ['tools_not_called' => ['registrar_comprobante'], 'not_contains' => ['validado', ''], 'max_chars' => 300],
        ])->assertCreated()->assertJsonPath('expect.not_contains', ['validado']);

        $this->actingAs($this->admin)->postJson('/ai-tests', ['name' => 'x', 'turns' => ['hola'], 'expect' => ['tools_called' => ['herramienta_falsa']]])
            ->assertUnprocessable();

        $this->actingAs($this->admin)->postJson('/ai-tests/examples')->assertOk()->assertJsonCount(5);
        $this->actingAs($this->admin)->postJson('/ai-tests/examples')->assertJsonCount(5);   // no duplica

        $this->actingAs(User::factory()->role('Asesor')->create())->postJson('/ai-tests', ['name' => 'x', 'turns' => ['y']])->assertForbidden();
    }

    public function test_running_a_case_checks_tools_text_and_length(): void
    {
        $case = $this->testCase();
        $this->fakeOpenAi(self::toolCall('buscar_productos', ['consulta' => 'cuy']), self::text('El cuy cuesta S/ 45.'));

        $ok = $this->actingAs($this->admin)->postJson("/ai-tests/{$case->id}/run", ['sections' => $this->sections()])->assertOk()->json();
        $this->assertTrue($ok['passed']);
        $this->assertSame(['buscar_productos'], $ok['tools']);
        $this->assertTrue(AiTurn::sole()->is_simulation);
        $this->assertSame(0, Order::count());

        $this->fakeOpenAi(self::text(str_repeat('Tu pago fue validado. ', 8)));
        $bad = $this->actingAs($this->admin)->postJson("/ai-tests/{$case->id}/run", ['sections' => $this->sections('Otro texto')])->json();
        $this->assertFalse($bad['passed']);
        $this->assertCount(3, $bad['failures']);   // no buscó, dijo «validado», muy larga
    }

    public function test_prompt_publish_is_blocked_until_the_tests_pass(): void
    {
        $case = $this->testCase();
        $sections = $this->sections();

        // Sin probar: se avisa.
        $this->actingAs($this->admin)->post('/ai-prompt/versions', ['sections' => $sections])->assertSessionHasErrors('tests');
        $this->assertSame(0, AiPromptVersion::count());

        // Prueba que falla.
        $this->fakeOpenAi(self::text('Hola'));
        $this->actingAs($this->admin)->postJson("/ai-tests/{$case->id}/run", ['sections' => $sections]);
        $run = $this->actingAs($this->admin)->postJson('/ai-tests/finalize', ['sections' => $sections])->assertOk()->json();
        $this->assertSame(['passed' => 0, 'failed' => 1, 'ok' => false], array_intersect_key($run, array_flip(['passed', 'failed', 'ok'])));
        $this->actingAs($this->admin)->post('/ai-prompt/versions', ['sections' => $sections])->assertSessionHasErrors('tests');

        // Publicar igual, con confirmación.
        $this->actingAs($this->admin)->post('/ai-prompt/versions', ['sections' => $sections, 'confirm_failing' => true])->assertSessionHasNoErrors();
        $this->assertSame($run['id'], AiPromptVersion::sole()->test_run_id);

        // Otro texto que pasa: se publica sin preguntar y queda la marca en la versión.
        $passing = $this->sections('Vendemos cuyes y patos.');
        $this->fakeOpenAi(self::toolCall('buscar_productos', ['consulta' => 'cuy']), self::text('S/ 45 el cuy.'));
        $this->actingAs($this->admin)->postJson("/ai-tests/{$case->id}/run", ['sections' => $passing]);
        $this->actingAs($this->admin)->postJson('/ai-tests/finalize', ['sections' => $passing])->assertJsonPath('ok', true);
        $this->actingAs($this->admin)->post('/ai-prompt/versions', ['sections' => $passing])->assertSessionHasNoErrors();

        $version = AiPromptVersion::latest('id')->first();
        $this->assertTrue($version->testRun->ok());
        $this->assertSame($version->id, AiTestRun::find($version->test_run_id)->prompt_version_id);

        // Editar un caso invalida la prueba.
        $case->update(['turns' => ['cuánto cuesta el pato?']]);
        $this->actingAs($this->admin)->post('/ai-prompt/versions', ['sections' => $passing])->assertSessionHasErrors('tests');

        $this->actingAs($this->admin)->get('/ai-prompt')->assertInertia(fn ($p) => $p->has('testCases', 1)->where('versions.0.tests.passed', 1));
    }

    public function test_publishing_without_test_cases_is_unchanged(): void
    {
        $this->actingAs($this->admin)->post('/ai-prompt/versions', ['sections' => $this->sections()])->assertSessionHasNoErrors();
        $this->assertNull(AiPromptVersion::sole()->test_run_id);
    }
}
