<?php

namespace App\Http\Controllers\Catalog;

use App\Http\Controllers\Controller;
use App\Jobs\SyncCatalogJob;
use App\Models\CatalogSource;
use App\Services\Catalog\CatalogSyncService;
use Illuminate\Http\Request;

/**
 * El otro sistema avisa aquí cuando cambia su catálogo. Cada aviso va firmado
 * con HMAC-SHA256 (ver docs/contrato-catalogo.md).
 */
class CatalogWebhookController extends Controller
{
    public const MAX_ITEMS = 500;

    public function __invoke(Request $request, CatalogSource $source, CatalogSyncService $sync)
    {
        abort_unless($source->is_active && filled($source->webhook_secret), 404);

        $timestamp = (string) $request->header('X-Catalog-Timestamp', '');
        $signature = (string) $request->header('X-Catalog-Signature', '');
        $expected = 'sha256='.hash_hmac('sha256', $timestamp.'.'.$request->getContent(), $source->webhook_secret);

        if (! ctype_digit($timestamp) || abs(time() - (int) $timestamp) > 300 || ! hash_equals($expected, $signature)) {
            return response()->json(['ok' => false, 'error' => 'Firma inválida o vencida.'], 401);
        }

        $payload = $request->json()->all();
        $event = $payload['event'] ?? null;

        switch ($event) {
            case 'catalog.updated':
                SyncCatalogJob::dispatch($source->id, 'webhook');

                return response()->json(['ok' => true, 'queued' => true], 202);

            case 'products.upsert':
                $items = $payload['items'] ?? null;
                if (! is_array($items) || ! array_is_list($items) || count($items) > self::MAX_ITEMS) {
                    return response()->json(['ok' => false, 'error' => 'items debe ser una lista de hasta '.self::MAX_ITEMS.' productos.'], 422);
                }
                $result = $sync->upsertFromWebhook($source, $items);

                return response()->json(['ok' => true] + $result->only(['received', 'created', 'updated', 'skipped']));

            case 'products.delete':
                $ids = $payload['ids'] ?? null;
                if (! is_array($ids) || count($ids) > self::MAX_ITEMS) {
                    return response()->json(['ok' => false, 'error' => 'ids debe ser una lista de hasta '.self::MAX_ITEMS.' IDs.'], 422);
                }
                $result = $sync->deactivateFromWebhook($source, $ids);

                return response()->json(['ok' => true, 'deactivated' => $result->deactivated]);

            default:
                return response()->json(['ok' => false, 'error' => 'Evento desconocido. Usa catalog.updated, products.upsert o products.delete.'], 422);
        }
    }
}
