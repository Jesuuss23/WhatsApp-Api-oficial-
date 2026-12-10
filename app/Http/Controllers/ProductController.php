<?php

namespace App\Http\Controllers;

use App\Models\Product;
use Illuminate\Http\Request;
use Inertia\Inertia;

class ProductController extends Controller
{
    // Vista de administración (tabla)
    public function index()
    {
        $products = Product::with('catalogSource:id,name')->orderBy('nombre')->get();
        return Inertia::render('Products/Index', [
            'products' => $products,
            'units' => collect(Product::UNITS)->map(fn ($label, $value) => compact('value', 'label'))->values(),
            'states' => collect(Product::STATES)->map(fn ($label, $value) => compact('value', 'label'))->values(),
            'categories' => Product::whereNotNull('categoria')->where('categoria', '!=', '')->distinct()->orderBy('categoria')->pluck('categoria'),
        ]);
    }

    // API de búsqueda (ya existente)
    public function search(Request $request)
    {
        $q = $request->query('q');
        $products = Product::available()
            ->where(function ($query) use ($q) {
                $query->where('nombre', 'like', "%{$q}%")
                      ->orWhere('sku', 'like', "%{$q}%")
                      ->orWhere('descripcion', 'like', "%{$q}%");
            })
            ->limit(20)
            ->get(['id', 'sku', 'nombre', 'presentacion', 'unidad', 'precio', 'stock', 'catalog_source_id']);
        return response()->json($products);
    }

    // Crear producto
    public function store(Request $request)
    {
        Product::create($this->validated($request, null));
        return back()->with('success', 'Producto creado.');
    }

    // Actualizar producto
    public function update(Request $request, Product $product)
    {
        $this->ensureLocal($product);
        $product->update($this->validated($request, $product));
        return back()->with('success', 'Producto actualizado.');
    }

    /**
     * Código SKU obligatorio en productos nuevos (y en los que ya tienen uno);
     * los antiguos sin código se pueden seguir editando.
     */
    private function validated(Request $request, ?Product $product): array
    {
        $request->merge(['sku' => self::cleanSku($request->input('sku'))]);
        if ($request->input('stock') === '') {
            $request->merge(['stock' => null]); // vacío = no se controla stock de este producto
        }
        $skuRequired = ! $product || filled($product->sku);

        return $request->validate([
            'sku'           => [$skuRequired ? 'required' : 'nullable', 'string', 'max:64', \Illuminate\Validation\Rule::unique('products', 'sku')->ignore($product?->id)],
            'categoria'     => 'nullable|string|max:100',
            'nombre'        => 'required|string|max:255',
            'presentacion'  => 'nullable|string|max:60',
            'unidad_medida' => ['required', \Illuminate\Validation\Rule::in(array_keys(Product::UNITS))],
            'precio'        => 'required|numeric|min:0|max:99999999',
            'descripcion'   => 'nullable|string|max:5000',
            'estado'        => ['required', \Illuminate\Validation\Rule::in(array_keys(Product::STATES))],
            // Por kilogramo admite decimales (12,5 kg); las demás unidades, solo enteras.
            'stock'         => ['nullable', 'numeric', 'min:0', 'max:9999999', $request->input('unidad_medida') === 'kg' ? 'decimal:0,3' : 'integer'],
        ], [
            'stock.integer' => 'El stock de esta unidad va en cantidades enteras.',
            'stock.decimal' => 'Usa hasta 3 decimales.',
            'sku.required' => 'Escribe el código SKU.',
            'sku.unique' => 'Ya hay otro producto con ese código SKU.',
        ]);
    }

    /** « ab-12 » → «AB-12»: sin espacios a los lados y en mayúsculas. */
    public static function cleanSku(mixed $sku): ?string
    {
        $sku = mb_strtoupper(trim((string) $sku));

        return $sku === '' ? null : preg_replace('/\s+/', ' ', $sku);
    }

    // Eliminar producto
    public function destroy(Product $product)
    {
        $this->ensureLocal($product);
        $product->delete();
        return back()->with('success', 'Producto eliminado.');
    }

    /** Los productos del catálogo externo se cambian en su sistema de origen. */
    private function ensureLocal(Product $product): void
    {
        abort_if($product->is_external, 403, 'Este producto viene del catálogo externo y solo se puede cambiar allá.');
    }
}
