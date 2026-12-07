<?php

namespace Tests\Feature\Messaging;

use App\Jobs\ProcessAiResponseJob;
use App\Models\AiTurn;
use App\Models\Campaign;
use App\Models\CampaignRecipient;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\CustomerMessageSetting;
use App\Models\Message;
use App\Models\Order;
use App\Models\Tag;
use App\Models\User;
use App\Models\WhatsAppTemplate;
use App\Services\Messaging\CampaignService;
use App\Services\Messaging\CartReminders;
use App\Services\Messaging\TemplateCatalog;
use App\Services\WebhookService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class CustomerMessagingTest extends TestCase
{
    use RefreshDatabase;

    private array $sent = [];

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.whatsapp.token' => 'token-de-prueba-largo',
            'services.whatsapp.phone_number_id' => '123',
            'services.whatsapp.business_account_id' => '999',
        ]);

        Http::fake([
            'graph.facebook.com/*/message_templates*' => Http::response(['data' => [
                ['name' => 'pedido_en_camino', 'language' => 'es', 'status' => 'APPROVED', 'category' => 'UTILITY', 'components' => [
                    ['type' => 'BODY', 'text' => 'Hola {{1}}, tu pedido #{{2}} va en camino.'],
                ]],
                ['name' => 'promo_navidad', 'language' => 'es_PE', 'status' => 'APPROVED', 'category' => 'MARKETING', 'components' => [
                    ['type' => 'HEADER', 'format' => 'IMAGE'],
                    ['type' => 'BODY', 'text' => '{{1}}, este mes tienes 10% de descuento. Escribe BAJA para no recibir más.'],
                    ['type' => 'FOOTER', 'text' => 'Granja'],
                    ['type' => 'BUTTONS', 'buttons' => [['type' => 'QUICK_REPLY', 'text' => 'Quiero pedir']]],
                ]],
                ['name' => 'con_link', 'language' => 'es', 'status' => 'APPROVED', 'components' => [
                    ['type' => 'BODY', 'text' => 'Mira'],
                    ['type' => 'BUTTONS', 'buttons' => [['type' => 'URL', 'text' => 'Ver', 'url' => 'https://x.pe/{{1}}']]],
                ]],
                ['name' => 'en_revision', 'language' => 'es', 'status' => 'PENDING', 'components' => [['type' => 'BODY', 'text' => 'Hola']]],
            ]]),
            'graph.facebook.com/*' => function ($request) {
                $this->sent[] = $request->data();

                return Http::response(['messages' => [['id' => 'wamid.'.uniqid('', true)]]]);
            },
        ]);
    }

    // ------------------------------------------------------------------
    // Ayudantes
    // ------------------------------------------------------------------

    private function conversation(string $phone = '51911111111', string $name = 'Rosa Pérez', string $estado = 'bot'): Conversation
    {
        $contact = Contact::create(['whatsapp_id' => $phone, 'nombre_whatsapp' => $name]);

        return Conversation::create(['contact_id' => $contact->id, 'estado' => $estado]);
    }

    private function incoming(Conversation $conversation, string $text, $at = null, array $extra = []): Message
    {
        $m = Message::create([
            'conversation_id' => $conversation->id,
            'contact_id' => $conversation->contact_id,
            'meta_message_id' => 'wamid.in'.uniqid('', true),
            'direccion' => 'incoming',
            'tipo' => 'text',
            'estado' => 'delivered',
            'texto_cuerpo' => $text,
        ] + $extra);
        if ($at) {
            $m->forceFill(['created_at' => $at])->save();
        }

        return $m;
    }

    private function order(Conversation $conversation, array $attrs = []): Order
    {
        return Order::create($attrs + [
            'conversation_id' => $conversation->id, 'contact_id' => $conversation->contact_id, 'seller_type' => 'ia',
            'client_name' => 'rosa pérez', 'phone' => '51911111111', 'address' => 'Av 1', 'district' => 'SJL',
            'order_details' => '2 cuyes', 'subtotal' => 85, 'delivery_cost' => 0, 'total' => 85, 'status' => 'pago_revision',
        ]);
    }

    private function settings(array $events): void
    {
        $current = CustomerMessageSetting::current()->resolved();
        foreach ($events as $key => $values) {
            $current[$key] = array_replace_recursive($current[$key], $values);
        }
        CustomerMessageSetting::current()->update(['events' => $current]);
    }

    private function outgoing(Conversation $conversation)
    {
        return Message::where('conversation_id', $conversation->id)->where('direccion', 'outgoing')->orderBy('id')->get();
    }

    private function processIncoming(string $phone, string $text, string $id): void
    {
        app(WebhookService::class)->process(['entry' => [['changes' => [['value' => [
            'contacts' => [['wa_id' => $phone, 'profile' => ['name' => 'Rosa']]],
            'messages' => [['from' => $phone, 'id' => $id, 'type' => 'text', 'text' => ['body' => $text]]],
        ]]]]]]);
    }

    // ------------------------------------------------------------------
    // Plantillas
    // ------------------------------------------------------------------

    public function test_templates_are_synced_and_analyzed(): void
    {
        WhatsAppTemplate::create(['name' => 'vieja', 'language' => 'es', 'status' => 'APPROVED']);

        $result = app(TemplateCatalog::class)->sync();

        $this->assertSame(['total' => 4, 'approved' => 3], $result);
        $this->assertNull(WhatsAppTemplate::findByKey('vieja', 'es'));

        $promo = WhatsAppTemplate::findByKey('promo_navidad', 'es_PE');
        $this->assertTrue($promo->isUsable());
        $this->assertTrue($promo->needsMedia());
        $this->assertSame(1, $promo->body_params);

        $this->assertFalse(WhatsAppTemplate::findByKey('con_link', 'es')->supported);
        $this->assertStringContainsString('enlace variable', WhatsAppTemplate::findByKey('con_link', 'es')->unsupported_reason);
        $this->assertFalse(WhatsAppTemplate::findByKey('en_revision', 'es')->isUsable());

        $this->assertStringContainsString('variables con nombre', TemplateCatalog::analyze([['type' => 'BODY', 'text' => 'Hola {{nombre}}']])['unsupported_reason']);
    }

    // ------------------------------------------------------------------
    // Avisos de pedido
    // ------------------------------------------------------------------

    public function test_order_notice_is_free_text_inside_window_and_sent_once(): void
    {
        $this->settings(['order_on_route' => ['enabled' => true]]);
        $conversation = $this->conversation();
        $this->incoming($conversation, 'Hola');
        $order = $this->order($conversation);
        $order->forceFill(['repartidor_id' => User::factory()->create(['name' => 'Luis Gómez'])->id])->save();

        $order->update(['status' => 'en_ruta']);
        $order->update(['status' => 'aprobado_delivery']); // apagado: no avisa
        $order->update(['status' => 'en_ruta']);            // ya avisado: no repite

        $out = $this->outgoing($conversation);
        $this->assertCount(1, $out);
        $this->assertSame('notice', $out[0]->origin);
        $link = route('tracking.show', $order->fresh()->tracking_token);
        $this->assertSame("🛵 Tu pedido #{$order->id} ya está en camino con Luis. Síguelo aquí: {$link}\nTen a la mano S/ 85.00 si pagas en efectivo.", $out[0]->texto_cuerpo);
        $this->assertSame('text', $order->fresh()->notified['order_on_route']['status']);
    }

    public function test_failed_delivery_notice_carries_the_reason_and_tracking_link(): void
    {
        $this->settings(['order_failed' => ['enabled' => true, 'text' => 'No pudimos entregar #{pedido}: {motivo}. Estado: {seguimiento}']]);
        $conversation = $this->conversation();
        $this->incoming($conversation, 'Hola');
        $order = $this->order($conversation, ['status' => 'en_ruta']);

        $order->update(['status' => 'no_entregado', 'failure_reason' => 'no_responde', 'delivery_attempts' => 1, 'failed_at' => now()]);

        $link = route('tracking.show', $order->fresh()->tracking_token);
        $this->assertSame("No pudimos entregar #{$order->id}: cliente no responde. Estado: {$link}", $this->outgoing($conversation)->sole()->texto_cuerpo);
        $this->assertArrayHasKey('order_failed', $order->fresh()->notified);
    }

    public function test_outside_window_only_a_template_is_sent(): void
    {
        app(TemplateCatalog::class)->sync();
        $this->settings(['order_on_route' => ['enabled' => true, 'template' => ['name' => 'pedido_en_camino', 'language' => 'es', 'params' => ['{cliente}', '{pedido}']]]]);
        $conversation = $this->conversation();
        $this->incoming($conversation, 'Hola', now()->subDays(2));
        $order = $this->order($conversation);

        $order->update(['status' => 'en_ruta']);

        $message = $this->outgoing($conversation)->sole();
        $this->assertSame('template', $message->tipo);
        $this->assertSame("Hola Rosa, tu pedido #{$order->id} va en camino.", $message->texto_cuerpo);
        $this->assertSame(['Rosa', (string) $order->id], $message->outbound_payload['template']['params']);

        $payload = collect($this->sent)->firstWhere('type', 'template');
        $this->assertSame('pedido_en_camino', $payload['template']['name']);
        $this->assertSame('Rosa', $payload['template']['components'][0]['parameters'][0]['text']);
    }

    public function test_outside_window_without_template_nothing_is_sent(): void
    {
        $this->settings(['order_confirmed' => ['enabled' => true]]);
        $conversation = $this->conversation();
        $this->incoming($conversation, 'Hola', now()->subDays(2));
        $order = $this->order($conversation);

        $order->update(['status' => 'aprobado_delivery']);

        $this->assertCount(0, $this->outgoing($conversation));
        $this->assertSame('skipped', $order->fresh()->notified['order_confirmed']['status']);
        $this->assertStringContainsString('24 h', $order->fresh()->notified['order_confirmed']['reason']);
    }

    public function test_delivery_sends_notice_and_survey_then_rating_is_saved(): void
    {
        Storage::fake('public');
        Bus::fake([ProcessAiResponseJob::class]);
        $this->settings(['survey' => ['enabled' => true, 'delay_minutes' => 30]]);

        $conversation = $this->conversation();
        $this->incoming($conversation, 'Hola');
        $rider = User::factory()->role('Repartidor')->create();
        $supervisor = User::factory()->role('Supervisor')->create();
        $order = $this->order($conversation, ['status' => 'en_ruta', 'repartidor_id' => $rider->id]);

        $this->actingAs($rider)->post(route('delivery.complete', $order), ['evidence' => UploadedFile::fake()->image('e.jpg')])->assertRedirect();

        $order->refresh();
        $this->assertSame('entregado', $order->status);
        $this->assertStringContainsString('fue entregado', $this->outgoing($conversation)->last()->texto_cuerpo);
        $this->assertNotNull($order->survey_due_at);

        $this->artisan('messaging:tick')->assertSuccessful();
        $this->assertCount(1, $this->outgoing($conversation), 'La encuesta espera los minutos configurados.');

        $this->travel(31)->minutes();
        $this->artisan('messaging:tick')->assertSuccessful();
        $survey = $this->outgoing($conversation)->last();
        $this->assertSame('interactive', $survey->tipo);
        $this->assertSame("survey:{$order->id}:5", $survey->outbound_payload['interactive']['action']['sections'][0]['rows'][0]['id']);

        // El cliente elige 2 estrellas en la lista: se guarda, se le responde y se alerta.
        $reply = $this->incoming($conversation, '⭐⭐', null, ['tipo' => 'interactive', 'interactive_reply_id' => "survey:{$order->id}:2"]);
        $this->assertTrue(app(\App\Services\Messaging\CustomerReplies::class)->handle($reply, $conversation));

        $this->assertSame(2, $order->fresh()->rating);
        $this->assertStringContainsString('un asesor te escribirá', $this->outgoing($conversation)->last()->texto_cuerpo);
        $this->assertStringContainsString('Calificación baja', $supervisor->notifications()->first()->data['title'] ?? '');
    }

    public function test_rating_can_be_a_plain_number_and_is_not_answered_by_the_ai(): void
    {
        Bus::fake([ProcessAiResponseJob::class]);
        $conversation = $this->conversation();
        $order = $this->order($conversation, ['status' => 'entregado']);
        Order::withoutEvents(fn () => $order->forceFill(['survey_sent_at' => now()])->save());

        $this->processIncoming('51911111111', '5', 'wamid.R1');

        $this->assertSame(5, $order->fresh()->rating);
        Bus::assertNotDispatched(ProcessAiResponseJob::class);

        // Sin encuesta pendiente, un "4" es un mensaje normal para la IA.
        $this->processIncoming('51911111111', '4', 'wamid.R2');
        Bus::assertDispatched(ProcessAiResponseJob::class);
    }

    // ------------------------------------------------------------------
    // Bajas
    // ------------------------------------------------------------------

    public function test_baja_and_alta_from_whatsapp(): void
    {
        Bus::fake([ProcessAiResponseJob::class]);

        $this->processIncoming('51911111111', 'BAJA', 'wamid.B1');
        $contact = Contact::first();
        $this->assertNotNull($contact->marketing_opt_out_at);
        $this->assertSame('whatsapp', $contact->opt_out_source);
        $this->assertStringContainsString('ya no te enviaremos promociones', Message::where('direccion', 'outgoing')->latest('id')->first()->texto_cuerpo);
        Bus::assertNotDispatched(ProcessAiResponseJob::class);

        $this->processIncoming('51911111111', 'Alta!', 'wamid.B2');
        $this->assertNull($contact->fresh()->marketing_opt_out_at);

        // "Baja de precio" no es una baja.
        $this->processIncoming('51911111111', 'baja de precio?', 'wamid.B3');
        $this->assertNull($contact->fresh()->marketing_opt_out_at);
    }

    public function test_agent_can_toggle_marketing_from_contact_panel(): void
    {
        $conversation = $this->conversation();
        $agent = User::factory()->role('Asesor')->create();

        $this->actingAs($agent)->put(route('contacts.marketing', $conversation->contact_id), ['subscribed' => false])->assertRedirect();
        $this->assertSame('panel', $conversation->contact->fresh()->opt_out_source);

        $this->actingAs($agent)->put(route('contacts.marketing', $conversation->contact_id), ['subscribed' => true])->assertRedirect();
        $this->assertNull($conversation->contact->fresh()->marketing_opt_out_at);
    }

    // ------------------------------------------------------------------
    // Carrito
    // ------------------------------------------------------------------

    private function quote(Conversation $conversation, $at): void
    {
        $turn = AiTurn::create(['conversation_id' => $conversation->id, 'provider' => 'claude', 'status' => 'ok',
            'tool_calls' => [['name' => 'consultar_delivery', 'arguments' => ['distrito' => 'SJL'], 'result' => ['costo' => 5]]]]);
        $turn->forceFill(['created_at' => $at])->save();
    }

    public function test_cart_reminder_is_sent_once_when_customer_went_quiet(): void
    {
        $this->settings(['cart_reminder' => ['enabled' => true, 'delay_hours' => 3]]);

        $quiet = $this->conversation('51911111111', 'Rosa');
        $this->incoming($quiet, '¿Cuánto el cuy?', now()->subHours(4));
        $this->quote($quiet, now()->subHours(4));

        $talking = $this->conversation('51922222222', 'Juan');
        $this->incoming($talking, 'déjame ver', now()->subMinutes(20));
        $this->quote($talking, now()->subHours(4));

        $bought = $this->conversation('51933333333', 'Ana');
        $this->incoming($bought, 'Listo', now()->subHours(4));
        $this->quote($bought, now()->subHours(4));
        $this->order($bought)->forceFill(['created_at' => now()->subHours(4)->addMinute()])->save();

        $optedOut = $this->conversation('51944444444', 'Leo');
        $optedOut->contact->forceFill(['marketing_opt_out_at' => now()])->save();
        $this->incoming($optedOut, 'ok', now()->subHours(4));
        $this->quote($optedOut, now()->subHours(4));

        $this->assertSame(1, app(CartReminders::class)->run());
        $this->assertSame(0, app(CartReminders::class)->run(), 'Una sola vez por cotización.');

        $this->assertStringStartsWith('Hola Rosa', $this->outgoing($quiet)->sole()->texto_cuerpo);
        $this->assertCount(0, $this->outgoing($talking));
        $this->assertCount(0, $this->outgoing($bought));
        $this->assertCount(0, $this->outgoing($optedOut));
    }

    // ------------------------------------------------------------------
    // Campañas
    // ------------------------------------------------------------------

    public function test_audience_filters_and_exclusions(): void
    {
        $vip = Tag::create(['nombre' => 'VIP', 'color_hex' => '#000']);
        $cold = Tag::create(['nombre' => 'Frío', 'color_hex' => '#111']);

        $a = $this->conversation('51900000001', 'A'); // VIP, compró hace 60 días
        $a->contact->tags()->attach($vip);
        $this->order($a)->forceFill(['created_at' => now()->subDays(60)])->save();

        $b = $this->conversation('51900000002', 'B'); // VIP y Frío, compró ayer
        $b->contact->tags()->attach([$vip->id, $cold->id]);
        $this->order($b)->forceFill(['created_at' => now()->subDay()])->save();

        $c = $this->conversation('51900000003', 'C'); // nunca compró, escribió hoy
        $this->incoming($c, 'hola');

        $d = $this->conversation('51900000004', 'D'); // baja
        $d->contact->forceFill(['marketing_opt_out_at' => now()])->save();
        Contact::create(['whatsapp_id' => 'anon-9', 'nombre_whatsapp' => 'Anon']);

        $ids = fn (array $f) => app(CampaignService::class)->audience($f)->orderBy('id')->pluck('nombre_whatsapp')->all();

        $this->assertSame(['A', 'B', 'C'], $ids([]));
        $this->assertSame(['A', 'B'], $ids(['tags_any' => [$vip->id]]));
        $this->assertSame(['A'], $ids(['tags_any' => [$vip->id], 'tags_none' => [$cold->id]]));
        $this->assertSame(['C'], $ids(['purchase' => 'never']));
        $this->assertSame(['B'], $ids(['purchase' => 'recent', 'purchase_days' => 30]));
        $this->assertSame(['A'], $ids(['purchase' => 'lapsed', 'purchase_days' => 30]));
        $this->assertSame(['C'], $ids(['active_days' => 7]));
    }

    public function test_campaign_is_sent_in_batches_and_measures_results(): void
    {
        app(TemplateCatalog::class)->sync();
        $supervisor = User::factory()->role('Supervisor')->create();
        foreach (range(1, 5) as $i) {
            $this->conversation('5190000000'.$i, "Cliente {$i}");
        }

        $this->actingAs($supervisor)->post(route('campaigns.store'), [
            'name' => 'Navidad', 'template_name' => 'promo_navidad', 'template_language' => 'es_PE',
            'params' => ['{nombre}'], 'header_url' => 'https://granja.pe/promo.jpg', 'filters' => [], 'per_minute' => 2,
        ])->assertRedirect();
        $campaign = Campaign::sole();
        $this->assertSame('draft', $campaign->status);

        $this->actingAs($supervisor)->postJson(route('campaigns.preview'), ['filters' => [], 'template_name' => 'promo_navidad', 'template_language' => 'es_PE', 'params' => ['{nombre}']])
            ->assertOk()->assertJsonPath('count', 5)->assertJsonPath('message', "Cliente, este mes tienes 10% de descuento. Escribe BAJA para no recibir más.\n\nGranja");

        $this->actingAs($supervisor)->post(route('campaigns.launch', $campaign), ['mode' => 'now'])->assertRedirect();
        $campaign->refresh();
        $this->assertSame('sending', $campaign->status);
        $this->assertSame(5, $campaign->recipients_count);
        $this->assertSame(2, CampaignRecipient::where('status', 'queued')->count());

        $first = Message::where('origin', 'campaign')->orderBy('id')->first();
        $this->assertSame('template', $first->tipo);
        $this->assertEquals(['type' => 'image', 'link' => 'https://granja.pe/promo.jpg'], $first->outbound_payload['template']['header']); // MySQL reordena claves JSON
        $payload = collect($this->sent)->firstWhere('type', 'template');
        $this->assertSame('header', $payload['template']['components'][0]['type']);
        $this->assertSame('es_PE', $payload['template']['language']['code']);

        // Uno pide la baja antes de que le toque: se omite.
        Contact::where('whatsapp_id', '51900000005')->update(['marketing_opt_out_at' => now()]);

        $this->artisan('messaging:tick');
        $this->artisan('messaging:tick');
        $campaign->refresh();
        $this->assertSame('completed', $campaign->status);
        $this->assertSame(4, Message::where('origin', 'campaign')->count());
        $this->assertSame('Pidió no recibir promociones', CampaignRecipient::where('status', 'skipped')->sole()->skip_reason);

        // Resultados: leído, respondió y compró.
        $first->update(['estado' => 'read']);
        $conversation = Conversation::find($first->conversation_id);
        app(\App\Services\Messaging\CustomerReplies::class)->handle($this->incoming($conversation, 'Quiero pedir'), $conversation);
        $this->order($conversation, ['total' => 120]);

        $stats = app(CampaignService::class)->stats($campaign);
        $this->assertSame(5, $stats['total']);
        $this->assertSame(4, $stats['sent']);
        $this->assertSame(1, $stats['read']);
        $this->assertSame(1, $stats['replied']);
        $this->assertSame(1, $stats['orders']);
        $this->assertSame(120.0, $stats['revenue']);
        $this->assertSame(1, $stats['skipped']);

        $this->actingAs($supervisor)->get(route('campaigns.show', $campaign))->assertOk()
            ->assertInertia(fn ($page) => $page->component('Campaigns/Show')->where('stats.orders', 1)->has('recipients.data', 5));
    }

    public function test_campaign_rejects_unusable_templates(): void
    {
        app(TemplateCatalog::class)->sync();
        $admin = User::factory()->role('Administrador')->create();
        $base = ['name' => 'X', 'filters' => [], 'per_minute' => 10, 'params' => []];

        $this->actingAs($admin)->post(route('campaigns.store'), $base + ['template_name' => 'en_revision', 'template_language' => 'es'])
            ->assertSessionHasErrors('template_name');
        $this->actingAs($admin)->post(route('campaigns.store'), $base + ['template_name' => 'con_link', 'template_language' => 'es'])
            ->assertSessionHasErrors('template_name');
        $this->actingAs($admin)->post(route('campaigns.store'), $base + ['template_name' => 'promo_navidad', 'template_language' => 'es_PE', 'params' => ['{nombre}']])
            ->assertSessionHasErrors('template_name'); // falta la imagen de cabecera
        $this->assertSame(0, Campaign::count());
    }

    public function test_scheduled_campaign_starts_on_time_and_can_be_cancelled(): void
    {
        app(TemplateCatalog::class)->sync();
        $admin = User::factory()->role('Administrador')->create();
        $this->conversation();
        $campaign = Campaign::create(['name' => 'Luego', 'template_name' => 'pedido_en_camino', 'template_language' => 'es', 'params' => ['{nombre}', 'X'], 'filters' => [], 'per_minute' => 10]);

        $this->actingAs($admin)->post(route('campaigns.launch', $campaign), ['mode' => 'schedule', 'scheduled_at' => now('America/Lima')->addHour()->format('Y-m-d\TH:i')])->assertRedirect();
        $this->assertSame('scheduled', $campaign->fresh()->status);

        $this->artisan('messaging:tick');
        $this->assertSame(0, Message::where('origin', 'campaign')->count());

        $this->travel(61)->minutes();
        $this->artisan('messaging:tick');
        $this->assertSame('completed', $campaign->fresh()->status);
        $this->assertSame(1, Message::where('origin', 'campaign')->count());

        $other = Campaign::create(['name' => 'Otra', 'status' => 'scheduled', 'scheduled_at' => now()->addDay(), 'template_name' => 'pedido_en_camino', 'template_language' => 'es', 'params' => ['a', 'b'], 'filters' => []]);
        $this->actingAs($admin)->post(route('campaigns.cancel', $other))->assertRedirect();
        $this->assertSame('cancelled', $other->fresh()->status);
    }

    // ------------------------------------------------------------------
    // Pantallas y permisos
    // ------------------------------------------------------------------

    public function test_pages_and_permissions(): void
    {
        $supervisor = User::factory()->role('Supervisor')->create();
        $agent = User::factory()->role('Asesor')->create();

        $this->actingAs($supervisor)->get(route('customer-messages.edit'))->assertOk()->assertInertia(fn ($p) => $p->component('CustomerMessages/Edit')->has('events.survey'));
        $this->actingAs($supervisor)->get(route('campaigns.index'))->assertOk();
        $this->actingAs($supervisor)->get(route('campaigns.create'))->assertOk();
        $this->actingAs($agent)->get(route('campaigns.index'))->assertForbidden();
        $this->actingAs($agent)->get(route('customer-messages.edit'))->assertForbidden();
    }

    public function test_settings_validation(): void
    {
        app(TemplateCatalog::class)->sync();
        $admin = User::factory()->role('Administrador')->create();
        $events = CustomerMessageSetting::current()->resolved();
        $events['order_confirmed']['enabled'] = true;
        $events['order_confirmed']['text'] = '';
        $events['order_on_route']['enabled'] = true;
        $events['order_on_route']['template'] = ['name' => 'pedido_en_camino', 'language' => 'es', 'params' => ['{cliente}'], 'header_url' => null];

        $this->actingAs($admin)->put(route('customer-messages.update'), ['events' => $events])
            ->assertSessionHasErrors(['events.order_confirmed.text', 'events.order_on_route.template.name']);

        $events['order_confirmed']['text'] = 'Confirmado {cliente}';
        $events['order_on_route']['template']['params'] = ['{cliente}', '{pedido}'];
        $this->actingAs($admin)->put(route('customer-messages.update'), ['events' => $events])->assertSessionHasNoErrors();
        $this->assertTrue(CustomerMessageSetting::current()->event('order_confirmed')['enabled']);

        $this->actingAs($admin)->post(route('whatsapp-templates.sync'))->assertSessionHas('success');
    }
}
