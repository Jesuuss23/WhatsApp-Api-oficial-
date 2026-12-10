<?php

namespace Tests\Feature\Catalog;

use App\Models\Product;
use App\Models\User;
use App\Services\Ai\AiToolbox;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Ficha del producto: SKU, categoría, presentación, unidad de medida y estado. */
class ProductFieldsTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->admin()->create();
    }

    private function payload(array $overrides = []): array
    {
        return $overrides + [
            'sku' => ' cuy-001 ', 'categoria' => 'Carnes', 'nombre' => 'Cuy entero', 'presentacion' => '1 unidad (800 g aprox.)',
            'unidad_medida' => 'unidad', 'precio' => 45, 'descripcion' => 'Pelado y limpio', 'estado' => 'activo',
        ];
    }

    public function test_a_new_product_needs_a_unique_sku_and_saves_every_field(): void
    {
        $this->actingAs($this->admin)->post(route('admin.products.store'), $this->payload(['sku' => '']))->assertSessionHasErrors('sku');

        $this->actingAs($this->admin)->post(route('admin.products.store'), $this->payload())->assertSessionHasNoErrors();
        $product = Product::sole();
        $this->assertSame('CUY-001', $product->sku);
        $this->assertSame('Carnes', $product->categoria);
        $this->assertSame('1 unidad (800 g aprox.)', $product->presentacion);
        $this->assertSame('unidad', $product->unidad_medida);
        $this->assertSame('unidad', $product->unidad);
        $this->assertTrue($product->activo);

        $this->actingAs($this->admin)->post(route('admin.products.store'), $this->payload(['sku' => 'Cuy-001', 'nombre' => 'Otro']))
            ->assertSessionHasErrors(['sku' => 'Ya hay otro producto con ese código SKU.']);
    }

    public function test_kilograms_sell_by_weight_and_other_units_by_whole_quantities(): void
    {
        $this->actingAs($this->admin)->post(route('admin.products.store'), $this->payload(['sku' => 'POL-1', 'unidad_medida' => 'kg']))->assertSessionHasNoErrors();
        $this->assertSame('kilo', Product::sole()->unidad);

        Product::sole()->update(['unidad_medida' => 'caja']);
        $this->assertSame('unidad', Product::sole()->unidad);
    }

    public function test_stock_is_set_from_the_form_with_decimals_only_by_kilogram(): void
    {
        $this->actingAs($this->admin)->post(route('admin.products.store'), $this->payload(['sku' => 'ACE-1', 'unidad_medida' => 'kg', 'stock' => 12.5]))->assertSessionHasNoErrors();
        $product = Product::sole();
        $this->assertSame(12.5, $product->stock);

        $this->actingAs($this->admin)->put(route('admin.products.update', $product), $this->payload(['sku' => 'ACE-1', 'unidad_medida' => 'unidad', 'stock' => 3.5]))
            ->assertSessionHasErrors(['stock' => 'El stock de esta unidad va en cantidades enteras.']);
        $this->actingAs($this->admin)->put(route('admin.products.update', $product), $this->payload(['sku' => 'ACE-1', 'stock' => -1]))->assertSessionHasErrors('stock');

        $this->actingAs($this->admin)->put(route('admin.products.update', $product), $this->payload(['sku' => 'ACE-1', 'stock' => 40]))->assertSessionHasNoErrors();
        $this->assertSame(40.0, $product->fresh()->stock);

        // Vacío deja de controlar el stock; si el formulario no lo manda, no se toca.
        $this->actingAs($this->admin)->put(route('admin.products.update', $product), $this->payload(['sku' => 'ACE-1', 'nombre' => 'Aceite']))->assertSessionHasNoErrors();
        $this->assertSame(40.0, $product->fresh()->stock);
        $this->actingAs($this->admin)->put(route('admin.products.update', $product), $this->payload(['sku' => 'ACE-1', 'stock' => '']))->assertSessionHasNoErrors();
        $this->assertNull($product->fresh()->stock);
    }

    public function test_old_products_without_sku_can_still_be_edited(): void
    {
        $old = Product::create(['nombre' => 'Antiguo', 'unidad' => 'kilo', 'precio' => 10, 'activo' => true]);
        $this->assertSame('kg', $old->fresh()->unidad_medida);
        $this->assertSame('activo', $old->fresh()->estado);

        $this->actingAs($this->admin)->put(route('admin.products.update', $old), $this->payload(['sku' => '', 'nombre' => 'Antiguo', 'unidad_medida' => 'kg']))->assertSessionHasNoErrors();
        $this->assertNull($old->fresh()->sku);

        // Una vez con código, ya no se puede dejar sin él.
        $old->update(['sku' => 'ANT-1']);
        $this->actingAs($this->admin)->put(route('admin.products.update', $old), $this->payload(['sku' => '']))->assertSessionHasErrors('sku');
        $this->actingAs($this->admin)->put(route('admin.products.update', $old), $this->payload(['sku' => 'ANT-1']))->assertSessionHasNoErrors();
    }

    public function test_sold_out_products_are_shown_but_not_sold_and_inactive_ones_are_hidden(): void
    {
        $sold = Product::create(['sku' => 'A', 'nombre' => 'Cuy agotado', 'unidad_medida' => 'unidad', 'precio' => 45, 'estado' => 'agotado']);
        $off = Product::create(['sku' => 'B', 'nombre' => 'Cuy oculto', 'unidad_medida' => 'unidad', 'precio' => 45, 'estado' => 'inactivo']);
        $this->assertTrue($sold->fresh()->activo);
        $this->assertFalse($off->fresh()->activo);

        $this->actingAs($this->admin)->getJson(route('api.products.search', ['q' => 'cuy']))->assertOk()->assertJsonCount(0);

        $tools = app(AiToolbox::class);
        $found = $this->invoke($tools, 'searchProducts', ['cuy']);
        $this->assertCount(1, $found['productos']);
        $this->assertFalse($found['productos'][0]['disponible']);

        // Desactivar por el catálogo externo deja el estado en «inactivo».
        $sold->update(['activo' => false]);
        $this->assertSame('inactivo', $sold->fresh()->estado);
        $sold->update(['activo' => true]);
        $this->assertSame('activo', $sold->fresh()->estado);
    }

    public function test_the_page_lists_units_states_and_categories(): void
    {
        Product::create(['sku' => 'A', 'nombre' => 'Cuy', 'categoria' => 'Carnes', 'unidad_medida' => 'unidad', 'precio' => 45]);

        $this->actingAs($this->admin)->get(route('admin.products.index'))->assertOk()
            ->assertInertia(fn ($page) => $page->has('units', 6)->has('states', 3)->where('categories', ['Carnes'])->where('products.0.sku', 'A'));
    }

    private function invoke(object $object, string $method, array $args): mixed
    {
        $ref = new \ReflectionMethod($object, $method);

        return $ref->invokeArgs($object, $args);
    }
}
