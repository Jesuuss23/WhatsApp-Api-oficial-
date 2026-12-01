<?php

namespace Tests\Feature\Catalog;

use App\Jobs\SyncCatalogJob;
use App\Models\CatalogSource;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\DeliveryZone;
use App\Models\InfoSource;
use App\Models\Product;
use App\Models\User;
use App\Notifications\SystemAlert;
use App\Services\Ai\AiToolbox;
use App\Services\Ai\TurnContext;
use App\Services\Catalog\CatalogSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class ExternalCatalogTest extends TestCase
{
    use RefreshDatabase;

    /** IP pública literal: el control SSRF no necesita resolver DNS. */
    private const URL = 'http://93.184.216.34/api/catalogo';

    private function source(array $attrs = []): CatalogSource
    {
        return CatalogSource::create($attrs + [
            'name' => 'Inventario',
            'url' => self::URL,
            'auth_type' => 'bearer',
            'auth_secret' => 'token-secreto',
            'items_path' => 'data',
            'field_map' => [],
            'sync_minutes' => 60,
            'is_active' => true,
        ]);
    }

    private function feed(): array
    {
        return ['data' => [
            ['id' => 'SKU-1', 'nombre' => 'Cuy entero', 'precio' => '38,50', 'stock' => 12, 'categoria' => 'Cuyes', 'imagen' => 'https://cdn.example/cuy.jpg'],
            ['id' => 'SKU-2', 'nombre' => 'Carne de cuy', 'precio' => 42, 'stock' => 0, 'unidad' => 'kg'],
            ['id' => 'SKU-3', 'nombre' => 'Salsa de maní', 'precio' => 'S/ 8.00'],
        ]];
    }

    private function conversation(): Conversation
    {
        $contact = Contact::create(['whatsapp_id' => '51911111111', 'nombre_whatsapp' => 'Rosa']);

        return Conversation::create(['contact_id' => $contact->id, 'estado' => 'bot']);
    }

    public function test_sync_imports_products_with_price_and_stock(): void
    {
        Http::fake([self::URL => Http::response($this->feed())]);

        $run = app(CatalogSyncService::class)->sync($this->source());

        $this->assertSame('ok', $run->status);
        $this->assertSame(3, $run->created);
        $cuy = Product::where('external_id', 'SKU-1')->first();
        $this->assertSame(38.5, $cuy->precio);
        $this->assertSame(12.0, $cuy->stock);
        $this->assertSame('Cuyes', $cuy->categoria);
        $this->assertTrue($cuy->is_external);
        $this->assertSame('kilo', Product::where('external_id', 'SKU-2')->value('unidad'));
        $this->assertNull(Product::where('external_id', 'SKU-3')->value('stock'));

        Http::assertSent(fn (Request $r) => $r->hasHeader('Authorization', 'Bearer token-secreto'));
    }

    public function test_full_sync_updates_and_deactivates_missing_products(): void
    {
        $source = $this->source();
        Http::fakeSequence(self::URL)
            ->push($this->feed())
            ->push(['data' => [['id' => 'SKU-1', 'nombre' => 'Cuy entero', 'precio' => 40, 'stock' => 3]]]);

        $service = app(CatalogSyncService::class);
        $service->sync($source);
        $run = $service->sync($source->fresh());

        $this->assertSame(1, $run->updated);
        $this->assertSame(2, $run->deactivated);
        $this->assertSame(40.0, Product::where('external_id', 'SKU-1')->value('precio'));
        $this->assertFalse((bool) Product::where('external_id', 'SKU-3')->value('activo'));
    }

    public function test_follows_pagination_on_same_host(): void
    {
        Http::fake([
            self::URL.'?page=2' => Http::response(['data' => [['id' => 'B', 'nombre' => 'Dos', 'precio' => 2]]]),
            self::URL => Http::response(['data' => [['id' => 'A', 'nombre' => 'Uno', 'precio' => 1]], 'next' => self::URL.'?page=2']),
        ]);

        $run = app(CatalogSyncService::class)->sync($this->source());

        $this->assertSame(2, $run->created);
    }

    public function test_failed_endpoint_keeps_last_good_catalog_and_alerts(): void
    {
        Notification::fake();
        $admin = User::factory()->admin()->create();
        $source = $this->source();
        Http::fakeSequence(self::URL)->push($this->feed())->push('caído', 503);

        $service = app(CatalogSyncService::class);
        $service->sync($source);
        $run = $service->sync($source->fresh());

        $this->assertSame('failed', $run->status);
        $this->assertSame(3, Product::where('activo', true)->count());
        $this->assertSame(38.5, Product::where('external_id', 'SKU-1')->value('precio'));
        $source->refresh();
        $this->assertSame(1, $source->consecutive_failures);
        $this->assertNotNull($source->last_error);
        Notification::assertSentTo($admin, SystemAlert::class, fn ($n) => $n->payload['alert_type'] === 'catalog_sync_failed');
    }

    public function test_empty_or_invalid_feed_does_not_wipe_catalog(): void
    {
        $source = $this->source();
        Http::fakeSequence(self::URL)
            ->push($this->feed())
            ->push(['data' => []])
            ->push(['data' => [['nombre' => 'sin id'], ['id' => 'X'], ['id' => 'Y', 'nombre' => 'Y', 'precio' => 'gratis']]]);

        $service = app(CatalogSyncService::class);
        $service->sync($source);
        $this->assertSame('failed', $service->sync($source->fresh())->status);
        $this->assertSame('failed', $service->sync($source->fresh())->status);

        $this->assertSame(3, Product::where('activo', true)->count());
    }

    public function test_private_hosts_are_blocked_by_default(): void
    {
        Http::fake();
        $run = app(CatalogSyncService::class)->sync($this->source(['url' => 'http://127.0.0.1/catalogo']));

        $this->assertSame('failed', $run->status);
        Http::assertNothingSent();
    }

    public function test_ai_offers_external_products_with_price_and_stock(): void
    {
        Http::fake([self::URL => Http::response($this->feed())]);
        app(CatalogSyncService::class)->sync($this->source());
        DeliveryZone::create(['zone_name' => 'Este', 'districts' => ['SJL'], 'cost' => 5, 'estimated_time' => 'Hoy', 'is_active' => true]);

        $toolbox = app(AiToolbox::class);
        $ctx = new TurnContext($this->conversation());

        $found = $toolbox->execute('buscar_productos', ['consulta' => 'cuy'], $ctx);
        $json = json_encode($found, JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString('Cuy entero', $json);
        $this->assertStringContainsString('38.5', $json);
        $this->assertStringContainsString('"stock":12', $json);
        $this->assertStringContainsString('Agotado', $json);

        $cuy = Product::where('external_id', 'SKU-1')->first();
        $tooMany = $toolbox->quote([['product_id' => $cuy->id, 'cantidad' => 13]], 'SJL');
        $this->assertStringContainsString('Solo hay 12', $tooMany['error']);

        $soldOut = Product::where('external_id', 'SKU-2')->first();
        $this->assertStringContainsString('agotado', $toolbox->quote([['product_id' => $soldOut->id, 'cantidad' => 1]], 'SJL')['error']);

        $ok = $toolbox->quote([['product_id' => $cuy->id, 'cantidad' => 2]], 'SJL');
        $this->assertArrayNotHasKey('error', $ok);
    }

    // --- Webhook ---------------------------------------------------------

    private function signedPost(CatalogSource $source, array $payload, ?string $secret = null, ?int $ts = null)
    {
        $body = json_encode($payload);
        $ts ??= time();
        $sig = 'sha256='.hash_hmac('sha256', $ts.'.'.$body, $secret ?? $source->webhook_secret);

        return $this->call('POST', route('webhooks.catalog', $source), [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_CATALOG_TIMESTAMP' => (string) $ts,
            'HTTP_X_CATALOG_SIGNATURE' => $sig,
        ], $body);
    }

    public function test_webhook_rejects_bad_or_old_signatures(): void
    {
        $source = $this->source();

        $this->signedPost($source, ['event' => 'catalog.updated'], 'otro-secreto')->assertStatus(401);
        $this->signedPost($source, ['event' => 'catalog.updated'], null, time() - 600)->assertStatus(401);
        $this->postJson(route('webhooks.catalog', $source), ['event' => 'catalog.updated'])->assertStatus(401);
    }

    public function test_webhook_upsert_delete_and_full_sync(): void
    {
        Bus::fake([SyncCatalogJob::class]);
        $source = $this->source();

        $this->signedPost($source, ['event' => 'products.upsert', 'items' => [
            ['id' => 'W1', 'nombre' => 'Cuy al horno', 'precio' => 55, 'stock' => 4],
        ]])->assertOk()->assertJson(['created' => 1]);
        $this->assertSame(4.0, Product::where('external_id', 'W1')->value('stock'));

        $this->signedPost($source, ['event' => 'products.delete', 'ids' => ['W1']])->assertOk()->assertJson(['deactivated' => 1]);
        $this->assertFalse((bool) Product::where('external_id', 'W1')->value('activo'));

        $this->signedPost($source, ['event' => 'catalog.updated'])->assertStatus(202);
        Bus::assertDispatched(SyncCatalogJob::class);

        $this->signedPost($source, ['event' => 'otro'])->assertStatus(422);
    }

    public function test_webhook_for_paused_source_is_not_found(): void
    {
        $source = $this->source(['is_active' => false]);

        $this->signedPost($source, ['event' => 'catalog.updated'])->assertNotFound();
    }

    // --- Panel -------------------------------------------------------------

    public function test_external_products_are_read_only(): void
    {
        $admin = User::factory()->admin()->create();
        $product = Product::create(['nombre' => 'Externo', 'unidad' => 'unidad', 'precio' => 10, 'activo' => true,
            'catalog_source_id' => $this->source()->id, 'external_id' => 'E1']);

        $this->actingAs($admin)->put(route('admin.products.update', $product), ['nombre' => 'X', 'unidad' => 'unidad', 'precio' => 1])->assertForbidden();
        $this->actingAs($admin)->delete(route('admin.products.destroy', $product))->assertForbidden();
        $this->assertSame('Externo', $product->fresh()->nombre);
    }

    public function test_only_admin_manages_catalog(): void
    {
        $this->actingAs(User::factory()->role('Supervisor')->create())->get(route('catalog.index'))->assertForbidden();
        $this->actingAs(User::factory()->admin()->create())->get(route('catalog.index'))->assertOk();
    }

    public function test_admin_creates_source_keeps_secret_and_tests_it(): void
    {
        $admin = User::factory()->admin()->create();
        $payload = [
            'name' => 'Tienda', 'url' => self::URL, 'auth_type' => 'header', 'auth_header' => 'X-Api-Key',
            'auth_secret' => 'clave-1', 'items_path' => 'data', 'sync_minutes' => 60, 'is_active' => true,
            'field_map' => ['external_id' => 'id', 'nombre' => 'nombre', 'precio' => 'precio', 'stock' => ''],
        ];

        $this->actingAs($admin)->post(route('catalog.sources.store'), $payload)->assertSessionHasNoErrors();
        $source = CatalogSource::firstOrFail();
        $this->assertSame('clave-1', $source->auth_secret);
        $this->assertSame('', $source->mapping()['stock'], 'un campo vacío significa «no usar»');

        $this->actingAs($admin)->put(route('catalog.sources.update', $source), ['auth_secret' => ''] + $payload)->assertSessionHasNoErrors();
        $this->assertSame('clave-1', $source->fresh()->auth_secret);

        $this->actingAs($admin)->post(route('catalog.sources.store'), ['url' => 'http://10.0.0.5/x'] + $payload)->assertSessionHasErrors('url');
        $this->actingAs($admin)->post(route('catalog.sources.store'), ['field_map' => ['nombre' => 'n']] + $payload)->assertSessionHasErrors('field_map.external_id');

        Http::fake([self::URL => Http::response($this->feed())]);
        $this->actingAs($admin)->postJson(route('catalog.sources.test', $source))
            ->assertOk()->assertJson(['ok' => true, 'received' => 3, 'valid' => 3]);
        Http::assertSent(fn (Request $r) => $r->hasHeader('X-Api-Key', 'clave-1'));
        $this->assertSame(0, Product::count(), 'la prueba no guarda nada');
    }

    public function test_scheduler_command_queues_due_sources_only(): void
    {
        Bus::fake([SyncCatalogJob::class]);
        $this->source(['name' => 'Vencida']);
        $this->source(['name' => 'Al día', 'last_synced_at' => now()]);
        $this->source(['name' => 'Manual', 'sync_minutes' => 0]);

        $this->artisan('catalog:sync')->assertSuccessful();

        Bus::assertDispatchedTimes(SyncCatalogJob::class, 1);
    }

    // --- Fuentes de información -------------------------------------------

    public function test_info_source_is_cached_and_limited(): void
    {
        config(['catalog.info.max_calls_per_turn' => 2]);
        $url = 'http://93.184.216.34/api/pedidos/{consulta}';
        InfoSource::create(['name' => 'estado_pedido', 'description' => 'Estado de un pedido web', 'url' => $url,
            'auth_type' => 'none', 'needs_query' => true, 'cache_minutes' => 10, 'max_chars' => 3000, 'is_active' => true]);
        Http::fake(['93.184.216.34/api/pedidos/*' => Http::response(['pedido' => '1024', 'estado' => 'En camino'])]);

        $toolbox = app(AiToolbox::class);
        $names = collect(AiToolbox::definitions())->pluck('name');
        $this->assertContains('consultar_fuente', $names);

        $ctx = new TurnContext($this->conversation());
        $first = $toolbox->execute('consultar_fuente', ['fuente' => 'estado_pedido', 'consulta' => '1024'], $ctx);
        $this->assertSame('En camino', $first['datos']['estado']);
        $toolbox->execute('consultar_fuente', ['fuente' => 'estado_pedido', 'consulta' => '1024'], $ctx);
        Http::assertSentCount(1);

        $third = $toolbox->execute('consultar_fuente', ['fuente' => 'estado_pedido', 'consulta' => '1024'], $ctx);
        $this->assertArrayHasKey('error', $third);

        $missing = $toolbox->execute('consultar_fuente', ['fuente' => 'estado_pedido'], new TurnContext(null));
        $this->assertArrayHasKey('error', $missing);
    }

    public function test_info_source_failure_tells_ai_not_to_invent(): void
    {
        InfoSource::create(['name' => 'horarios', 'description' => 'Horarios', 'url' => 'http://93.184.216.34/horarios',
            'auth_type' => 'none', 'needs_query' => false, 'cache_minutes' => 0, 'max_chars' => 3000, 'is_active' => true]);
        Http::fake(['*' => Http::response('error', 500)]);

        $result = app(AiToolbox::class)->execute('consultar_fuente', ['fuente' => 'horarios'], new TurnContext(null));

        $this->assertStringContainsString('no inventes', $result['error']);
        $this->assertNotNull(InfoSource::first()->last_error);
    }

    public function test_no_info_tool_without_active_sources(): void
    {
        $this->assertNotContains('consultar_fuente', collect(AiToolbox::definitions())->pluck('name'));
    }
}
