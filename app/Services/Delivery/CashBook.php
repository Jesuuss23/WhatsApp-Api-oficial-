<?php

namespace App\Services\Delivery;

use App\Models\CashSettlement;
use App\Models\Order;
use App\Models\User;
use App\Services\Alerts\AlertService;
use App\Support\Audit;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Liquidación del día: efectivo que cada repartidor debía cobrar (pedidos con pago
 * en efectivo o contra entrega entregados ese día, hora de Lima), lo que marcó como
 * cobrado en cada entrega y lo que entregó al cerrar caja.
 */
class CashBook
{
    /** @return array{0: Carbon, 1: Carbon} inicio y fin del día de Lima, en la zona horaria con que se guardan las fechas */
    public static function range(string $date): array
    {
        $day = Carbon::parse($date, 'America/Lima')->startOfDay();

        return [$day->copy()->timezone(config('app.timezone')), $day->copy()->endOfDay()->timezone(config('app.timezone'))];
    }

    /** Entregas del repartidor en ese día. */
    public function deliveries(int $repartidorId, string $date): Collection
    {
        [$from, $to] = self::range($date);

        return Order::with('paymentMethod:id,type,title')
            ->where('repartidor_id', $repartidorId)
            ->where('status', 'entregado')
            ->whereBetween('delivered_at', [$from, $to])
            ->orderBy('delivered_at')
            ->get();
    }

    public function summary(int $repartidorId, string $date): array
    {
        $orders = $this->deliveries($repartidorId, $date);
        $cash = $orders->filter(fn (Order $o) => $o->paysOnDelivery());
        $settlement = CashSettlement::with('closer:id,nombre,name')->where('repartidor_id', $repartidorId)->whereDate('date', $date)->first();
        $expected = round((float) $cash->sum('total'), 2);
        $collected = round((float) $cash->sum(fn (Order $o) => $o->cash_collected ?? 0), 2);
        $afterClose = $settlement ? $orders->reject(fn ($o) => in_array($o->id, $settlement->order_ids ?? [], true))->count() : 0;

        return [
            'repartidor_id' => $repartidorId,
            'date' => $date,
            'delivered' => $orders->count(),
            'cash_orders' => $cash->count(),
            'expected' => $expected,
            'collected' => $collected,
            'pending_cash' => round($expected - $collected, 2),
            'orders' => $orders->map(fn (Order $o) => [
                'id' => $o->id,
                'client_name' => $o->client_name,
                'district' => $o->district,
                'total' => $o->total,
                'payment' => $o->paymentMethod?->title,
                'on_delivery' => $o->paysOnDelivery(),
                'cash_collected' => $o->cash_collected,
                'delivered_at' => $o->delivered_at?->timezone('America/Lima')->format('H:i'),
                'offline' => $o->offline_ref !== null,
                'note' => $o->delivery_note,
            ])->values(),
            'settlement' => $settlement ? [
                'id' => $settlement->id,
                'handed_over' => $settlement->handed_over,
                'difference' => $settlement->difference,
                'expected' => $settlement->expected,
                'note' => $settlement->note,
                'closed_by' => ($settlement->closer?->nombre ?: $settlement->closer?->name),
                'closed_at' => $settlement->updated_at->timezone('America/Lima')->format('d/m H:i'),
                'after_close' => $afterClose,
            ] : null,
        ];
    }

    /** Cierra (o vuelve a cerrar) la caja del repartidor en ese día. */
    public function close(User $repartidor, string $date, float $handedOver, ?string $note, User $by): CashSettlement
    {
        $settlement = DB::transaction(function () use ($repartidor, $date, $handedOver, $note, $by) {
            $summary = $this->summary($repartidor->id, $date);
            $orderIds = collect($summary['orders'])->pluck('id')->all();

            $settlement = CashSettlement::where('repartidor_id', $repartidor->id)->whereDate('date', $date)->lockForUpdate()->first()
                ?? new CashSettlement(['repartidor_id' => $repartidor->id, 'date' => $date]);
            $settlement->fill([
                'orders_count' => count($orderIds),
                'expected' => $summary['expected'],
                'collected' => $summary['collected'],
                'handed_over' => round($handedOver, 2),
                'difference' => round($handedOver - $summary['expected'], 2),
                'order_ids' => $orderIds,
                'note' => $note,
                'closed_by' => $by->id,
            ])->save();

            Order::whereIn('id', $orderIds)->update(['cash_settlement_id' => $settlement->id]);

            return $settlement;
        });

        Audit::log('delivery.cash_closed', $settlement, [
            'repartidor' => $repartidor->nombre ?: $repartidor->name, 'date' => $date,
            'expected' => $settlement->expected, 'handed_over' => $settlement->handed_over, 'difference' => $settlement->difference,
        ]);

        if (abs($settlement->difference) >= 0.01) {
            $sign = $settlement->difference > 0 ? 'sobran' : 'faltan';
            app(AlertService::class)->send(
                'cash_difference',
                "Caja de ".($repartidor->nombre ?: $repartidor->name).": {$sign} S/ ".number_format(abs($settlement->difference), 2),
                'Se esperaba S/ '.number_format($settlement->expected, 2).' en efectivo y se entregó S/ '.number_format($settlement->handed_over, 2).'.'.($note ? " Nota: {$note}" : ''),
                ['url' => route('delivery.settlement', ['date' => $date], false), 'data' => ['settlement_id' => $settlement->id]],
            );
        }

        return $settlement;
    }
}
