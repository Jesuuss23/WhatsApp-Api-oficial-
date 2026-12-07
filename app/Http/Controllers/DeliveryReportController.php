<?php

namespace App\Http\Controllers;

use App\Models\DeliveryRun;
use App\Models\Order;
use App\Services\Delivery\CashBook;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Inertia\Inertia;

/**
 * Hoja de ruta imprimible de una salida y métricas del reparto.
 */
class DeliveryReportController extends Controller
{
    private const TIMEZONE = 'America/Lima';

    /** Días máximos que abarca un reporte de métricas. */
    public const MAX_DAYS = 92;

    public function manifest(DeliveryRun $run)
    {
        $run->load(['courier:id,name,nombre', 'orders.paymentMethod:id,type,title']);

        $orders = $run->orders->sortBy([
            ['route_position', 'asc'],
            ['id', 'asc'],
        ])->values();

        $rows = $orders->values()->map(function (Order $order, int $i) {
            $collect = $order->paysOnDelivery() ? (float) $order->total : 0.0;
            $collected = $order->status === 'entregado' && $order->paysOnDelivery() ? (float) ($order->cash_collected ?? 0) : null;

            return [
                'position' => $i + 1,
                'id' => $order->id,
                'client_name' => $order->client_name,
                'phone' => $order->phone,
                'address' => $order->address,
                'district' => $order->district,
                'reference' => $order->reference,
                'details' => $order->order_details,
                'window' => $order->delivery_window_start
                    ? substr((string) $order->delivery_window_start, 0, 5).'–'.substr((string) $order->delivery_window_end, 0, 5)
                    : null,
                'payment' => $order->paymentMethod?->title,
                'total' => (float) $order->total,
                'to_collect' => $collect,
                'collected' => $collected,
                'status' => $order->status,
                'failure_reason' => $order->failure_reason ? (Order::FAILURE_REASONS[$order->failure_reason] ?? $order->failure_reason) : null,
                'precise' => in_array($order->location_source, Order::PRECISE_SOURCES, true),
            ];
        });

        $toCollect = round($rows->sum('to_collect'), 2);
        $collected = round($rows->sum(fn ($r) => $r['collected'] ?? 0), 2);
        $collectDelivered = round($rows->filter(fn ($r) => $r['status'] === 'entregado')->sum('to_collect'), 2);

        return Inertia::render('Delivery/Manifest', [
            'run' => [
                'id' => $run->id,
                'name' => $run->name,
                'date' => $run->delivery_date->format('Y-m-d'),
                'departure_time' => substr((string) $run->departure_time, 0, 5),
                'status' => $run->status,
                'courier' => $run->courier ? ($run->courier->nombre ?: $run->courier->name) : null,
            ],
            'orders' => $rows,
            'totals' => [
                'orders' => $rows->count(),
                'delivered' => $rows->where('status', 'entregado')->count(),
                'failed' => $rows->whereIn('status', ['no_entregado', 'cancelado'])->count(),
                'to_collect' => $toCollect,
                'collected' => $collected,
                // Diferencia solo sobre lo ya entregado: lo pendiente aún no se debía cobrar.
                'difference' => round($collected - $collectDelivered, 2),
            ],
            'generatedAt' => now(self::TIMEZONE)->format('d/m/Y H:i'),
        ]);
    }

