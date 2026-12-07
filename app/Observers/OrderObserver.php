<?php

namespace App\Observers;

use App\Models\Order;
use App\Services\Alerts\AlertService;
use App\Services\Flows\FlowTriggers;
use App\Services\Messaging\CampaignService;
use App\Services\Messaging\CustomerNotifier;
use App\Services\Orders\OrderSync;
use App\Services\Orders\StockService;
use Illuminate\Contracts\Events\ShouldHandleEventsAfterCommit;

class OrderObserver implements ShouldHandleEventsAfterCommit
{
    public function __construct(protected AlertService $alerts) {}

    public function created(Order $order): void
    {
        $this->alerts->send(
            'order_created',
            "Pedido #{$order->id} · {$order->client_name}",
            'Total S/ '.number_format((float) $order->total, 2).($order->district ? " · {$order->district}" : ''),
            [
                'url' => $order->conversation_id ? route('chat.show', $order->conversation_id, false) : null,
                'data' => ['order_id' => $order->id, 'conversation_id' => $order->conversation_id],
            ],
        );

        CampaignService::attributeOrder($order);
        app(OrderSync::class)->orderCreated($order);
        app(\App\Services\Integrations\Webhooks::class)->orderCreated($order);
    }

    /** Cambio de estado o pago confirmado: flujos, stock, envío al otro sistema y aviso al cliente. */
    public function updated(Order $order): void
    {
        $statusChanged = $order->wasChanged('status');

        if ($order->wasChanged('repartidor_id') && $order->repartidor_id) {
            \App\Support\PushEvents::deliveryAssigned($order);
        }

        if ($order->wasChanged(['status', 'paid_at'])) {
            app(FlowTriggers::class)->orderChanged($order);
        }

        if ($statusChanged && $order->status === 'cancelado' && $order->delivery_run_id) {
            $this->leaveRun($order);
        }

        if ($statusChanged) {
            app(StockService::class)->statusChanged($order);
            app(OrderSync::class)->orderStatusChanged($order);
            app(CustomerNotifier::class)->orderStatusChanged($order);
            app(\App\Services\Integrations\Webhooks::class)->orderStatusChanged($order);
        }
    }

    /**
     * Pedido cancelado dentro de una salida: si aún no salió, se retira de ella;
     * si ya está en ruta y era la última parada, la salida se cierra.
     */
    private function leaveRun(Order $order): void
    {
        $run = \App\Models\DeliveryRun::find($order->delivery_run_id);
        if ($run?->status === \App\Models\DeliveryRun::PLANNED) {
            $order->forceFill(['delivery_run_id' => null, 'delivery_window_start' => null, 'delivery_window_end' => null, 'route_position' => null])->saveQuietly();
        } elseif ($run?->status === \App\Models\DeliveryRun::IN_ROUTE) {
            \Illuminate\Support\Facades\DB::transaction(fn () => app(\App\Services\Delivery\DeliveryRuns::class)->closeIfFinished($run->id));
        }
    }
}
