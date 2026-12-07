<?php

namespace App\Services\Catalog;

use App\Models\CatalogSource;
use App\Models\CatalogSync;
use App\Models\Product;
use App\Services\Alerts\AlertService;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Trae los productos del otro sistema y los guarda como productos externos.
 * Si algo sale mal (endpoint caído, JSON roto, catálogo vacío) no se toca
 * nada: se mantiene el último catálogo bueno y se avisa al equipo.
 */
class CatalogSyncService
{
    public function __construct(private AlertService $alerts) {}

    /** Sincronización completa. Devuelve el registro del historial. */
    public function sync(CatalogSource $source, string $trigger = 'manual'): CatalogSync
    {
        $lock = Cache::lock("catalog-sync:{$source->id}", 300);
        if (! $lock->get()) {
            return $this->record($source, $trigger, 'failed', [], 'Ya hay una sincronización en curso.', 0, alert: false);
        }

        $started = microtime(true);
        try {
            $raw = $this->fetchAll($source);
            [$items, $skipped] = $this->normalizeAll($source, $raw);

            if ($raw === []) {
                throw new RuntimeException('El endpoint devolvió un catálogo vacío. Se mantiene el catálogo anterior.');
            }
            if ($items === []) {
                throw new RuntimeException('Ningún producto tiene los campos obligatorios (ID, nombre y precio). Revisa el mapeo de campos.');
            }
            if ($skipped / count($raw) > (float) config('catalog.max_invalid_ratio')) {
                throw new RuntimeException("{$skipped} de ".count($raw).' productos vienen con errores. Se mantiene el catálogo anterior.');
            }

            $stats = $this->apply($source, $items, full: true);
            $stats['received'] = count($raw);
            $stats['skipped'] = $skipped;

            return $this->record($source, $trigger, 'ok', $stats, null, $this->ms($started));
        } catch (RuntimeException $e) {
            return $this->record($source, $trigger, 'failed', [], $e->getMessage(), $this->ms($started));
        } catch (\Throwable $e) {
            report($e);

            return $this->record($source, $trigger, 'failed', [], 'Error inesperado: '.Str::limit($e->getMessage(), 200), $this->ms($started));
        } finally {
            $lock->release();
        }
    }

    /**
     * Vista previa sin guardar: los primeros productos ya mapeados y los
     * errores encontrados, para revisar la configuración antes de activarla.
     */
    public function preview(CatalogSource $source): array
    {
        $raw = $this->fetchAll($source, maxPages: 1);
        [$items, $skipped, $errors] = $this->normalizeAll($source, $raw, collectErrors: true);

        return [
            'received' => count($raw),
            'valid' => count($items),
            'skipped' => $skipped,
            'errors' => array_slice($errors, 0, 5),
            'sample_raw' => $raw[0] ?? null,
            'items' => array_slice(array_values($items), 0, 5),
        ];
    }

    /** Cambios que el otro sistema envía por webhook (sin desactivar el resto). */
    public function upsertFromWebhook(CatalogSource $source, array $rawItems): CatalogSync
    {
        $started = microtime(true);
        [$items, $skipped] = $this->normalizeAll($source, $rawItems);
        $stats = $this->apply($source, $items, full: false);
        $stats['received'] = count($rawItems);
        $stats['skipped'] = $skipped;

        return $this->record($source, 'webhook', 'ok', $stats, null, $this->ms($started), touchSync: false);
    }

    public function deactivateFromWebhook(CatalogSource $source, array $ids): CatalogSync
    {
        $ids = array_values(array_filter(array_map(fn ($id) => is_scalar($id) ? Str::limit((string) $id, 100, '') : null, $ids)));
        $count = Product::where('catalog_source_id', $source->id)->whereIn('external_id', $ids)->where('activo', true)
            ->update(['activo' => false, 'estado' => 'inactivo', 'synced_at' => now()]);

        return $this->record($source, 'webhook', 'ok', ['received' => count($ids), 'deactivated' => $count], null, 0, touchSync: false);
    }