    public function metrics(Request $request)
    {
        $data = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
        ]);

        $today = now(self::TIMEZONE)->format('Y-m-d');
        $to = $data['to'] ?? $today;
        $from = $data['from'] ?? Carbon::parse($to, self::TIMEZONE)->subDays(6)->format('Y-m-d');
        if ($from > $to) {
            [$from, $to] = [$to, $from];
        }
        if (Carbon::parse($from)->diffInDays(Carbon::parse($to)) >= self::MAX_DAYS) {
            $from = Carbon::parse($to)->subDays(self::MAX_DAYS - 1)->format('Y-m-d');
        }

        [$start] = CashBook::range($from);
        [, $end] = CashBook::range($to);

        $delivered = Order::with(['paymentMethod:id,type', 'deliveryRun:id,delivery_date', 'repartidor:id,name,nombre'])
            ->where('status', 'entregado')
            ->whereBetween('delivered_at', [$start, $end])
            ->get();

        // Pedidos cuyo último intento falló en el rango: siguen «No entregado» o se devolvieron (cancelados).
        $failed = Order::with('repartidor:id,name,nombre')
            ->whereIn('status', ['no_entregado', 'cancelado'])
            ->whereNotNull('failure_reason')
            ->whereBetween('failed_at', [$start, $end])
            ->get();

        $summary = $this->summarize($delivered, $failed);

        $reasons = collect(Order::FAILURE_REASONS)
            ->map(fn ($label, $key) => [
                'key' => $key,
                'label' => $label,
                'pending' => $failed->where('failure_reason', $key)->where('status', 'no_entregado')->count(),
                'returned' => $failed->where('failure_reason', $key)->where('status', 'cancelado')->count(),
            ])
            ->filter(fn ($r) => $r['pending'] + $r['returned'] > 0)
            ->values();

        $couriers = $delivered->concat($failed)
            ->groupBy(fn (Order $o) => $o->repartidor_id ?? 0)
            ->map(function (Collection $orders, $id) use ($delivered, $failed) {
                $first = $orders->first(fn (Order $o) => $o->repartidor) ?? $orders->first();

                return [
                    'id' => (int) $id,
                    'name' => $first->repartidor ? ($first->repartidor->nombre ?: $first->repartidor->name) : 'Sin repartidor',
                ] + $this->summarize(
                    $delivered->filter(fn (Order $o) => (int) $o->repartidor_id === (int) $id),
                    $failed->filter(fn (Order $o) => (int) $o->repartidor_id === (int) $id),
                );
            })
            ->sortByDesc('delivered')
            ->values();

        return Inertia::render('Delivery/Metrics', [
            'from' => $from,
            'to' => $to,
            'today' => $today,
            'maxDays' => self::MAX_DAYS,
            'summary' => $summary,
            'reasons' => $reasons,
            'couriers' => $couriers,
        ]);
    }

    /** Indicadores de un grupo de entregas y fallos. */
    private function summarize(Collection $delivered, Collection $failed): array
    {
        $withWindow = $delivered->filter(fn (Order $o) => $o->delivery_window_end !== null);
        $onTime = $withWindow->filter(fn (Order $o) => $this->onTime($o))->count();
        $cash = $delivered->filter(fn (Order $o) => $o->paysOnDelivery());
        $short = round($cash->sum(fn (Order $o) => max(0, (float) $o->total - (float) ($o->cash_collected ?? 0))), 2);
        $count = $delivered->count();

        return [
            'delivered' => $count,
            'failed' => $failed->where('status', 'no_entregado')->count(),
            'returned' => $failed->where('status', 'cancelado')->count(),
            'with_window' => $withWindow->count(),
            'on_time' => $onTime,
            'on_time_rate' => self::rate($onTime, $withWindow->count()),
            'first_attempt' => $delivered->where('delivery_attempts', 0)->count(),
            'first_attempt_rate' => self::rate($delivered->where('delivery_attempts', 0)->count(), $count),
            'imprecise' => $delivered->reject(fn (Order $o) => in_array($o->location_source, Order::PRECISE_SOURCES, true))->count(),
            'imprecise_rate' => self::rate($delivered->reject(fn (Order $o) => in_array($o->location_source, Order::PRECISE_SOURCES, true))->count(), $count),
            'without_photo' => $delivered->whereNull('delivery_evidence_photo')->count(),
            'cash_expected' => round((float) $cash->sum('total'), 2),
            'cash_short' => $short,
            'cash_short_orders' => $cash->filter(fn (Order $o) => (float) $o->total - (float) ($o->cash_collected ?? 0) > 0.009)->count(),
        ];
    }

    /** ¿Se entregó antes del fin de la franja, el día de la salida? */
    private function onTime(Order $order): bool
    {
        $at = $order->delivered_at?->copy()->timezone(self::TIMEZONE);
        if (! $at) {
            return false;
        }
        $day = $order->deliveryRun?->delivery_date?->format('Y-m-d') ?? $at->format('Y-m-d');
        $limit = Carbon::parse($day.' '.substr((string) $order->delivery_window_end, 0, 5), self::TIMEZONE)->endOfMinute();

        return $at->lessThanOrEqualTo($limit);
    }

    private static function rate(int $part, int $total): ?float
    {
        return $total > 0 ? round($part * 100 / $total, 1) : null;
    }
}
