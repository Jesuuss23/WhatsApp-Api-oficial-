<?php

namespace App\Services\Orders;

use App\Models\ContactNote;
use App\Models\Order;
use App\Services\Alerts\AlertService;
use App\Services\Messaging\CustomerNotifier;

/**
 * Avance del pedido que informa el otro sistema (preparando, listo,
 * despachado, cancelado). No cambia el estado del pedido aquí: se muestra en
 * el chat, se avisa al cliente (plan 10) y, si lo cancelan allá, al equipo.
 */
class OrderFulfillment
{
    public const STATUSES = [
        'recibido' => 'Recibido en tu sistema',
        'preparando' => 'Preparando',
        'listo' => 'Listo para despacho',
        'despachado' => 'Despachado',
        'cancelado' => 'Cancelado en tu sistema',
    ];

    public function __construct(private AlertService $alerts, private CustomerNotifier $notifier) {}

    /** @return bool true si el estado cambió */
    public function update(Order $order, string $status, ?string $note = null, ?string $externalId = null): bool
    {
        $changed = $order->fulfillment_status !== $status;

        $order->fulfillment_status = $status;
        if ($changed) {
            $order->fulfillment_at = now();
            $order->fulfillment_note = $note !== null ? mb_substr($note, 0, 255) : null;
        } elseif ($note !== null) {
            $order->fulfillment_note = mb_substr($note, 0, 255);
        }
        if (! $order->external_ref && filled($externalId)) {
            $order->external_ref = mb_substr($externalId, 0, 100);
        }

        // Sin eventos: el observador del pedido es para cambios de estado propios.
        Order::withoutEvents(fn () => $order->save());

        if (! $changed) {
            return false;
        }

        if ($order->contact_id) {
            ContactNote::create([
                'contact_id' => $order->contact_id,
                'user_id' => null,
                'body' => "Pedido #{$order->id}: ".self::STATUSES[$status].($note ? " · {$note}" : '').' (informado por tu otro sistema)',
            ]);
        }

        $this->notifier->fulfillmentChanged($order);

        if ($status === 'cancelado' && ! in_array($order->status, StockService::RELEASE_STATUSES, true)) {
            $this->alerts->send(
                'order_external_cancelled',
                "Tu otro sistema canceló el pedido #{$order->id}",
                ($order->client_name ?: 'Cliente').($note ? " · {$note}" : '').'. Revisa y avisa al cliente; el pedido sigue abierto aquí.',
                [
                    'url' => $order->conversation_id ? route('chat.show', $order->conversation_id, false) : null,
                    'data' => ['order_id' => $order->id, 'conversation_id' => $order->conversation_id],
                ],
            );
        }

        return true;
    }
}
