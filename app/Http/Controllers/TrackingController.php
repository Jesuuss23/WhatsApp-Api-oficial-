<?php

namespace App\Http\Controllers;

use App\Models\DeliveryRun;
use App\Models\DeliverySetting;
use App\Models\Order;
use App\Services\Delivery\DeliveryRoute;
use Inertia\Inertia;

/**
 * Página pública de seguimiento del pedido (enlace privado que vence).
 * Muestra solo el estado y la hora estimada de este pedido: nunca otros
 * pedidos, la ruta ni la ubicación exacta del repartidor.
 */
class TrackingController extends Controller
{
    public function show(string $token, DeliveryRoute $routes)
    {
        $order = Order::with(['deliveryRun', 'repartidor:id,name,nombre'])->where('tracking_token', $token)->first();
        abort_unless($order, 404);

        $closedAt = match ($order->status) {
            'entregado' => $order->delivered_at,
            'no_entregado' => $order->failed_at,
            'cancelado', 'rechazado' => $order->updated_at,
            default => null,
        };
        $expired = $closedAt && $closedAt->lessThan(now()->subHours(Order::TRACKING_HOURS_AFTER));

        $eta = null;
        $run = $order->deliveryRun;
        if (! $expired && $order->status === 'en_ruta' && ! $order->arrived_at && $run?->status === DeliveryRun::IN_ROUTE) {
            $estimate = $routes->estimateRun($run, $run->orders()->get(), DeliverySetting::current())[$order->id] ?? null;
            if ($estimate) {
                // Rango de llegada, no una hora exacta.
                $at = \Illuminate\Support\Carbon::parse($estimate['estimated_at'])->timezone('America/Lima');
                $eta = ['from' => $at->copy()->subMinutes(10)->format('H:i'), 'to' => $at->copy()->addMinutes(20)->format('H:i')];
            }
        }

        $step = match (true) {
            $order->status === 'entregado' => 'entregado',
            $order->status === 'no_entregado' => 'no_entregado',
            in_array($order->status, ['cancelado', 'rechazado'], true) => 'cancelado',
            $order->status === 'en_ruta' && $order->arrived_at !== null => 'llego',
            $order->status === 'en_ruta' => 'en_ruta',
            default => 'confirmado',
        };

        return Inertia::render('Tracking/Show', [
            'business' => config('app.name'),
            'expired' => $expired,
            'order' => $expired ? ['id' => $order->id] : [
                'id' => $order->id,
                'client' => \Illuminate\Support\Str::of((string) $order->client_name)->explode(' ')->first(),
                'district' => $order->district,
                'step' => $step,
                'eta' => $eta,
                'window' => $order->delivery_window_start && $order->delivery_window_end
                    ? substr((string) $order->delivery_window_start, 0, 5).'–'.substr((string) $order->delivery_window_end, 0, 5)
                    : null,
                'date' => $run?->delivery_date?->format('d/m'),
                'courier' => $order->repartidor ? \Illuminate\Support\Str::of((string) ($order->repartidor->nombre ?: $order->repartidor->name))->explode(' ')->first() : null,
                'arrived_at' => $order->arrived_at?->timezone('America/Lima')->format('H:i'),
                'delivered_at' => $order->delivered_at?->timezone('America/Lima')->format('d/m H:i'),
                'failure' => $order->status === 'no_entregado' ? (Order::FAILURE_REASONS[$order->failure_reason] ?? null) : null,
                'total' => (float) $order->total,
                'pays_on_delivery' => $order->paysOnDelivery(),
            ],
        ])->toResponse(request())->header('X-Robots-Tag', 'noindex, nofollow');
    }
}