    // ------------------------------------------------------------------

    /** @return array<int, mixed> */
    private function fetchAll(CatalogSource $source, ?int $maxPages = null): array
    {
        $request = RemoteJson::request($source->auth_type, $source->auth_header, $source->auth_secret, (int) config('catalog.timeout'));
        $maxPages ??= (int) config('catalog.max_pages');
        $maxItems = (int) config('catalog.max_items');
        $host = parse_url($source->url, PHP_URL_HOST);

        $url = $source->url;
        $items = [];
        $seen = [];

        for ($page = 1; $url && $page <= $maxPages; $page++) {
            $seen[$url] = true;
            $json = RemoteJson::get($request, $url, (int) config('catalog.max_bytes'))['json'];
            $list = RemoteJson::pluck($json, $source->items_path);

            if (! is_array($list) || ($list !== [] && ! array_is_list($list))) {
                $where = $source->items_path ? "en \"{$source->items_path}\"" : 'en la raíz de la respuesta';
                throw new RuntimeException("No se encontró una lista de productos {$where}.");
            }

            array_push($items, ...$list);
            if (count($items) > $maxItems) {
                throw new RuntimeException("El catálogo supera el máximo de {$maxItems} productos.");
            }

            // Paginación opcional: "next", "next_page_url" o "links.next".
            $next = is_array($json) ? (Arr::get($json, 'next') ?? Arr::get($json, 'next_page_url') ?? Arr::get($json, 'links.next')) : null;
            $url = is_string($next) && $next !== '' && parse_url($next, PHP_URL_HOST) === $host && ! isset($seen[$next]) ? $next : null;
        }

        return $items;
    }

    /** @return array{0: array<string, array>, 1: int, 2?: array} */
    private function normalizeAll(CatalogSource $source, array $raw, bool $collectErrors = false): array
    {
        $map = $source->mapping();
        $items = [];
        $skipped = 0;
        $errors = [];

        foreach ($raw as $i => $row) {
            $result = is_array($row) ? $this->normalize($row, $map) : 'no es un objeto';
            if (is_string($result)) {
                $skipped++;
                if ($collectErrors) {
                    $errors[] = 'Producto '.($i + 1).": {$result}";
                }

                continue;
            }
            $items[$result['external_id']] = $result; // si se repite el ID, gana el último
        }

        return $collectErrors ? [$items, $skipped, $errors] : [$items, $skipped];
    }

    /** @return array|string el producto listo o el motivo por el que se descarta */
    public function normalize(array $row, array $map): array|string
    {
        $get = fn (string $field) => $map[$field] === '' ? null : data_get($row, $map[$field]);

        $id = $get('external_id');
        if (! is_scalar($id) || trim((string) $id) === '') {
            return "falta el ID ({$map['external_id']})";
        }
        $name = $get('nombre');
        if (! is_scalar($name) || trim((string) $name) === '') {
            return "falta el nombre ({$map['nombre']})";
        }
        $price = self::number($get('precio'));
        if ($price === null || $price < 0) {
            return "precio inválido ({$map['precio']})";
        }

        $rawStock = $get('stock');
        $stock = $rawStock === null || $rawStock === '' ? null : self::number($rawStock);
        if ($rawStock !== null && $rawStock !== '' && ($stock === null || $stock < 0)) {
            return "stock inválido ({$map['stock']})";
        }

        $unit = Str::lower(trim((string) ($get('unidad') ?? '')));
        $image = $get('imagen_url');
        $active = $get('activo');

        return [
            'external_id' => Str::limit(trim((string) $id), 100, ''),
            'nombre' => Str::limit(trim((string) $name), 255, ''),
            'precio' => round($price, 2),
            'stock' => $stock === null ? null : round($stock, 3),
            'unidad' => in_array($unit, ['kilo', 'kg', 'kilos', 'kilogramo', 'kilogramos'], true) ? 'kilo' : 'unidad',
            'categoria' => is_scalar($get('categoria')) ? Str::limit(trim((string) $get('categoria')), 100, '') ?: null : null,
            'imagen_url' => is_string($image) && preg_match('#^https?://#i', $image) ? Str::limit($image, 2048, '') : null,
            'descripcion' => is_scalar($get('descripcion')) ? Str::limit(trim((string) $get('descripcion')), 2000, '') ?: null : null,
            'activo' => $active === null ? true : filter_var($active, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE) ?? true,
        ];
    }

