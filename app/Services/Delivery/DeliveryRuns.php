<?php

namespace App\Services\Delivery;

use App\Models\DeliveryRun;
use App\Models\Order;
use Illuminate\Support\Carbon;

/**
 * Cierre de salidas: una salida en ruta termina cuando ya no le quedan paradas
 * activas, sea porque se entregaron, quedaron «No entregado» o se cancelaron.
 */
class DeliveryRuns
{
    /** Llamar dentro de una transacción. Devuelve true si la salida se cerró. */
    public function closeIfFinished(?int $runId, ?Carbon $at = null): bool
    {
        if (! $runId) {
            return false;
        }

        $run = DeliveryRun::whereKey($runId)->lockForUpdate()->first();
        if (! $run || $run->status !== DeliveryRun::IN_ROUTE) {
            return false;
        }

        $activeStopsRemain = Order::where('delivery_run_id', $runId)->whereIn('status', DeliveryRoute::ACTIVE)->exists();
        if ($activeStopsRemain) {
            return false;
        }

        $run->update([
            'status' => DeliveryRun::COMPLETED,
            'completed_at' => $at ?? now(),
            'last_lat' => null,
            'last_lng' => null,
            'last_accuracy' => null,
            'last_location_at' => null,
        ]);

        return true;
    }
}
