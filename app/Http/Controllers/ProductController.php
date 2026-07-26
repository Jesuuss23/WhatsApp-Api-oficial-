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
        $products = Product::orderBy('nombre')->get();
        return Inertia::render('Products/Index', [
            'products' => $products,
        ]);
    }

    // API de búsqueda (ya existente)
    public function search(Request $request)
    {
        $q = $request->query('q');
        $products = Product::where('activo', true)
            ->where(function ($query) use ($q) {
                $query->where('nombre', 'like', "%{$q}%")
                      ->orWhere('descripcion', 'like', "%{$q}%");
            })
            ->limit(20)
            ->get(['id', 'nombre', 'unidad', 'precio']);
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
        $product->delete();
        return back()->with('success', 'Producto eliminado.');
    }
}