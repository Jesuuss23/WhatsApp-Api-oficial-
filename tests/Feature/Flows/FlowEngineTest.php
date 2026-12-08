<?php

namespace Tests\Feature\Flows;

use App\Jobs\ProcessAiResponseJob;
use App\Models\Automation;
use App\Models\AutomationConversationProgress;
use App\Models\AutomationStep;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Flow;
use App\Models\FlowRun;
use App\Models\Message;
use App\Models\Order;
use App\Models\Tag;
use App\Services\Flows\FlowEngine;
use App\Services\Flows\FlowService;
use App\Services\Flows\FlowTriggers;
use App\Services\Flows\FlowValidator;
use App\Services\Flows\NodeExecutor;
use App\Services\WebhookService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class FlowEngineTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.whatsapp.token' => 'token-de-prueba-largo',
            'services.whatsapp.phone_number_id' => '123',
        ]);

        Http::fake([
            'graph.facebook.com/*' => fn () => Http::response(['messages' => [['id' => 'wamid.'.uniqid('', true)]]]),
        ]);
    }

    // ------------------------------------------------------------------
    // Ayudantes
    // ------------------------------------------------------------------

    private function conversation(string $phone = '51911111111', string $name = 'Rosa', string $estado = 'bot'): Conversation
    {
        $contact = Contact::create(['whatsapp_id' => $phone, 'nombre_whatsapp' => $name]);

        return Conversation::create(['contact_id' => $contact->id, 'estado' => $estado]);
    }

    private function incoming(Conversation $conversation, string $text, array $extra = []): Message
    {
        return Message::create([
            'conversation_id' => $conversation->id,
            'contact_id' => $conversation->contact_id,
            'meta_message_id' => 'wamid.in'.uniqid('', true),
            'direccion' => 'incoming',
            'tipo' => 'text',
            'estado' => 'delivered',
            'texto_cuerpo' => $text,
        ] + $extra);
    }

    /** Crea y publica un flujo a partir de nodos y conexiones "origen:salida>destino". */
    private function flow(array $trigger, array $nodes, array $links, array $attrs = []): Flow
    {
        $graphNodes = [['id' => 'trigger', 'type' => 'trigger', 'position' => ['x' => 0, 'y' => 0], 'data' => $trigger]];
        foreach ($nodes as $id => [$type, $data]) {
            $graphNodes[] = ['id' => $id, 'type' => $type, 'position' => ['x' => 0, 'y' => 0], 'data' => $data];
        }

        $edges = [];
        foreach ($links as $link) {
            [$from, $to] = explode('>', $link);
            [$source, $handle] = array_pad(explode(':', $from), 2, 'next');
            $edges[] = ['id' => "{$source}-{$handle}-{$to}", 'source' => $source, 'target' => $to, 'sourceHandle' => $handle];
        }

        $flow = Flow::create(['name' => 'Flujo de prueba', 'draft_graph' => ['nodes' => $graphNodes, 'edges' => $edges]] + $attrs);
        app(FlowService::class)->publish($flow);

        return $flow->fresh();
    }

    private function texts(Conversation $conversation): array
    {
        return Message::where('conversation_id', $conversation->id)->where('direccion', 'outgoing')
            ->orderBy('id')->pluck('texto_cuerpo')->all();
    }

    // ------------------------------------------------------------------
    // Criterio de aceptación del plan
    // ------------------------------------------------------------------

    public function test_keyword_with_tag_condition_and_follow_up_template(): void
    {
        $mayorista = Tag::create(['nombre' => 'Mayorista', 'color_hex' => '#000000']);

        $flow = $this->flow(
            ['event' => 'keyword', 'keywords' => ['precio'], 'match' => 'contains'],
            [
                'cond' => ['condition', ['match' => 'all', 'rules' => [['field' => 'etiqueta', 'operator' => 'has_tag', 'value' => $mayorista->id]]]],
                'mayor' => ['send_text', ['text' => 'Catálogo mayorista para {{nombre}}']],
                'normal' => ['send_text', ['text' => 'Catálogo normal para {{nombre}}']],
                'espera' => ['wait', ['mode' => 'reply', 'amount' => 24, 'unit' => 'hours']],
                'plantilla' => ['send_template', ['name' => 'seguimiento', 'language' => 'es']],
            ],
            ['trigger>cond', 'cond:yes>mayor', 'cond:no>normal', 'mayor>espera', 'normal>espera', 'espera:timeout>plantilla'],
        );

        $mayor = $this->conversation('51900000001', 'Ana');
        $mayor->contact->tags()->attach($mayorista->id);
        $normal = $this->conversation('51900000002', 'Luis');

        $this->assertTrue(app(FlowTriggers::class)->incomingMessage($this->incoming($mayor, '¿Cuál es el PRECIO?')));
        app(FlowTriggers::class)->incomingMessage($this->incoming($normal, 'precio por favor'));
        // "precioso" no es la palabra clave.
        $otra = $this->conversation('51900000003', 'Eva');
        $this->assertFalse(app(FlowTriggers::class)->incomingMessage($this->incoming($otra, 'qué precioso')));

        $this->assertSame(['Catálogo mayorista para Ana'], $this->texts($mayor));
        $this->assertSame(['Catálogo normal para Luis'], $this->texts($normal));
        $this->assertSame([], $this->texts($otra));

        $run = FlowRun::where('conversation_id', $normal->id)->first();
        $this->assertSame('waiting', $run->status);
        $this->assertSame('reply', $run->waiting_for);

        // Ana responde: el flujo termina sin seguimiento. Luis no responde en 24 h.
        app(FlowTriggers::class)->incomingMessage($this->incoming($mayor, 'gracias'));
        $this->travel(25)->hours();
        app(FlowTriggers::class)->tick();

        $this->assertSame(['Catálogo mayorista para Ana'], $this->texts($mayor));
        $this->assertSame('completed', FlowRun::where('conversation_id', $mayor->id)->first()->status);

        $this->assertSame(['Catálogo normal para Luis', 'Plantilla: seguimiento'], $this->texts($normal));
        $template = Message::where('conversation_id', $normal->id)->where('tipo', 'template')->first();
        $this->assertSame('seguimiento', $template->outbound_payload['template']['name']);
        $this->assertSame('sent', $template->fresh()->estado);
        Http::assertSent(fn ($r) => ($r['type'] ?? null) === 'template' && $r['template']['name'] === 'seguimiento');

        // El historial muestra la ruta exacta.
        $this->assertSame(
            ['trigger', 'cond', 'normal', 'espera', 'espera', 'plantilla'],
            $run->fresh()->steps->pluck('node_id')->all()
        );
        $this->assertSame('completed', $run->fresh()->status);
        $this->assertSame($flow->id, $run->flow_id);
    }

    public function test_buttons_route_by_choice(): void
    {
        $this->flow(
            ['event' => 'message_received'],
            [
                'menu' => ['send_buttons', ['text' => '¿Qué necesitas?', 'buttons' => [['id' => 'b1', 'title' => 'Ver carta'], ['id' => 'b2', 'title' => 'Hablar con asesor']], 'timeout_hours' => 2]],
                'carta' => ['send_text', ['text' => 'Aquí la carta']],
                'asesor' => ['assign_agent', ['mode' => 'round_robin', 'roles' => ['Asesor']]],
                'otro' => ['send_text', ['text' => 'Elige una opción, por favor']],
            ],
            ['trigger>menu', 'menu:b1>carta', 'menu:b2>asesor', 'menu:other>otro'],
            ['reentry' => 'cooldown', 'cooldown_minutes' => 60],
        );

        $conversation = $this->conversation();
        app(FlowTriggers::class)->incomingMessage($this->incoming($conversation, 'hola'));

        $sent = Message::where('conversation_id', $conversation->id)->where('tipo', 'interactive')->first();
        $buttonId = $sent->outbound_payload['interactive']['action']['buttons'][0]['reply']['id'];
        Http::assertSent(fn ($r) => ($r['type'] ?? null) === 'interactive' && $r['interactive']['action']['buttons'][1]['reply']['title'] === 'Hablar con asesor');

        app(FlowTriggers::class)->incomingMessage($this->incoming($conversation, 'Ver carta', ['interactive_reply_id' => $buttonId]));

        $this->assertSame('Aquí la carta', $this->texts($conversation)[1]);
        // Un segundo mensaje no reinicia el flujo por el tiempo de espera entre entradas.
        $this->assertFalse(app(FlowTriggers::class)->incomingMessage($this->incoming($conversation, 'hola otra vez')));
        $this->assertSame(1, FlowRun::count());
    }

    public function test_typed_button_text_also_counts(): void
    {
        $this->flow(
            ['event' => 'keyword', 'keywords' => ['menu']],
            [
                'menu' => ['send_list', ['text' => 'Elige', 'button' => 'Opciones', 'rows' => [['id' => 'r1', 'title' => 'Pollo'], ['id' => 'r2', 'title' => 'Cuy']]]],
                'cuy' => ['send_text', ['text' => 'Elegiste cuy']],
            ],
            ['trigger>menu', 'menu:r2>cuy'],
        );

        $conversation = $this->conversation();
        app(FlowTriggers::class)->incomingMessage($this->incoming($conversation, 'menu'));
        app(FlowTriggers::class)->incomingMessage($this->incoming($conversation, 'cuy'));

        $this->assertSame('Elegiste cuy', last($this->texts($conversation)));
    }

    // ------------------------------------------------------------------
    // Bucles y límites
    // ------------------------------------------------------------------

    public function test_cycle_without_wait_cannot_be_published(): void
    {
        $this->expectException(ValidationException::class);

        $this->flow(
            ['event' => 'message_received'],
            ['a' => ['send_text', ['text' => 'A']], 'b' => ['send_text', ['text' => 'B']]],
            ['trigger>a', 'a>b', 'b>a'],
        );
    }

    public function test_cycle_with_wait_is_allowed(): void
    {
        $result = app(FlowValidator::class)->validate([
            'nodes' => [
                ['id' => 't', 'type' => 'trigger', 'data' => ['event' => 'message_received']],
                ['id' => 'a', 'type' => 'send_text', 'data' => ['text' => 'A']],
                ['id' => 'w', 'type' => 'wait', 'data' => ['mode' => 'duration', 'amount' => 1, 'unit' => 'days']],
            ],
            'edges' => [
                ['source' => 't', 'target' => 'a', 'sourceHandle' => 'next'],
                ['source' => 'a', 'target' => 'w', 'sourceHandle' => 'next'],
                ['source' => 'w', 'target' => 'a', 'sourceHandle' => 'next'],
            ],
        ]);

        $this->assertSame([], $result['errors']);
    }

    public function test_runtime_loop_is_cut_without_flooding(): void
    {
        $flow = Flow::create(['name' => 'Bucle', 'draft_graph' => [
            'nodes' => [
                ['id' => 't', 'type' => 'trigger', 'data' => ['event' => 'message_received']],
                ['id' => 'a', 'type' => 'send_text', 'data' => ['text' => 'Hola']],
                ['id' => 'v', 'type' => 'set_variable', 'data' => ['name' => 'x', 'value' => '1']],
            ],
            'edges' => [
                ['source' => 't', 'target' => 'a', 'sourceHandle' => 'next'],
                ['source' => 'a', 'target' => 'v', 'sourceHandle' => 'next'],
                ['source' => 'v', 'target' => 'a', 'sourceHandle' => 'next'],
            ],
        ]]);
        $conversation = $this->conversation();
        $this->incoming($conversation, 'hola');

        $run = app(FlowEngine::class)->start($flow, $conversation, [], true);

        $run->refresh();
        $this->assertSame('failed', $run->status);
        $this->assertStringContainsString('bucle', $run->error);
        $this->assertLessThanOrEqual(3, count($this->texts($conversation)));
    }

    public function test_message_limit_per_run(): void
    {
        $nodes = [];
        $links = [];
        $prev = 'trigger';
        for ($i = 1; $i <= 20; $i++) {
            $nodes["m{$i}"] = ['send_text', ['text' => "Mensaje {$i}"]];
            $links[] = "{$prev}>m{$i}";
            $prev = "m{$i}";
        }
        $this->flow(['event' => 'message_received'], $nodes, $links);

        $conversation = $this->conversation();
        app(FlowTriggers::class)->incomingMessage($this->incoming($conversation, 'hola'));

        $this->assertCount(15, $this->texts($conversation));
        $this->assertStringContainsString('15 mensajes', FlowRun::first()->error);
    }

    public function test_flows_that_tag_each_other_stop_at_max_depth(): void
    {
        $a = Tag::create(['nombre' => 'A', 'color_hex' => '#000']);
        $b = Tag::create(['nombre' => 'B', 'color_hex' => '#000']);

        // A agrega B y quita A; B agrega A y quita B: se dispararían para siempre.
        $this->flow(['event' => 'tag_added', 'tag_ids' => [$a->id]], [
            'x' => ['remove_tag', ['tag_id' => $a->id]], 'y' => ['add_tag', ['tag_id' => $b->id]],
        ], ['trigger>x', 'x>y']);
        $this->flow(['event' => 'tag_added', 'tag_ids' => [$b->id]], [
            'x' => ['remove_tag', ['tag_id' => $b->id]], 'y' => ['add_tag', ['tag_id' => $a->id]],
        ], ['trigger>x', 'x>y']);

        $conversation = $this->conversation(estado: 'humano');
        $conversation->contact->tags()->attach($a->id);

        $this->assertLessThanOrEqual(config('flows.limits.max_trigger_depth') + 1, FlowRun::count());
        $this->assertGreaterThanOrEqual(2, FlowRun::count());
    }

    public function test_flows_never_run_on_a_personal_number_chat(): void
    {
        $vip = Tag::create(['nombre' => 'VIP', 'color_hex' => '#000000']);
        $flow = $this->flow(['event' => 'tag_added', 'tag_ids' => [$vip->id]], ['hola' => ['send_text', ['text' => 'Hola VIP']]], ['trigger>hola']);
        $account = \App\Models\PersonalAccount::create(['name' => 'Celular', 'user_id' => \App\Models\User::factory()->create()->id, 'status' => 'connected']);

        // Cliente que solo habló con un número personal (Evolution): el flujo no arranca.
        $contact = Contact::create(['whatsapp_id' => '51922222222', 'nombre_whatsapp' => 'Ana']);
        $personal = Conversation::create(['contact_id' => $contact->id, 'estado' => 'bot', 'personal_account_id' => $account->id]);
        $this->incoming($personal, 'hola amigo', ['personal_account_id' => $account->id]);
        $contact->tags()->attach($vip->id);
        $this->assertNull(app(\App\Services\Flows\FlowEngine::class)->start($flow, $personal, ['event' => 'tag_added']));
        $this->assertSame(0, FlowRun::count());
        $this->assertSame([], $this->texts($personal));
        $this->assertSame(0, \App\Models\PersonalMessage::count());

        // Con chat oficial, el flujo sale por la línea oficial.
        $official = Conversation::create(['contact_id' => $contact->id, 'estado' => 'bot']);
        $this->incoming($official, 'hola');
        app(\App\Services\Flows\FlowTriggers::class)->tagAdded($contact->id, $vip->id);
        $this->assertSame(['Hola VIP'], $this->texts($official));
        $this->assertSame([], $this->texts($personal));
    }

    public function test_skip_states_blocks_start(): void
    {
        $this->flow(['event' => 'message_received', 'skip_states' => ['humano']], ['a' => ['send_text', ['text' => 'Hola']]], ['trigger>a']);

        $conversation = $this->conversation(estado: 'humano');
        $this->assertFalse(app(FlowTriggers::class)->incomingMessage($this->incoming($conversation, 'hola')));
        $this->assertSame(0, FlowRun::count());
    }

    // ------------------------------------------------------------------
    // Disparadores
    // ------------------------------------------------------------------

    public function test_webhook_message_starts_flow_and_pauses_ai(): void
    {
        Bus::fake([ProcessAiResponseJob::class]);
        $this->flow(['event' => 'keyword', 'keywords' => ['horario']], ['a' => ['send_text', ['text' => 'Atendemos de 9 a 6']]], ['trigger>a']);

        $process = fn ($id, $text) => app(WebhookService::class)->process(['entry' => [['changes' => [['value' => [
            'contacts' => [['wa_id' => '51911111111', 'profile' => ['name' => 'Rosa']]],
            'messages' => [['from' => '51911111111', 'id' => $id, 'type' => 'text', 'text' => ['body' => $text]]],
        ]]]]]]);

        $process('wamid.A', '¿Cuál es su horario?');
        Bus::assertNotDispatched(ProcessAiResponseJob::class);
        $conversation = Conversation::first();
        $this->assertSame(['Atendemos de 9 a 6'], $this->texts($conversation));

        $process('wamid.B', 'quiero 2 cuyes');
        Bus::assertDispatched(ProcessAiResponseJob::class);
    }

    public function test_new_conversation_and_ad_triggers(): void
    {
        $this->flow(['event' => 'ad_referral', 'contains' => 'promo cuy'], ['a' => ['send_text', ['text' => 'Gracias por ver la promo']]], ['trigger>a']);

        app(WebhookService::class)->process(['entry' => [['changes' => [['value' => [
            'contacts' => [['wa_id' => '51922222222', 'profile' => ['name' => 'Juan']]],
            'messages' => [['from' => '51922222222', 'id' => 'wamid.AD', 'type' => 'text', 'text' => ['body' => 'Hola'],
                'referral' => ['headline' => 'Promo Cuy al horno', 'source_id' => '123']]],
        ]]]]]]);

        $this->assertSame(['Gracias por ver la promo'], $this->texts(Conversation::first()));
    }

    public function test_order_status_and_payment_triggers(): void
    {
        $this->flow(['event' => 'order_status', 'statuses' => ['en_ruta']], ['a' => ['send_text', ['text' => 'Tu pedido #{{pedido.id}} va en camino']]], ['trigger>a']);
        $this->flow(['event' => 'payment_received'], ['a' => ['send_text', ['text' => 'Recibimos S/ {{pedido.total}}']]], ['trigger>a']);

        $conversation = $this->conversation();
        $this->incoming($conversation, 'hola');
        $order = Order::create([
            'conversation_id' => $conversation->id, 'contact_id' => $conversation->contact_id, 'seller_type' => 'ia',
            'client_name' => 'Rosa', 'phone' => '51911111111', 'address' => 'Av 1', 'district' => 'SJL',
            'order_details' => 'x', 'subtotal' => 90, 'delivery_cost' => 0, 'total' => 90, 'status' => 'pendiente_pago',
        ]);

        $order->update(['paid_at' => now(), 'status' => 'aprobado_delivery']);
        $order->update(['status' => 'en_ruta']);

        $this->assertSame(['Recibimos S/ 90.00', "Tu pedido #{$order->id} va en camino"], $this->texts($conversation));
    }

    public function test_inactivity_trigger_runs_once_per_silence(): void
    {
        $this->flow(['event' => 'inactivity', 'hours' => 2, 'who' => 'customer'], ['a' => ['send_template', ['name' => 'recordatorio']]], ['trigger>a']);

        $conversation = $this->conversation(estado: 'humano');
        $this->incoming($conversation, 'hola');
        Message::create(['conversation_id' => $conversation->id, 'contact_id' => $conversation->contact_id, 'direccion' => 'outgoing',
            'tipo' => 'text', 'estado' => 'sent', 'texto_cuerpo' => '¿Te ayudo?', 'origin' => 'agent']);

        $this->travel(1)->hours();
        $this->assertSame(0, app(FlowTriggers::class)->inactivity());

        $this->travel(2)->hours();
        $this->assertSame(1, app(FlowTriggers::class)->inactivity());
        $this->assertSame(0, app(FlowTriggers::class)->inactivity());
        $this->assertSame('Plantilla: recordatorio', last($this->texts($conversation)));
    }

    public function test_scheduled_send_reaches_tagged_audience_once(): void
    {
        $tag = Tag::create(['nombre' => 'Clientes', 'color_hex' => '#000']);
        $this->travelTo(now('America/Lima')->setTime(10, 5));

        $flow = $this->flow(
            ['event' => 'scheduled', 'mode' => 'daily', 'time' => '10:00', 'tag_ids' => [$tag->id], 'max_contacts' => 2],
            ['a' => ['send_template', ['name' => 'promo']]],
            ['trigger>a'],
        );

        foreach (['51900000011', '51900000012', '51900000013'] as $phone) {
            $c = $this->conversation($phone, 'X');
            $c->contact->tags()->attach($tag->id);
        }

        $this->assertSame(2, app(FlowTriggers::class)->scheduled());
        $this->assertSame(0, app(FlowTriggers::class)->scheduled());
        $this->assertNotNull($flow->fresh()->last_scheduled_at);
    }

    public function test_scheduled_slot_is_compared_in_the_timezone_dates_are_stored_in(): void
    {
        $tag = Tag::create(['nombre' => 'Clientes', 'color_hex' => '#000']);
        $this->travelTo(now('America/Lima')->setTime(10, 5));
        $flow = $this->flow(['event' => 'scheduled', 'mode' => 'daily', 'time' => '10:00', 'tag_ids' => [$tag->id]], ['a' => ['send_template', ['name' => 'promo']]], ['trigger>a']);

        $slot = app(FlowTriggers::class)->dueSlot($flow);
        $flow->forceFill(['last_scheduled_at' => now()->subMinutes(4)])->saveQuietly(); // ya corrió a las 10:01

        // La guarda en SQL que evita correr dos veces el mismo horario.
        $this->assertSame(0, \App\Models\Flow::whereKey($flow->id)->where('last_scheduled_at', '<', $slot)->count());
    }

    // ------------------------------------------------------------------
    // Nodos
    // ------------------------------------------------------------------

    public function test_window_closed_uses_fallback_template_or_fails(): void
    {
        $conversation = $this->conversation();
        $this->incoming($conversation, 'hola')->forceFill(['created_at' => now()->subDays(2)])->save();

        $flow = Flow::create(['name' => 'X', 'draft_graph' => [
            'nodes' => [
                ['id' => 't', 'type' => 'trigger', 'data' => ['event' => 'message_received']],
                ['id' => 'a', 'type' => 'send_text', 'data' => ['text' => 'Hola', 'fallback_template' => 'retomar']],
                ['id' => 'b', 'type' => 'send_text', 'data' => ['text' => 'Sin plantilla']],
            ],
            'edges' => [
                ['source' => 't', 'target' => 'a', 'sourceHandle' => 'next'],
                ['source' => 'a', 'target' => 'b', 'sourceHandle' => 'next'],
            ],
        ]]);

        $run = app(FlowEngine::class)->start($flow, $conversation, [], true);

        $this->assertSame(['Plantilla: retomar'], $this->texts($conversation));
        $this->assertSame('failed', $run->fresh()->status);
        $this->assertStringContainsString('24 h', $run->fresh()->error);
    }

    public function test_http_node_blocks_internal_addresses_and_saves_response(): void
    {
        $this->assertNotNull(NodeExecutor::unsafeUrl('http://127.0.0.1/admin'));
        $this->assertNotNull(NodeExecutor::unsafeUrl('http://localhost:8000'));
        $this->assertNotNull(NodeExecutor::unsafeUrl('http://169.254.169.254/latest/meta-data'));
        $this->assertNotNull(NodeExecutor::unsafeUrl('ftp://example.com'));

        Http::fake([
            '93.184.216.34/*' => Http::response(['puntos' => 120]),
            'graph.facebook.com/*' => fn () => Http::response(['messages' => [['id' => 'wamid.'.uniqid('', true)]]]),
        ]);

        $flow = Flow::create(['name' => 'X', 'draft_graph' => [
            'nodes' => [
                ['id' => 't', 'type' => 'trigger', 'data' => ['event' => 'message_received']],
                ['id' => 'h', 'type' => 'http_request', 'data' => ['method' => 'POST', 'url' => 'http://93.184.216.34/clientes', 'body' => '{"tel":"{{contacto.telefono}}"}', 'save_as' => 'crm']],
                ['id' => 'a', 'type' => 'send_text', 'data' => ['text' => 'Tienes {{var.crm.puntos}} puntos']],
            ],
            'edges' => [
                ['source' => 't', 'target' => 'h', 'sourceHandle' => 'next'],
                ['source' => 'h', 'target' => 'a', 'sourceHandle' => 'next'],
            ],
        ]]);

        $conversation = $this->conversation();
        $this->incoming($conversation, 'hola');
        app(FlowEngine::class)->start($flow, $conversation, [], true);

        $this->assertSame(['Tienes 120 puntos'], $this->texts($conversation));
        Http::assertSent(fn ($r) => str_contains($r->url(), '93.184.216.34') && $r['tel'] === '51911111111');
    }

    public function test_business_hours_and_switch(): void
    {
        $this->travelTo(now('America/Lima')->next('Monday')->setTime(20, 0));

        $flow = Flow::create(['name' => 'X', 'draft_graph' => [
            'nodes' => [
                ['id' => 't', 'type' => 'trigger', 'data' => ['event' => 'message_received']],
                ['id' => 'h', 'type' => 'business_hours', 'data' => ['days' => [['day' => 1, 'enabled' => true, 'from' => '09:00', 'to' => '18:00']]]],
                ['id' => 's', 'type' => 'switch', 'data' => ['field' => 'mensaje', 'cases' => [['id' => 'c1', 'operator' => 'contains', 'value' => 'pollo, gallina'], ['id' => 'c2', 'operator' => 'contains', 'value' => 'cuy']]]],
                ['id' => 'cuy', 'type' => 'send_text', 'data' => ['text' => 'Cuy fuera de horario']],
                ['id' => 'abierto', 'type' => 'send_text', 'data' => ['text' => 'Abierto']],
            ],
            'edges' => [
                ['source' => 't', 'target' => 'h', 'sourceHandle' => 'next'],
                ['source' => 'h', 'target' => 'abierto', 'sourceHandle' => 'open'],
                ['source' => 'h', 'target' => 's', 'sourceHandle' => 'closed'],
                ['source' => 's', 'target' => 'cuy', 'sourceHandle' => 'c2'],
            ],
        ]]);

        $conversation = $this->conversation();
        $message = $this->incoming($conversation, 'Quiero un CUY');
        app(FlowEngine::class)->start($flow, $conversation, ['message_text' => $message->texto_cuerpo], true);

        $this->assertSame(['Cuy fuera de horario'], $this->texts($conversation));
    }

    // ------------------------------------------------------------------
    // Migración de automatizaciones
    // ------------------------------------------------------------------

    public function test_automation_is_migrated_keeping_progress(): void
    {
        $tag = Tag::create(['nombre' => 'Seguimiento', 'color_hex' => '#000']);
        $automation = Automation::create(['name' => 'Seguimiento 3 pasos', 'tag_ids' => [$tag->id], 'frequency_minutes' => 0, 'is_active' => true]);
        AutomationStep::create(['automation_id' => $automation->id, 'step_order' => 1, 'message_text' => 'Paso 1', 'delay_minutes' => 0, 'stop_on_response' => true]);
        AutomationStep::create(['automation_id' => $automation->id, 'step_order' => 2, 'message_text' => 'Paso 2', 'template_name' => 'paso_dos', 'delay_minutes' => 60, 'stop_on_response' => true]);
        AutomationStep::create(['automation_id' => $automation->id, 'step_order' => 3, 'template_name' => 'paso_tres', 'delay_minutes' => 120, 'stop_on_response' => false]);

        // Nueva: aún no recibió nada. En curso: ya recibió el paso 1 hace 2 h. Terminada: no debe repetirse.
        $nueva = $this->conversation('51900000021', 'Nueva', 'humano');
        $enCurso = $this->conversation('51900000022', 'EnCurso', 'humano');
        $terminada = $this->conversation('51900000023', 'Terminada', 'humano');
        foreach ([$nueva, $enCurso, $terminada] as $c) {
            $this->incoming($c, 'hola');
            \Illuminate\Support\Facades\DB::table('contact_tag')->insert(['contact_id' => $c->contact_id, 'tag_id' => $tag->id]);
        }
        AutomationConversationProgress::create(['automation_id' => $automation->id, 'conversation_id' => $enCurso->id, 'last_step_order' => 1, 'last_sent_at' => now()->subHours(2)]);
        AutomationConversationProgress::create(['automation_id' => $automation->id, 'conversation_id' => $terminada->id, 'last_step_order' => -1]);
        Message::where('conversation_id', $enCurso->id)->update(['created_at' => now()->subHours(3)]);

        $this->artisan('flows:import-automations')->assertSuccessful();

        $flow = Flow::where('migrated_from_automation_id', $automation->id)->first();
        $this->assertSame('active', $flow->status);
        $this->assertFalse($automation->fresh()->is_active);

        app(FlowTriggers::class)->tick();

        $this->assertSame(['Paso 1'], $this->texts($nueva));
        $this->assertSame(['Paso 2'], $this->texts($enCurso));
        $this->assertSame([], $this->texts($terminada));

        // Si "Nueva" responde, el seguimiento se detiene como antes.
        app(FlowTriggers::class)->incomingMessage($this->incoming($nueva, 'ya compré'));
        $this->travel(3)->hours();
        app(FlowTriggers::class)->tick();
        $this->assertSame(['Paso 1'], $this->texts($nueva));
        $this->assertSame('completed', FlowRun::where('conversation_id', $nueva->id)->first()->status);

        // "En curso" no respondió: tras 2 h más recibe el paso 3 (plantilla).
        $this->travel(1)->minutes();
        app(FlowTriggers::class)->tick();
        $this->assertSame(['Paso 2', 'Plantilla: paso_tres'], $this->texts($enCurso));

        $this->artisan('flows:import-automations')->expectsOutputToContain('No hay automatizaciones');
    }
}
