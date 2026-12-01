<?php

namespace App\Observers;

use App\Models\Order;
use App\Services\Alerts\AlertService;
use App\Services\Flows\FlowTriggers;
use App\Services\Messaging\CampaignService;
use App\Services\Messaging\CustomerNotifier;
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
    }

    /** Cambio de estado o pago confirmado: puede iniciar flujos y avisar al cliente. */
    public function updated(Order $order): void
    {
        $statusChanged = $order->wasChanged('status');

        if ($order->wasChanged(['status', 'paid_at'])) {
            app(FlowTriggers::class)->orderChanged($order);
        }

        if ($statusChanged) {
            app(CustomerNotifier::class)->orderStatusChanged($order);
        }
    }
}