    private static function number(mixed $value): ?float
    {
        if (is_int($value) || is_float($value)) {
            return (float) $value;
        }
        if (is_string($value)) {
            $clean = str_replace([' ', 'S/', 's/'], '', trim($value));
            // "1.234,50" o "12,50" → formato con punto decimal
            if (str_contains($clean, ',')) {
                $clean = str_contains($clean, '.') ? str_replace('.', '', $clean) : $clean;
                $clean = str_replace(',', '.', $clean);
            }

            return is_numeric($clean) ? (float) $clean : null;
        }

        return null;
    }

    /** @return array{created: int, updated: int, deactivated: int} */
    private function apply(CatalogSource $source, array $items, bool $full): array
    {
        return DB::transaction(function () use ($source, $items, $full) {
            $now = now();
            $created = $updated = $deactivated = 0;
            $existing = Product::where('catalog_source_id', $source->id)->get()->keyBy('external_id');

            foreach ($items as $externalId => $data) {
                $product = $existing->get($externalId) ?? new Product(['catalog_source_id' => $source->id, 'external_id' => $externalId]);
                $product->fill($data);
                if (! $product->exists) {
                    $product->synced_at = $now;
                    $product->save();
                    $created++;
                } elseif ($product->isDirty()) {
                    $product->synced_at = $now;
                    $product->save();
                    $updated++;
                }
            }

            if ($full) {
                $deactivated = Product::where('catalog_source_id', $source->id)
                    ->whereNotIn('external_id', array_map('strval', array_keys($items)))
                    ->where('activo', true)
                    ->update(['activo' => false, 'estado' => 'inactivo', 'synced_at' => $now]);
            }

            return compact('created', 'updated', 'deactivated');
        });
    }

    private function record(CatalogSource $source, string $trigger, string $status, array $stats, ?string $error, int $ms, bool $alert = true, bool $touchSync = true): CatalogSync
    {
        $sync = CatalogSync::create($stats + [
            'catalog_source_id' => $source->id,
            'trigger' => $trigger,
            'status' => $status,
            'error' => $error,
            'duration_ms' => $ms,
        ]);

        if ($status === 'ok') {
            $fill = [
                'last_success_at' => now(),
                'last_error' => null,
                'consecutive_failures' => 0,
                'last_count' => Product::where('catalog_source_id', $source->id)->where('activo', true)->count(),
            ];
            if ($touchSync) {
                $fill['last_synced_at'] = now();
            }
            $source->forceFill($fill)->save();
        } elseif ($alert) {
            $source->forceFill([
                'last_synced_at' => now(),
                'last_error' => $error,
                'consecutive_failures' => $source->consecutive_failures + 1,
            ])->save();

            $this->alerts->send(
                'catalog_sync_failed',
                "No se pudo sincronizar el catálogo «{$source->name}»",
                $error.' Los productos se mantienen como en la última sincronización correcta'
                    .($source->last_success_at ? ' (del '.$source->last_success_at->timezone('America/Lima')->format('d/m/Y H:i').').' : '.'),
                ['url' => route('catalog.index', [], false), 'throttle_key' => (string) $source->id, 'throttle_minutes' => 180],
            );
        }

        return $sync;
    }

    private function ms(float $started): int
    {
        return (int) round((microtime(true) - $started) * 1000);
    }
}
