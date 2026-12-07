<?php

namespace App\Http\Controllers\Catalog;

use App\Http\Controllers\Controller;
use App\Models\CatalogSource;
use App\Models\CatalogSync;
use App\Models\InfoSource;
use App\Services\Catalog\CatalogSyncService;
use App\Support\Audit;
use App\Support\OutboundUrl;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use RuntimeException;

/**
 * Administración del catálogo externo y de las fuentes de información de la IA.
 */
class CatalogSourceController extends Controller
{
    public function index()
    {
        $fmt = fn ($date) => $date?->timezone('America/Lima')->format('d/m/Y H:i');

        $sources = CatalogSource::withCount([
            'products',
            'products as active_products_count' => fn ($q) => $q->where('activo', true),
        ])->orderBy('name')->get()->map(fn (CatalogSource $s) => [
            'id' => $s->id,
            'name' => $s->name,
            'url' => $s->url,
            'auth_type' => $s->auth_type,
            'auth_header' => $s->auth_header,
            'has_secret' => filled($s->auth_secret),
            'items_path' => $s->items_path,
            'field_map' => $s->mapping(),
            'sync_minutes' => $s->sync_minutes,
            'is_active' => $s->is_active,
            'last_synced_at' => $fmt($s->last_synced_at),
            'last_success_at' => $fmt($s->last_success_at),
            'last_error' => $s->last_error,
            'last_count' => $s->last_count,
            'consecutive_failures' => $s->consecutive_failures,
            'products_count' => $s->products_count,
            'active_products_count' => $s->active_products_count,
            'webhook_url' => route('webhooks.catalog', $s),
        ]);

        $syncs = CatalogSync::with('source:id,name')->latest('id')->limit(20)->get()->map(fn (CatalogSync $s) => [
            'id' => $s->id,
            'source' => $s->source?->name,
            'trigger' => $s->trigger,
            'status' => $s->status,
            'received' => $s->received,
            'created' => $s->created,
            'updated' => $s->updated,
            'deactivated' => $s->deactivated,
            'skipped' => $s->skipped,
            'error' => $s->error,
            'duration_ms' => $s->duration_ms,
            'created_at' => $fmt($s->created_at),
        ]);

        $infoSources = InfoSource::orderBy('name')->get()->map(fn (InfoSource $s) => [
            'id' => $s->id,
            'name' => $s->name,
            'description' => $s->description,
            'url' => $s->url,
            'auth_type' => $s->auth_type,
            'auth_header' => $s->auth_header,
            'has_secret' => filled($s->auth_secret),
            'needs_query' => $s->needs_query,
            'cache_minutes' => $s->cache_minutes,
            'max_chars' => $s->max_chars,
            'is_active' => $s->is_active,
            'last_used_at' => $fmt($s->last_used_at),
            'last_error' => $s->last_error,
        ]);

        return Inertia::render('Catalog/Index', [
            'sources' => $sources,
            'syncs' => $syncs,
            'infoSources' => $infoSources,
            'fields' => CatalogSource::FIELDS,
            'allowPrivate' => (bool) config('catalog.allow_private_hosts'),
        ]);
    }

    public function store(Request $request)
    {
        $source = CatalogSource::create($this->validated($request));
        Audit::log('catalog.created', $source, ['name' => $source->name]);

        return back()->with('success', 'Catálogo externo guardado. Prueba la conexión y luego sincroniza.');
    }

    public function update(Request $request, CatalogSource $source)
    {
        $source->update($this->validated($request, $source));
        Audit::log('catalog.updated', $source, ['name' => $source->name]);

        return back()->with('success', 'Catálogo externo actualizado.');
    }

    /** Se quita la conexión; los productos quedan como propios e inactivos para no romper pedidos antiguos. */
    public function destroy(CatalogSource $source)
    {
        $source->products()->update(['activo' => false, 'estado' => 'inactivo']);
        Audit::log('catalog.deleted', $source, ['name' => $source->name]);
        $source->delete();

        return back()->with('success', 'Conexión eliminada. Sus productos quedaron inactivos.');
    }

    public function test(CatalogSource $source, CatalogSyncService $service)
    {
        try {
            return response()->json(['ok' => true] + $service->preview($source));
        } catch (RuntimeException $e) {
            return response()->json(['ok' => false, 'message' => $e->getMessage()], 422);
        }
    }

    public function sync(CatalogSource $source, CatalogSyncService $service)
    {
        $run = $service->sync($source, 'manual');

        return $run->status === 'ok'
            ? back()->with('success', "Sincronizado: {$run->created} nuevos, {$run->updated} actualizados, {$run->deactivated} desactivados.")
            : back()->with('error', 'No se pudo sincronizar: '.$run->error);
    }

    public function rotateWebhook(CatalogSource $source)
    {
        $source->forceFill(['webhook_secret' => Str::random(40)])->save();
        Audit::log('catalog.webhook_rotated', $source);

        return back()->with('success', 'Se generó un nuevo secreto. Actualízalo en el otro sistema.');
    }

    /** El secreto del webhook se muestra solo a pedido, para copiarlo al otro sistema. */
    public function revealWebhook(CatalogSource $source)
    {
        Audit::log('catalog.webhook_revealed', $source);

        return response()->json(['secret' => $source->webhook_secret]);
    }

    private function validated(Request $request, ?CatalogSource $source = null): array
    {
        $fields = array_keys(CatalogSource::FIELDS);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'url' => ['required', 'string', 'max:2048'],
            'auth_type' => ['required', Rule::in(['none', 'bearer', 'header'])],
            'auth_header' => ['nullable', 'required_if:auth_type,header', 'string', 'max:100', 'regex:/^[A-Za-z0-9-]+$/'],
            'auth_secret' => ['nullable', 'string', 'max:2000'],
            'items_path' => ['nullable', 'string', 'max:100', 'regex:/^[A-Za-z0-9_.-]*$/'],
            'field_map' => ['required', 'array'],
            'field_map.*' => ['nullable', 'string', 'max:100'],
            'sync_minutes' => ['required', 'integer', Rule::in([0, 15, 30, 60, 180, 360, 720, 1440])],
            'is_active' => ['required', 'boolean'],
        ], [
            'auth_header.regex' => 'El nombre de la cabecera solo admite letras, números y guiones.',
            'items_path.regex' => 'La ruta solo admite letras, números, puntos y guiones bajos (ej.: data.items).',
        ]);

        self::checkUrl($data['url'], 'url');

        $map = array_intersect_key($data['field_map'], array_flip($fields));
        foreach (CatalogSource::FIELDS as $key => $field) {
            if ($field['required'] && blank($map[$key] ?? null)) {
                throw \Illuminate\Validation\ValidationException::withMessages(["field_map.{$key}" => "Indica qué campo del JSON es «{$field['label']}»."]);
            }
        }
        $data['field_map'] = array_map(fn ($v) => filled($v) ? trim($v) : null, $map);

        if ($data['auth_type'] === 'none') {
            $data['auth_header'] = null;
            $data['auth_secret'] = null;
        } elseif (blank($data['auth_secret'] ?? null)) {
            unset($data['auth_secret']);
            if (! $source?->auth_secret) {
                throw \Illuminate\Validation\ValidationException::withMessages(['auth_secret' => 'Falta el token o la clave.']);
            }
        }

        return $data;
    }

    public static function checkUrl(string $url, string $field): void
    {
        $check = str_replace('{consulta}', 'x', $url);
        if ($problem = OutboundUrl::problem($check, (bool) config('catalog.allow_private_hosts'))) {
            throw \Illuminate\Validation\ValidationException::withMessages([$field => $problem]);
        }
    }
}
