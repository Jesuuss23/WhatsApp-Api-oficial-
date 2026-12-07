<?php

namespace Tests\Feature\Catalog;

use App\Models\AiSetting;
use App\Models\Product;
use App\Models\ProductImport;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

/** Importar productos desde Excel con ayuda de la IA, eligiendo qué filas entran. */
class ProductImportTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->admin()->create();
    }

    private function xlsx(array $rows, string $name = 'productos.xlsx'): UploadedFile
    {
        $book = new Spreadsheet;
        $book->getActiveSheet()->fromArray($rows);
        $path = tempnam(sys_get_temp_dir(), 'imp').'.xlsx';
        (new Xlsx($book))->save($path);

        return new UploadedFile($path, $name, 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);
    }

    private function analyze(UploadedFile $file)
    {
        return $this->actingAs($this->admin)->post(route('admin.products.import.analyze'), ['file' => $file], ['Accept' => 'application/json']);
    }

    public function test_columns_are_recognized_by_their_titles_without_ai(): void
    {
        $file = $this->xlsx([
            ['Lista de precios diciembre'],
            [],
            ['Código', 'Categoría', 'Producto', 'Peso', 'U.M.', 'Precio (S/)', 'Detalle', 'Estado'],
            ['cuy-001', 'Carnes', 'Cuy entero', '800 g', 'Und.', 45, 'Pelado', 'Sí'],
            ['POL-01', 'Carnes', 'Pollo', '', 'Kilos', '12,50', '', ''],
        ]);

        $res = $this->analyze($file)->assertOk();

        $res->assertJsonPath('ai.used', false);
        $this->assertSame(['sku' => 0, 'categoria' => 1, 'nombre' => 2, 'presentacion' => 3, 'unidad_medida' => 4, 'precio' => 5, 'descripcion' => 6, 'estado' => 7], $res->json('mapping'));
        $res->assertJsonPath('rows.0.n', 4)
            ->assertJsonPath('rows.0.action', 'create')
            ->assertJsonPath('rows.0.data.sku', 'CUY-001')
            ->assertJsonPath('rows.0.data.unidad_medida', 'unidad')
            ->assertJsonPath('rows.0.data.estado', 'activo')
            ->assertJsonPath('rows.1.data.unidad_medida', 'kg')
            ->assertJsonPath('rows.1.data.precio', 12.5)
            ->assertJsonPath('totals.create', 2);
    }

    public function test_the_ai_picks_columns_and_translates_unknown_values(): void
    {
        AiSetting::current()->update(['provider' => 'openai', 'api_key' => 'sk-test']);
        Http::fake(['api.openai.com/*' => Http::response(['choices' => [['message' => ['content' => json_encode([
            'columnas' => ['sku' => 2, 'categoria' => null, 'nombre' => 0, 'presentacion' => null, 'unidad_medida' => 3, 'precio' => 1, 'descripcion' => null, 'estado' => null],
            'unidades' => ['Atado' => 'paquete'],
            'notas' => 'El precio parece incluir IGV.',
        ])]]], 'usage' => ['prompt_tokens' => 100, 'completion_tokens' => 50]])]);

        $res = $this->analyze($this->xlsx([
            ['Artículo', 'P. Venta', 'Item ID', 'Se vende por'],
            ['Huacatay', 2, 'H-1', 'Atado'],
        ]))->assertOk();

        $res->assertJsonPath('ai.used', true)
            ->assertJsonPath('ai.notes', 'El precio parece incluir IGV.')
            ->assertJsonPath('mapping.sku', 2)
            ->assertJsonPath('mapping.nombre', 0)
            ->assertJsonPath('rows.0.data.unidad_medida', 'paquete')
            ->assertJsonPath('rows.0.action', 'create');
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'api.openai.com') && str_contains(json_encode($r->data()), 'Item ID'));
    }

    public function test_rows_with_problems_are_flagged_and_only_the_chosen_ones_are_saved(): void
    {
        Product::create(['sku' => 'CUY-001', 'nombre' => 'Cuy antiguo', 'unidad_medida' => 'unidad', 'precio' => 40, 'presentacion' => '700 g']);
        $res = $this->analyze($this->xlsx([
            ['SKU', 'Producto', 'Unidad', 'Precio'],
            ['CUY-001', 'Cuy entero', 'unidad', 45],   // 0: actualiza
            ['', 'Sin código', 'unidad', 10],          // 1: error
            ['PAP-1', 'Papa amarilla', 'kg', 'gratis'], // 2: error de precio
            ['PAP-2', 'Papa blanca', 'saco', 3],       // 3: unidad no reconocida
            ['CAM-1', 'Camote', 'kg', 2.5],            // 4: nuevo
            ['CAM-1', 'Camote repetido', 'kg', 2.5],   // 5: repetido
            ['OCA-1', 'Oca', 'kg', 4],                 // 6: nuevo pero no se marca
        ]))->assertOk();

        $rows = collect($res->json('rows'))->keyBy('index');
        $this->assertSame('update', $rows[0]['action']);
        $this->assertEquals(['nombre' => 'Cuy antiguo', 'precio' => 40], $rows[0]['current']);
        $this->assertSame(['Falta el código SKU.'], $rows[1]['errors']);
        $this->assertSame(['Precio «gratis» no válido.'], $rows[2]['errors']);
        $this->assertSame(['Unidad «saco» no reconocida.'], $rows[3]['errors']);
        $this->assertSame('create', $rows[4]['action']);
        $this->assertSame(['SKU repetido en el archivo (fila 6).'], $rows[5]['errors']);

        $import = ProductImport::sole();
        $this->actingAs($this->admin)->postJson(route('admin.products.import.confirm', $import), [
            'mapping' => $res->json('mapping'), 'update_existing' => true, 'selected' => [0, 2, 4],
        ])->assertOk();

        $import->refresh();
        $this->assertSame('done', $import->status);
        $this->assertSame(1, $import->report['created']);
        $this->assertSame(1, $import->report['updated']);
        $this->assertEquals([['fila' => 4, 'sku' => 'PAP-1', 'nombre' => 'Papa amarilla', 'motivo' => 'Precio «gratis» no válido.']], $import->report['rejected']);
        $this->assertSame(['CAM-1', 'CUY-001'], Product::orderBy('sku')->pluck('sku')->all());
        $cuy = Product::where('sku', 'CUY-001')->sole();
        $this->assertSame('Cuy entero', $cuy->nombre);
        $this->assertSame(45.0, $cuy->precio);
        $this->assertSame('700 g', $cuy->presentacion, 'una celda vacía no borra lo que ya tenía');
        $this->assertSame('kilo', Product::where('sku', 'CAM-1')->sole()->unidad);

        // Una importación confirmada no se vuelve a usar.
        $this->actingAs($this->admin)->postJson(route('admin.products.import.confirm', $import), ['mapping' => $res->json('mapping'), 'selected' => [6]])->assertStatus(409);
    }

    public function test_changing_columns_and_options_reviews_the_rows_again(): void
    {
        Product::create(['sku' => 'A-1', 'nombre' => 'Existente', 'unidad_medida' => 'unidad', 'precio' => 1]);
        $res = $this->analyze($this->xlsx([
            ['SKU', 'Nombre', 'Costo', 'Precio'],
            ['A-1', 'Existente', 1, 2],
            ['B-1', 'Nuevo', 3, 5],
        ]))->assertOk();
        $import = ProductImport::sole();
        $mapping = $res->json('mapping');
        $this->assertSame(3, $mapping['precio']);
        $this->assertNull($mapping['unidad_medida']);

        // Sin columna de unidad se usa la elegida para todos; sin actualizar, el existente se omite.
        $this->actingAs($this->admin)->postJson(route('admin.products.import.preview', $import), ['mapping' => $mapping, 'unidad_medida' => 'caja', 'update_existing' => false])->assertOk()
            ->assertJsonPath('rows.0.action', 'skip')
            ->assertJsonPath('rows.1.data.unidad_medida', 'caja');

        // Una columna no puede ir a dos campos.
        $this->actingAs($this->admin)->postJson(route('admin.products.import.preview', $import), ['mapping' => ['sku' => 0, 'nombre' => 0]])->assertStatus(422);
    }

    public function test_unreadable_files_are_explained(): void
    {
        $this->analyze(UploadedFile::fake()->create('foto.png', 10, 'image/png'))->assertStatus(422)->assertJsonValidationErrors('file');
        $this->analyze($this->xlsx([['Solo una columna'], ['x']]))->assertStatus(422)->assertJsonPath('message', 'No se encontró la fila de títulos. La primera fila debe tener los nombres de las columnas (SKU, Producto, Precio…).');

        $asesor = User::factory()->role('Asesor')->create();
        $this->actingAs($asesor)->get(route('admin.products.import'))->assertForbidden();
        $this->actingAs($this->admin)->get(route('admin.products.import'))->assertOk()->assertInertia(fn ($page) => $page->component('Products/Import')->has('fields', 8));
    }
}
