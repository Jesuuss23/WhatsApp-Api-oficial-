<?php

namespace Tests\Feature\Ai;

use App\Jobs\ProcessAiResponseJob;
use App\Models\AiAlert;
use App\Models\AiPromptVersion;
use App\Models\AiSetting;
use App\Models\AiTurn;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\DeliveryZone;
use App\Models\IaResource;
use App\Models\IaSection;
use App\Models\Message;
use App\Models\MessageAttachment;
use App\Models\Order;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\User;
use App\Services\Ai\AiEngine;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class AiEngineTest extends TestCase
{
    use RefreshDatabase;

    private Conversation $conversation;

    private Product $cuy;

    private PaymentMethod $yape;

    protected function setUp(): void
    {
        parent::setUp();
        Event::fake();
        Storage::fake('public');

        config([
            'services.whatsapp.token' => 'token-de-prueba-largo',
            'services.whatsapp.phone_number_id' => '123',
        ]);

        AiSetting::current()->update([
            'provider' => 'openai',
            'api_key' => 'sk-test',
            'debounce_seconds' => 0,
            'max_ai_replies' => 15,
        ]);

        $contact = Contact::create(['whatsapp_id' => '51911111111', 'nombre_whatsapp' => 'Rosa']);
        $this->conversation = Conversation::create(['contact_id' => $contact->id, 'estado' => 'bot']);

        $section = IaSection::create(['name' => 'Cuy', 'slug' => 'cuy']);
        $this->cuy = Product::create(['nombre' => 'Cuy entero', 'unidad' => 'unidad', 'precio' => 45, 'activo' => true]);
        $section->products()->attach($this->cuy->id);

        DeliveryZone::create(['zone_name' => 'Este', 'districts' => ['SJL', 'Ate'], 'cost' => 1.5, 'estimated_time' => 'Hoy', 'is_active' => true]);
        $this->yape = PaymentMethod::create(['type' => 'yape', 'title' => 'Yape', 'account_number' => '902235011', 'qr_image' => 'payment_qr/qr.png', 'is_active' => true]);
    }

    // ------------------------------------------------------------------

    private static function toolCall(string $name, array $args, string $id = 'call_1'): array
    {
        return ['choices' => [['message' => [
            'content' => null,
            'tool_calls' => [['id' => $id, 'type' => 'function', 'function' => ['name' => $name, 'arguments' => json_encode($args)]]],
        ]]], 'usage' => ['prompt_tokens' => 1000, 'completion_tokens' => 50]];
    }

    private static function text(string $text): array
    {
        return ['choices' => [['message' => ['content' => $text]]], 'usage' => ['prompt_tokens' => 1200, 'completion_tokens' => 40]];
    }

    private function fakeAi(array ...$responses): void
    {
        $sequence = Http::sequence();
        foreach ($responses as $r) {
            $sequence->push($r);
        }

        Http::fake([
            'api.openai.com/*' => $sequence,
            'graph.facebook.com/*' => fn () => Http::response(['messages' => [['id' => 'wamid.'.uniqid('', true)]]]),
        ]);
    }

    private function incoming(string $text, string $type = 'text'): Message
    {
        return Message::create([
            'conversation_id' => $this->conversation->id,
            'contact_id' => $this->conversation->contact_id,
            'direccion' => 'incoming',
            'tipo' => $type,
            'estado' => 'read',
            'texto_cuerpo' => $text,
        ]);
    }

    private function runJob(Message $message): void
    {
        app()->call([new ProcessAiResponseJob($this->conversation->id, $message->id), 'handle']);
    }

    private function openAiRequests(): array
    {
        return Http::recorded(fn (Request $r) => str_contains($r->url(), 'api.openai.com'))->map(fn ($pair) => $pair[0])->all();
    }

    private function orderArgs(array $overrides = []): array
    {
        return array_merge([
            'nombre' => 'Rosa Pérez',
            'direccion' => 'Av. El Bosque 1182',
            'distrito' => 'sjl',
            'referencia' => 'Casa morada',
            'payment_method_id' => $this->yape->id,
            'items' => [['product_id' => $this->cuy->id, 'cantidad' => 2]],
            'resumen' => 'Quiere 2 cuyes',
        ], $overrides);
    }

    // ------------------------------------------------------------------

    public function test_order_total_comes_from_catalog_and_zone_not_from_the_model(): void
    {
        $this->fakeAi(
            self::toolCall('registrar_pedido', $this->orderArgs() + ['total' => 10, 'subtotal' => 5]),
            self::text('Listo, tu total es S/ 10.00'),
        );

        $this->runJob($this->incoming('Quiero 2 cuyes a SJL, pago con Yape'));

        $order = Order::sole();
        $this->assertSame(90.0, $order->subtotal);
        $this->assertSame(1.5, $order->delivery_cost);
        $this->assertSame(91.5, $order->total);
        $this->assertSame('pendiente_pago', $order->status);
        $this->assertSame('ia', $order->seller_type);
        $this->assertEquals(45, $order->items[0]['precio_unitario']);
        $this->assertSame('51911111111', $order->phone);

        // El resultado de la herramienta que vio la IA trae el total real.
        $second = $this->openAiRequests()[1];
        $this->assertStringContainsString('91.5', json_encode($second->data()['messages']));
    }

    public function test_invalid_product_or_district_is_rejected_by_the_server(): void
    {
        $this->fakeAi(
            self::toolCall('registrar_pedido', $this->orderArgs(['distrito' => 'Miraflores'])),
            self::toolCall('registrar_pedido', $this->orderArgs(['items' => [['product_id' => 999, 'cantidad' => 1]]]), 'call_2'),
            self::text('¿Me confirmas tu distrito?'),
        );

        $this->runJob($this->incoming('Quiero cuy a Miraflores'));

        $this->assertDatabaseCount('orders', 0);
        $turn = AiTurn::sole();
        $this->assertArrayHasKey('error', $turn->tool_calls[0]['result']);
        $this->assertArrayHasKey('error', $turn->tool_calls[1]['result']);
    }

    public function test_cash_order_goes_to_review_with_an_alert(): void
    {
        $cash = PaymentMethod::create(['type' => 'efectivo', 'title' => 'Contra entrega', 'is_active' => true]);
        $this->fakeAi(
            self::toolCall('registrar_pedido', $this->orderArgs(['payment_method_id' => $cash->id])),
            self::text('¡Pedido registrado! Pagas S/ 91.50 al recibir.'),
        );

        $this->runJob($this->incoming('Pago en efectivo'));

        $this->assertSame('pago_revision', Order::sole()->status);
        $this->assertSame(1, AiAlert::where('type', 'pago_revision')->count());
    }

    public function test_three_quick_messages_get_a_single_reply(): void
    {
        $this->fakeAi(self::text('¡Hola Rosa! El cuy entero cuesta S/ 45.'));

        $m1 = $this->incoming('hola');
        $m2 = $this->incoming('quiero cuy');
        $m3 = $this->incoming('precio?');

        $this->runJob($m1);
        $this->runJob($m2);
        $this->runJob($m3);

        $this->assertCount(1, $this->openAiRequests());
        $this->assertSame(1, Message::where('origin', 'ai')->count());

        $sent = json_encode($this->openAiRequests()[0]->data()['messages'], JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString('hola', $sent);
        $this->assertStringContainsString('quiero cuy', $sent);
        $this->assertStringContainsString('precio?', $sent);
    }

    public function test_ai_reply_goes_through_the_outgoing_queue(): void
    {
        $this->fakeAi(self::text('¡Hola!'));

        $this->runJob($this->incoming('hola'));

        $reply = Message::where('origin', 'ai')->sole();
        $this->assertSame('¡Hola!', $reply->texto_cuerpo);
        $this->assertSame('¡Hola!', $reply->outbound_payload['text']);
        $this->assertSame('sent', $reply->estado, (string) $reply->error_message);
        $this->assertNotNull($reply->meta_message_id);
    }

    public function test_catalog_is_sent_after_the_text(): void
    {
        $resource = IaResource::create(['name' => 'Catálogo Cuy', 'type' => 'pdf', 'path' => 'ia/cuy.pdf', 'is_active' => true]);
        IaSection::first()->resources()->attach($resource->id, ['order' => 0, 'is_active' => true]);
        Storage::disk('public')->put('ia/cuy.pdf', '%PDF-1.4');

        $this->fakeAi(
            self::toolCall('enviar_catalogo', ['seccion' => 'cuy']),
            self::text('Aquí tienes nuestro catálogo 👇'),
        );

        $this->runJob($this->incoming('mándame el catálogo de cuy'));

        $sent = Message::where('direccion', 'outgoing')->orderBy('id')->get();
        $this->assertSame(['text', 'document'], $sent->pluck('tipo')->all());
        $this->assertSame('ia/cuy.pdf', $sent[1]->attachments->first()->ruta_archivo);
    }

    public function test_payment_proof_requires_an_image(): void
    {
        Order::create($this->orderRow());

        $this->fakeAi(
            self::toolCall('registrar_comprobante', []),
            self::text('Envíame la foto del comprobante, por favor.'),
        );

        $this->runJob($this->incoming('ya pagué'));

        $this->assertSame('pendiente_pago', Order::sole()->status);
        $this->assertArrayHasKey('error', AiTurn::sole()->tool_calls[0]['result']);
        $this->assertSame('bot', $this->conversation->fresh()->estado);
    }

    public function test_payment_proof_image_moves_order_to_review_and_hands_off(): void
    {
        Order::create($this->orderRow());
        Storage::disk('public')->put('whatsapp/images/pago.jpg', 'fake');

        $image = $this->incoming('', 'image');
        MessageAttachment::create(['message_id' => $image->id, 'ruta_archivo' => 'whatsapp/images/pago.jpg', 'mime_type' => 'image/jpeg']);

        $this->fakeAi(
            self::toolCall('registrar_comprobante', ['notas' => 'S/ 91.50']),
            self::text('¡Gracias! Un asesor validará tu pago.'),
        );

        $this->runJob($image);

        $order = Order::sole();
        $this->assertSame('pago_revision', $order->status);
        $this->assertSame('whatsapp/images/pago.jpg', $order->payment_proof_photo);
        $this->assertSame('humano', $this->conversation->fresh()->estado);
        $this->assertSame(1, AiAlert::where('type', 'pago_revision')->where('order_id', $order->id)->count());
    }

    public function test_handoff_keyword_skips_the_model(): void
    {
        $this->fakeAi(self::text('no debería llamarse'));

        $this->runJob($this->incoming('Quiero hablar con un ASESOR por favor'));

        $this->assertCount(0, $this->openAiRequests());
        $this->assertSame('humano', $this->conversation->fresh()->estado);
        $this->assertSame(1, AiAlert::where('type', 'derivacion_humana')->count());
        $this->assertSame(1, Message::where('origin', 'system')->count());
    }

    public function test_reply_limit_counts_only_ai_messages(): void
    {
        AiSetting::current()->update(['max_ai_replies' => 2]);
        $this->fakeAi(self::text('respuesta'));

        // Muchos mensajes del asesor no cuentan para el límite.
        foreach (range(1, 5) as $i) {
            Message::create(['conversation_id' => $this->conversation->id, 'contact_id' => $this->conversation->contact_id, 'direccion' => 'outgoing', 'origin' => 'agent', 'tipo' => 'text', 'estado' => 'sent', 'texto_cuerpo' => "asesor {$i}"]);
        }
        Message::create(['conversation_id' => $this->conversation->id, 'contact_id' => $this->conversation->contact_id, 'direccion' => 'outgoing', 'origin' => 'ai', 'tipo' => 'text', 'estado' => 'sent', 'texto_cuerpo' => 'ia 1']);

        $this->runJob($this->incoming('otra pregunta'));
        $this->assertSame('bot', $this->conversation->fresh()->estado);
        $this->assertSame(2, Message::where('origin', 'ai')->count());

        $this->runJob($this->incoming('y otra más'));
        $this->assertSame('humano', $this->conversation->fresh()->estado);
        $this->assertSame(1, AiAlert::where('type', 'limite_intercambios')->count());
    }

    public function test_provider_error_hands_off_with_a_notice(): void
    {
        Http::fake([
            'api.openai.com/*' => Http::response(['error' => ['message' => 'Invalid key']], 401),
            'graph.facebook.com/*' => fn () => Http::response(['messages' => [['id' => 'wamid.'.uniqid('', true)]]]),
        ]);

        $this->runJob($this->incoming('hola'));

        $this->assertSame('humano', $this->conversation->fresh()->estado);
        $this->assertSame(1, AiAlert::where('type', 'error_ia')->count());
        $this->assertSame(AiSetting::DEFAULT_SYSTEM_MESSAGES['fallback'], Message::where('origin', 'system')->sole()->texto_cuerpo);
        $this->assertSame('error', AiTurn::sole()->status);
    }

    public function test_conversation_handled_by_a_human_is_ignored(): void
    {
        $this->conversation->update(['estado' => 'humano']);
        $this->fakeAi(self::text('x'));

        $this->runJob($this->incoming('hola'));

        $this->assertCount(0, $this->openAiRequests());
    }

    public function test_turn_is_logged_with_tokens_and_cost(): void
    {
        AiSetting::current()->update(['price_input_per_million' => 0.15, 'price_output_per_million' => 0.60]);
        $this->fakeAi(self::text('hola'));

        $this->runJob($this->incoming('hola'));

        $turn = AiTurn::sole();
        $this->assertSame(1200, $turn->input_tokens);
        $this->assertSame(40, $turn->output_tokens);
        $this->assertEqualsWithDelta(0.000204, $turn->cost, 0.0000001);
        $this->assertSame($this->conversation->id, $turn->conversation_id);
    }

    public function test_anthropic_driver_runs_tools(): void
    {
        AiSetting::current()->update(['provider' => 'anthropic', 'api_key' => 'sk-ant-test', 'model' => null]);

        Http::fake([
            'api.anthropic.com/*' => Http::sequence()
                ->push(['content' => [['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'buscar_productos', 'input' => ['consulta' => 'cuy']]], 'usage' => ['input_tokens' => 900, 'output_tokens' => 30]])
                ->push(['content' => [['type' => 'text', 'text' => 'El cuy entero cuesta S/ 45.']], 'usage' => ['input_tokens' => 1000, 'output_tokens' => 20]]),
            'graph.facebook.com/*' => fn () => Http::response(['messages' => [['id' => 'wamid.'.uniqid('', true)]]]),
        ]);

        $this->runJob($this->incoming('precio del cuy'));

        $this->assertSame('El cuy entero cuesta S/ 45.', Message::where('origin', 'ai')->sole()->texto_cuerpo);

        $requests = Http::recorded(fn (Request $r) => str_contains($r->url(), 'anthropic'))->map(fn ($p) => $p[0])->values();
        $this->assertSame('sk-ant-test', $requests[0]->header('x-api-key')[0]);
        $this->assertSame(AiSetting::DEFAULT_MODELS['anthropic'], $requests[0]->data()['model']);
        $last = collect($requests[1]->data()['messages'])->last();
        $this->assertSame('tool_result', $last['content'][0]['type']);
        $this->assertStringContainsString('Cuy entero', $last['content'][0]['content']);
    }

    public function test_gemini_driver_runs_tools_and_returns_the_signed_parts(): void
    {
        AiSetting::current()->update(['provider' => 'gemini', 'api_key' => 'AIza-test', 'model' => null]);

        $call = ['functionCall' => ['name' => 'buscar_productos', 'args' => ['consulta' => 'cuy']], 'thoughtSignature' => 'firma-123'];
        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::sequence()
                ->push(['candidates' => [['content' => ['role' => 'model', 'parts' => [$call]], 'finishReason' => 'STOP']],
                    'usageMetadata' => ['promptTokenCount' => 900, 'candidatesTokenCount' => 12, 'thoughtsTokenCount' => 40]])
                ->push(['candidates' => [['content' => ['role' => 'model', 'parts' => [['text' => 'El cuy entero cuesta S/ 45.']]], 'finishReason' => 'STOP']],
                    'usageMetadata' => ['promptTokenCount' => 1000, 'cachedContentTokenCount' => 600, 'candidatesTokenCount' => 20]]),
            'graph.facebook.com/*' => fn () => Http::response(['messages' => [['id' => 'wamid.'.uniqid('', true)]]]),
        ]);

        $this->runJob($this->incoming('precio del cuy'));

        $this->assertSame('El cuy entero cuesta S/ 45.', Message::where('origin', 'ai')->sole()->texto_cuerpo);

        $requests = Http::recorded(fn (Request $r) => str_contains($r->url(), 'googleapis'))->map(fn ($p) => $p[0])->values();
        $this->assertSame('AIza-test', $requests[0]->header('x-goog-api-key')[0]);
        $this->assertStringEndsWith('/models/'.AiSetting::DEFAULT_MODELS['gemini'].':generateContent', $requests[0]->url());

        $first = $requests[0]->data();
        $this->assertStringContainsString('Reglas del sistema', $first['systemInstruction']['parts'][0]['text']);
        $this->assertSame('user', $first['contents'][0]['role']);
        $this->assertArrayNotHasKey('temperature', $first['generationConfig']);
        $this->assertGreaterThanOrEqual(4096, $first['generationConfig']['maxOutputTokens']);
        foreach ($first['tools'][0]['functionDeclarations'] as $declaration) {
            $this->assertNotEmpty($declaration['name']);
            if (isset($declaration['parameters'])) {
                $this->assertNotEmpty($declaration['parameters']['properties']);
                $this->assertArrayNotHasKey('additionalProperties', $declaration['parameters']);
            }
        }

        // La llamada vuelve con su firma y el resultado va como functionResponse en un turno de usuario.
        $contents = $requests[1]->data()['contents'];
        $model = $contents[count($contents) - 2];
        $result = $contents[count($contents) - 1];
        $this->assertSame('model', $model['role']);
        $this->assertSame('firma-123', $model['parts'][0]['thoughtSignature']);
        $this->assertSame('user', $result['role']);
        $this->assertSame('buscar_productos', $result['parts'][0]['functionResponse']['name']);
        $this->assertStringContainsString('Cuy entero', json_encode($result['parts'][0]['functionResponse']['response'], JSON_UNESCAPED_UNICODE));

        // Lo cacheado se descuenta de la entrada y el razonamiento cuenta como salida.
        $turn = AiTurn::latest('id')->first();
        $this->assertSame(900 + 400, $turn->input_tokens);
        $this->assertSame(12 + 40 + 20, $turn->output_tokens);
    }

    public function test_gemini_can_be_chosen_in_the_panel_and_falls_back_to_the_env_key(): void
    {
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin)->put('/ai-settings/engine', [
            'provider' => 'gemini', 'model' => 'gemini-3.1-flash-lite', 'api_key' => '',
            'temperature' => 0.3, 'max_output_tokens' => 600, 'history_messages' => 20, 'debounce_seconds' => 8,
            'max_ai_replies' => 10, 'price_input_per_million' => 0, 'price_output_per_million' => 0,
        ])->assertRedirect()->assertSessionHasNoErrors();

        $settings = AiSetting::current();
        $this->assertSame('gemini', $settings->provider);
        $this->assertSame(0.25, $settings->prices()['input']);

        $settings->api_key = null;
        config(['services.gemini.api_key' => 'AIza-env']);
        $this->assertSame('AIza-env', $settings->resolvedApiKey());
    }

    public function test_claude_requests_use_prompt_caching_and_no_sampling_params(): void
    {
        AiSetting::current()->update(['provider' => 'anthropic', 'api_key' => 'sk-ant-test', 'model' => null, 'ai_effort' => 'low']);

        $thinking = ['type' => 'thinking', 'thinking' => '', 'signature' => 'sig-abc'];
        Http::fake([
            'api.anthropic.com/*' => Http::sequence()
                ->push(['content' => [$thinking, ['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'metodos_pago', 'input' => []]], 'stop_reason' => 'tool_use',
                    'usage' => ['input_tokens' => 50, 'output_tokens' => 30, 'cache_creation_input_tokens' => 3000, 'cache_read_input_tokens' => 0]])
                ->push(['content' => [['type' => 'text', 'text' => 'Aceptamos Yape.']], 'stop_reason' => 'end_turn',
                    'usage' => ['input_tokens' => 80, 'output_tokens' => 20, 'cache_creation_input_tokens' => 120, 'cache_read_input_tokens' => 3000]]),
            'graph.facebook.com/*' => fn () => Http::response(['messages' => [['id' => 'wamid.'.uniqid('', true)]]]),
        ]);

        $this->runJob($this->incoming('cómo pago'));

        $requests = Http::recorded(fn (Request $r) => str_contains($r->url(), 'anthropic'))->map(fn ($p) => $p[0])->values();
        $first = $requests[0]->data();
        $second = $requests[1]->data();

        // Sin temperatura en la familia 5; esfuerzo bajo y respaldo automático.
        $this->assertArrayNotHasKey('temperature', $first);
        $this->assertSame(['effort' => 'low'], $first['output_config']);
        $this->assertSame('default', $first['fallbacks']);
        $this->assertSame('server-side-fallback-2026-07-01', $requests[0]->header('anthropic-beta')[0]);

        // Parte estable con marca de caché, cliente después, caché automática del historial.
        $this->assertSame(['type' => 'ephemeral'], $first['system'][0]['cache_control']);
        $this->assertStringContainsString('Reglas del sistema', $first['system'][0]['text']);
        $this->assertStringNotContainsString('Fecha y hora', $first['system'][0]['text']);
        $this->assertArrayNotHasKey('cache_control', $first['system'][1]);
        $this->assertStringContainsString('Este cliente', $first['system'][1]['text']);
        $this->assertSame(['type' => 'ephemeral'], $first['cache_control']);
        $this->assertStringContainsString('Fecha y hora actual', collect($first['messages'])->last()['content'][0]['text']);

        // Misma cabecera en las dos vueltas y el razonamiento firmado vuelve sin cambios.
        $this->assertSame($first['system'], $second['system']);
        $this->assertSame($first['tools'], $second['tools']);
        $assistant = $second['messages'][count($second['messages']) - 2];
        $this->assertSame('assistant', $assistant['role']);
        $this->assertSame($thinking, $assistant['content'][0]);
        $this->assertStringContainsString('"input":{}', json_encode($second['messages']));

        $turn = AiTurn::sole();
        $this->assertSame(3000, $turn->cache_read_tokens);
        $this->assertSame(3120, $turn->cache_write_tokens);
        // Sonnet 5.5: 130 entrada x 2 + 50 salida x 10 + 3000 leídos x 0.10 + 3120 escritos x 2.5 (por millón)
        $this->assertEqualsWithDelta((130 * 2 + 50 * 10 + 3000 * 0.10 + 3120 * 2.5) / 1_000_000, $turn->cost, 0.0000001);
    }

    public function test_last_round_keeps_the_tools_but_forces_a_text_reply(): void
    {
        AiSetting::current()->update(['provider' => 'anthropic', 'api_key' => 'sk-ant-test', 'model' => null]);
        $loop = ['content' => [['type' => 'tool_use', 'id' => 'toolu_x', 'name' => 'metodos_pago', 'input' => []]], 'stop_reason' => 'tool_use', 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]];
        $sequence = Http::sequence();
        for ($i = 1; $i < AiEngine::MAX_ROUNDS; $i++) {
            $sequence->push($loop);
        }
        $sequence->push(['content' => [['type' => 'text', 'text' => 'Listo.']], 'stop_reason' => 'end_turn', 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]]);
        Http::fake(['api.anthropic.com/*' => $sequence, 'graph.facebook.com/*' => fn () => Http::response(['messages' => [['id' => 'wamid.'.uniqid('', true)]]])]);

        $this->runJob($this->incoming('hola'));

        $requests = Http::recorded(fn (Request $r) => str_contains($r->url(), 'anthropic'))->map(fn ($p) => $p[0]->data())->values();
        $this->assertCount(AiEngine::MAX_ROUNDS, $requests);
        $this->assertArrayNotHasKey('tool_choice', $requests[0]);
        $this->assertSame(['type' => 'none'], $requests->last()['tool_choice']);
        $this->assertSame($requests[0]['tools'], $requests->last()['tools']);
    }

    public function test_claude_refusal_hands_off_to_an_agent(): void
    {
        AiSetting::current()->update(['provider' => 'anthropic', 'api_key' => 'sk-ant-test', 'model' => 'claude-haiku-5-5']);
        Http::fake([
            'api.anthropic.com/*' => Http::response(['content' => [], 'stop_reason' => 'refusal', 'usage' => ['input_tokens' => 10, 'output_tokens' => 0]]),
            'graph.facebook.com/*' => fn () => Http::response(['messages' => [['id' => 'wamid.'.uniqid('', true)]]]),
        ]);

        $this->runJob($this->incoming('hola'));

        $request = Http::recorded(fn (Request $r) => str_contains($r->url(), 'anthropic'))->first()[0];
        $this->assertArrayNotHasKey('fallbacks', $request->data());   // Haiku no tiene respaldo en el servidor
        $this->assertSame('humano', $this->conversation->fresh()->estado);
        $this->assertSame('error_ia', AiAlert::sole()->reason);
    }

    // ------------------------------------------------------------------
    // Prompt versionado y simulador
    // ------------------------------------------------------------------

    public function test_prompt_change_applies_to_next_message_and_is_versioned(): void
    {
        $admin = User::factory()->admin()->create();
        $sections = AiPromptVersion::defaults();
        $sections['business'] = 'Somos Donguando, cuyes al horno desde 1990.';

        $this->actingAs($admin)->post('/ai-prompt/versions', ['sections' => $sections, 'note' => 'Primera'])->assertRedirect();

        $version = AiPromptVersion::sole();
        $this->assertSame(1, $version->version);
        $this->assertSame($version->id, AiSetting::current()->active_prompt_version_id);

        $this->fakeAi(self::text('hola'));
        $this->runJob($this->incoming('hola'));

        $system = $this->openAiRequests()[0]->data()['messages'][0]['content'];
        $this->assertStringContainsString('cuyes al horno desde 1990', $system);
        $this->assertSame($version->id, AiTurn::sole()->prompt_version_id);
    }

    public function test_previous_prompt_version_can_be_restored(): void
    {
        $admin = User::factory()->admin()->create();
        $v1 = AiPromptVersion::createNext(['business' => 'Versión uno'], null, $admin->id);
        $v2 = AiPromptVersion::createNext(['business' => 'Versión dos'], null, $admin->id);
        AiSetting::current()->update(['active_prompt_version_id' => $v2->id]);

        $this->actingAs($admin)->post("/ai-prompt/versions/{$v1->id}/activate")->assertRedirect();

        $this->assertSame($v1->id, AiSetting::current()->active_prompt_version_id);
        $this->assertDatabaseCount('ai_prompt_versions', 2);
    }

    public function test_simulator_never_touches_whatsapp_or_creates_orders(): void
    {
        $admin = User::factory()->admin()->create();
        $this->fakeAi(
            self::toolCall('registrar_pedido', $this->orderArgs()),
            self::text('Tu total es S/ 91.50. Te envío el QR.'),
        );

        $response = $this->actingAs($admin)->postJson('/ai-prompt/simulate', [
            'messages' => [
                ['role' => 'user', 'content' => 'Hola, quiero 2 cuyes'],
                ['role' => 'assistant', 'content' => '¿A qué distrito?'],
                ['role' => 'user', 'content' => 'SJL, pago con Yape. Rosa Pérez, Av. El Bosque 1182'],
            ],
        ])->assertOk();

        $response->assertJsonPath('reply', 'Tu total es S/ 91.50. Te envío el QR.');
        $this->assertStringContainsString('simulado', $response->json('events.0'));
        $this->assertSame(91.5, $response->json('tools.0.result.total'));

        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('messages', 0);
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'graph.facebook.com'));
        $this->assertTrue(AiTurn::sole()->is_simulation);
    }

    public function test_simulator_can_test_an_unsaved_draft(): void
    {
        $admin = User::factory()->admin()->create();
        $this->fakeAi(self::text('ok'));

        $this->actingAs($admin)->postJson('/ai-prompt/simulate', [
            'messages' => [['role' => 'user', 'content' => 'hola']],
            'sections' => ['business' => 'Borrador secreto 123'],
        ])->assertOk();

        $this->assertStringContainsString('Borrador secreto 123', $this->openAiRequests()[0]->data()['messages'][0]['content']);
        $this->assertDatabaseCount('ai_prompt_versions', 0);
    }

    public function test_only_ai_managers_can_edit_prompt_or_simulate(): void
    {
        $agent = User::factory()->role('Asesor')->create();

        $this->actingAs($agent)->get('/ai-prompt')->assertForbidden();
        $this->actingAs($agent)->postJson('/ai-prompt/simulate', ['messages' => [['role' => 'user', 'content' => 'x']]])->assertForbidden();
    }

    // ------------------------------------------------------------------
    // Configuración del motor
    // ------------------------------------------------------------------

    public function test_engine_key_is_encrypted_hidden_and_kept_when_blank(): void
    {
        $admin = User::factory()->admin()->create();
        $payload = [
            'provider' => 'anthropic', 'model' => 'claude-haiku-5-5', 'api_key' => 'sk-ant-secreta-123',
            'temperature' => 0.3, 'max_output_tokens' => 600, 'history_messages' => 20, 'debounce_seconds' => 8,
            'max_ai_replies' => 10, 'price_input_per_million' => 1, 'price_output_per_million' => 5,
            'system_messages' => ['handoff' => 'Ya te atiende una persona'],
        ];

        $this->actingAs($admin)->put('/ai-settings/engine', $payload)->assertRedirect();

        $raw = \DB::table('ai_settings')->first();
        $this->assertStringNotContainsString('sk-ant-secreta', $raw->api_key);
        $this->assertSame('sk-ant-secreta-123', AiSetting::current()->api_key);

        $this->actingAs($admin)->put('/ai-settings/engine', ['api_key' => ''] + $payload)->assertRedirect();
        $this->assertSame('sk-ant-secreta-123', AiSetting::current()->api_key);
        $this->assertSame('Ya te atiende una persona', AiSetting::current()->systemMessage('handoff'));

        $page = $this->actingAs($admin)->get('/ai-settings');
        $page->assertOk();
        $this->assertStringNotContainsString('sk-ant-secreta', $page->getContent());
        $this->assertStringNotContainsString('sk-ant-secreta', json_encode(\App\Models\AuditLog::all()));
    }

    public function test_ai_pages_render(): void
    {
        $admin = User::factory()->admin()->create();
        $this->fakeAi(self::text('hola'));
        $this->runJob($this->incoming('hola'));

        $this->actingAs($admin)->get('/ai-prompt')->assertOk()
            ->assertInertia(fn ($page) => $page->component('AiSettings/Prompt')->has('sections.sales_flow'));
        $this->actingAs($admin)->get('/ai-turns?filter=live')->assertOk()
            ->assertInertia(fn ($page) => $page->component('AiSettings/Turns')->has('turns.data', 1));
        $this->actingAs($admin)->get('/ai-settings')->assertOk()
            ->assertInertia(fn ($page) => $page->component('AiSettings/Index')->where('settings.has_api_key', true)->missing('settings.api_key'));
    }

    public function test_fresh_settings_have_the_ai_enabled_by_default(): void
    {
        AiSetting::query()->delete();

        $settings = AiSetting::current();
        $this->assertTrue($settings->is_global_active);
        $this->assertSame('anthropic', $settings->provider);
        $this->assertSame('claude-sonnet-5-5', $settings->resolvedModel());
        $this->assertSame(8, $settings->debounce_seconds);
    }

    public function test_n8n_is_gone(): void
    {
        $this->assertNull(config('services.ai'));
        $this->assertStringNotContainsString('n8n', file_get_contents(base_path('.env.example')));
    }

    private function orderRow(): array
    {
        return [
            'conversation_id' => $this->conversation->id,
            'contact_id' => $this->conversation->contact_id,
            'seller_type' => 'ia',
            'client_name' => 'Rosa',
            'phone' => '51911111111',
            'address' => 'Av. 1',
            'district' => 'SJL',
            'order_details' => '2 x Cuy',
            'subtotal' => 90,
            'delivery_cost' => 1.5,
            'total' => 91.5,
            'payment_method_id' => $this->yape->id,
            'status' => 'pendiente_pago',
        ];
    }
}
