<?php

namespace App\Http\Controllers\Catalog;

use App\Http\Controllers\Controller;
use App\Models\InfoSource;
use App\Services\Catalog\InfoSourceService;
use App\Support\Audit;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/** Fuentes de información que la IA puede consultar durante la conversación. */
class InfoSourceController extends Controller
{
    public function store(Request $request)
    {
        $source = InfoSource::create($this->validated($request));
        Audit::log('info_source.created', $source, ['name' => $source->name]);

        return back()->with('success', 'Fuente de información guardada.');
    }

    public function update(Request $request, InfoSource $infoSource)
    {
        $infoSource->update($this->validated($request, $infoSource));
        Audit::log('info_source.updated', $infoSource, ['name' => $infoSource->name]);

        return back()->with('success', 'Fuente de información actualizada.');
    }

    public function destroy(InfoSource $infoSource)
    {
        Audit::log('info_source.deleted', $infoSource, ['name' => $infoSource->name]);
        $infoSource->delete();

        return back()->with('success', 'Fuente de información eliminada.');
    }

    /** Prueba la fuente sin caché y devuelve lo que vería la IA. */
    public function test(Request $request, InfoSource $infoSource, InfoSourceService $service)
    {
        $query = $request->validate(['consulta' => ['nullable', 'string', 'max:100']])['consulta'] ?? null;

        try {
            $result = $service->fetch($infoSource, $query, useCache: false);

            return response()->json(['ok' => true, 'content' => $result['content']]);
        } catch (RuntimeException $e) {
            return response()->json(['ok' => false, 'message' => $e->getMessage()], 422);
        }
    }

    private function validated(Request $request, ?InfoSource $source = null): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:60', 'regex:/^[a-z0-9_]+$/', Rule::unique('info_sources', 'name')->ignore($source?->id)],
            'description' => ['required', 'string', 'max:500'],
            'url' => ['required', 'string', 'max:2048'],
            'auth_type' => ['required', Rule::in(['none', 'bearer', 'header'])],
            'auth_header' => ['nullable', 'required_if:auth_type,header', 'string', 'max:100', 'regex:/^[A-Za-z0-9-]+$/'],
            'auth_secret' => ['nullable', 'string', 'max:2000'],
            'needs_query' => ['required', 'boolean'],
            'cache_minutes' => ['required', 'integer', 'min:0', 'max:1440'],
            'max_chars' => ['required', 'integer', 'min:200', 'max:20000'],
            'is_active' => ['required', 'boolean'],
        ], [
            'name.regex' => 'Usa minúsculas, números y guiones bajos (ej.: estado_pedido).',
            'auth_header.regex' => 'El nombre de la cabecera solo admite letras, números y guiones.',
        ]);

        CatalogSourceController::checkUrl($data['url'], 'url');

        if ($data['auth_type'] === 'none') {
            $data['auth_header'] = null;
            $data['auth_secret'] = null;
        } elseif (blank($data['auth_secret'] ?? null)) {
            unset($data['auth_secret']);
            if (! $source?->auth_secret) {
                throw ValidationException::withMessages(['auth_secret' => 'Falta el token o la clave.']);
            }
        }

        return $data;
    }
}
