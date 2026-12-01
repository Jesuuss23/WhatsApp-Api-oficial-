<?php

namespace App\Http\Controllers\Orders;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\OrderSyncSetting;
use App\Services\Orders\OrderFulfillment;
use Illuminate\Http\Request;

/**
 * El otro sistema avisa aquí cómo va un pedido. Va firmado con el mismo
 * secreto que los pedidos de ida (ver docs/contrato-pedidos.md).
 */
class OrderStatusWebhookController extends Controller
{
    public function __invoke(Request $request, OrderFulfillment $fulfillment)
    {
        $settings = OrderSyncSetting::current();
        abort_unless($settings->is_active, 404);

        $timestamp = (string) $request->header('X-Crm-Timestamp', '');
        $signature = (string) $request->header('X-Crm-Signature', '');
        if (! ctype_digit($timestamp) || abs(time() - (int) $timestamp) > 300
            || ! hash_equals($settings->sign($timestamp, $request->getContent()), $signature)) {
            return response()->json(['ok' => false, 'error' => 'Firma inválida o vencida.'], 401);
        }

        $payload = $request->json()->all();
        if (($payload['event'] ?? null) !== 'order.status') {
            return response()->json(['ok' => false, 'error' => 'Evento desconocido. Usa order.status.'], 422);
        }

        $status = is_string($payload['status'] ?? null) ? strtolower(trim($payload['status'])) : null;
        if (! array_key_exists((string) $status, OrderFulfillment::STATUSES)) {
            return response()->json(['ok' => false, 'error' => 'status debe ser uno de: '.implode(', ', array_keys(OrderFulfillment::STATUSES)).'.'], 422);
        }

        $note = isset($payload['note']) && is_scalar($payload['note']) ? trim((string) $payload['note']) : null;
        $externalId = isset($payload['external_id']) && is_scalar($payload['external_id']) ? trim((string) $payload['external_id']) : null;

        $order = null;
        if (isset($payload['order_id']) && is_numeric($payload['order_id'])) {
            $order = Order::find((int) $payload['order_id']);
        } elseif (filled($externalId)) {
            $order = Order::where('external_ref', $externalId)->first();
        }
        if (! $order) {
            return response()->json(['ok' => false, 'error' => 'Pedido no encontrado. Envía order_id (el número de este sistema) o el external_id que respondiste al recibirlo.'], 404);
        }
        if ($externalId !== null && $order->external_ref && $order->external_ref !== $externalId && isset($payload['order_id'])) {
            return response()->json(['ok' => false, 'error' => 'external_id no coincide con el que ya tiene este pedido.'], 409);
        }

        $changed = $fulfillment->update($order, $status, $note !== '' ? $note : null, $externalId ?: null);

        return response()->json(['ok' => true, 'order_id' => $order->id, 'status' => $status, 'changed' => $changed]);
    }
}
