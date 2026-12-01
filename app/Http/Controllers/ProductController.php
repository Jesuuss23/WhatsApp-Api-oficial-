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
        ]);
    }

    // API de búsqueda (ya existente)
    public function search(Request $request)
    {
        $q = $request->query('q');
        $products = Product::available()
            ->where(function ($query) use ($q) {
                $query->where('nombre', 'like', "%{$q}%")
                      ->orWhere('descripcion', 'like', "%{$q}%");
            })
            ->limit(20)
            ->get(['id', 'nombre', 'unidad', 'precio', 'stock', 'catalog_source_id']);
        return response()->json($products);
    }

    // Crear producto
    public function store(Request $request)
    {
        $validated = $request->validate([
            'nombre'      => 'required|string|max:255',
            'unidad'      => 'required|in:kilo,unidad',
            'precio'      => 'required|numeric|min:0',
            'descripcion' => 'nullable|string',
        ]);

        Product::create($validated);
        return back()->with('success', 'Producto creado.');
    }

    // Actualizar producto
    public function update(Request $request, Product $product)
    {
        $this->ensureLocal($product);
        $validated = $request->validate([
            'nombre'      => 'required|string|max:255',
            'unidad'      => 'required|in:kilo,unidad',
            'precio'      => 'required|numeric|min:0',
            'descripcion' => 'nullable|string',
        ]);

        $product->update($validated);
        return back()->with('success', 'Producto actualizado.');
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
