<?php

namespace App\Http\Controllers;

use App\Models\IaSection;
use App\Models\IaResource;
use App\Models\Product;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Illuminate\Support\Facades\Storage;

class IaSectionController extends Controller
{
    public function index()
    {
        $sections = IaSection::with(['products', 'resources'])->orderBy('name')->get();
        $products = Product::orderBy('nombre')->get();
        $resources = IaResource::with('sections')->orderBy('name')->get();

        return Inertia::render('IaSections/Index', [
            'sections'  => $sections,
            'products'  => $products,
            'resources' => $resources,
        ]);
    }

    // Secciones
    public function storeSection(Request $request)
    {
        $validated = $request->validate([
            'name'        => 'required|string|max:255',
            'description' => 'nullable|string',
        ]);
        $validated['slug'] = \Str::slug($validated['name']);
        IaSection::create($validated);
        return back()->with('success', 'Sección creada.');
    }

    public function updateSection(Request $request, IaSection $section)
    {
        $validated = $request->validate([
            'name'        => 'required|string|max:255',
            'description' => 'nullable|string',
        ]);
        $validated['slug'] = \Str::slug($validated['name']);
        $section->update($validated);
        return back()->with('success', 'Sección actualizada.');
    }

    public function destroySection(IaSection $section)
    {
        $section->delete();
        return back()->with('success', 'Sección eliminada.');
    }

    // Asignar productos a sección (con validación de producto único)
    public function assignProducts(Request $request, IaSection $section)
    {
        $request->validate([
            'product_ids'   => 'array',
            'product_ids.*' => 'exists:products,id',
        ]);

        // Verificar que ningún producto ya esté en otra sección
        $alreadyAssigned = Product::whereIn('id', $request->product_ids)
            ->whereHas('iaSections', fn($q) => $q->where('ia_section_id', '!=', $section->id))
            ->pluck('nombre')
            ->toArray();

        if (!empty($alreadyAssigned)) {
            return back()->withErrors([
                'product_ids' => 'Los siguientes productos ya pertenecen a otra sección: ' . implode(', ', $alreadyAssigned)
            ]);
        }

        $section->products()->sync($request->product_ids ?? []);
        return back()->with('success', 'Productos actualizados.');
    }

    // Asignar recurso a sección (reemplaza automáticamente si ya hay uno del mismo tipo)
    public function assignResourceToSection(Request $request, IaSection $section)
    {
        $request->validate([
            'resource_id' => 'required|exists:ia_resources,id',
            'order'       => 'integer|min:1|max:3',
            'is_active'   => 'boolean',
        ]);

        $resource = IaResource::findOrFail($request->resource_id);
        $existing = $section->resources()->where('type', $resource->type)->first();

        if ($existing && $existing->id !== $resource->id) {
            // Reemplazar: eliminar el anterior y añadir el nuevo
            $section->resources()->detach($existing->id);
        }

        $section->resources()->syncWithoutDetaching([
            $resource->id => [
                'order'     => $request->order ?? 0,
                'is_active' => $request->is_active ?? true,
            ]
        ]);

        return back()->with('success', 'Recurso asignado a la sección.');
    }

    // Desasignar recurso de sección
    public function unassignResourceFromSection(IaSection $section, IaResource $resource)
    {
        $section->resources()->detach($resource->id);
        return back()->with('success', 'Recurso desasignado.');
    }

    // CRUD de Recursos
    public function storeResource(Request $request)
    {
        $validated = $request->validate([
            'name'                 => 'required|string|max:255',
            'type'                 => 'required|in:pdf,image,link',
            'path'                 => 'required_unless:type,link|nullable|file|'.\App\Support\Uploads::MIMES.'|max:16384',
            'link'                 => 'required_if:type,link|nullable|url|max:2048',
            'assign_to_section_id' => 'nullable|exists:ia_sections,id',
            'order'                => 'nullable|integer|min:1|max:3',
            'is_active'            => 'boolean',
        ]);

        // Procesar archivo o enlace
        if ($request->type !== 'link' && $request->hasFile('path')) {
            $storedPath = \App\Support\MediaStore::putUpload($request->file('path'), \App\Support\MediaStore::APP, 'ia-resources');
            $validated['path'] = $storedPath;
        } else {
            $validated['path'] = $request->link;
        }

        $resource = IaResource::create($validated);

        // Asignar a sección
        if ($request->filled('assign_to_section_id')) {
            $section = IaSection::find($request->assign_to_section_id);
            if ($section) {
                $existing = $section->resources()->where('type', $resource->type)->first();
                if ($existing) {
                    $section->resources()->detach($existing->id);
                }
                $section->resources()->attach($resource->id, [
                    'order'     => $request->order ?? 1,
                    'is_active' => $request->is_active ?? true,
                ]);
            }
        }

        return back()->with('success', 'Recurso guardado con éxito.');
    }

    public function updateResource(Request $request, IaResource $resource)
    {
        $validated = $request->validate([
            'name'                => 'required|string|max:255',
            'type'                => 'required|in:pdf,image,link',
            'path'                => 'nullable|file|'.\App\Support\Uploads::MIMES.'|max:16384',
            'link'                => 'nullable|url|max:2048',
            'assign_to_section_id'=> 'nullable|exists:ia_sections,id',
            'order'               => 'nullable|integer|min:1|max:3',
            'is_active'           => 'boolean',
        ]);

        $previous = $resource->type !== 'link' ? $resource->path : null;
        if ($request->type !== 'link' && $request->hasFile('path')) {
            $validated['path'] = \App\Support\MediaStore::putUpload($request->file('path'), \App\Support\MediaStore::APP, 'ia-resources');
        } elseif ($request->type === 'link') {
            $validated['path'] = $request->link ?? $resource->path;
        } else {
            $validated['path'] = $resource->path;
        }

        $resource->update($validated);
        if ($previous && $previous !== $resource->path) {
            \App\Support\MediaStore::release($previous);
        }

        // Actualizar asignación de sección si se indicó
        if ($request->filled('assign_to_section_id')) {
            $section = IaSection::find($request->assign_to_section_id);
            if ($section) {
                // Eliminar asignaciones previas del mismo tipo en la sección destino
                $existing = $section->resources()->where('type', $resource->type)->where('ia_resource_id', '!=', $resource->id)->first();
                if ($existing) {
                    $section->resources()->detach($existing->id);
                }
                // Asignar el recurso actual a la sección
                $section->resources()->syncWithoutDetaching([
                    $resource->id => [
                        'order'     => $request->order ?? 0,
                        'is_active' => $request->is_active ?? true,
                    ]
                ]);
            }
        }

        return back()->with('success', 'Recurso actualizado.');
    }

    public function destroyResource(IaResource $resource)
    {
        $resource->delete();
        if ($resource->type !== 'link') {
            \App\Support\MediaStore::release($resource->path);
        }
        return back()->with('success', 'Recurso eliminado.');
    }
}