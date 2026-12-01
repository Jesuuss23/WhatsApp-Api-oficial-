<?php

namespace App\Services\Orders;

use App\Models\Order;
use App\Models\OrderSyncSetting;
use App\Models\Product;
use App\Models\StockReservation;
use Illuminate\Support\Facades\DB;

/**
 * Reserva de stock: mientras un pedido espera pago, sus unidades quedan
 * apartadas para que dos clientes no compren la misma última unidad.
 *
 * - Pendiente de pago: la reserva vence a los «reserve_minutes» configurados.
 * - Pago por validar: la reserva se mantiene hasta que el asesor decide.
 * - Confirmado: se descuenta el stock y se borra la reserva.
 * - Cancelado o rechazado: se libera (y se devuelve el stock de los productos propios).
 */
class StockService
{
    public const OPEN_STATUSES = ['pendiente_pago', 'pago_revision'];

    public const COMMIT_STATUSES = ['aprobado_delivery', 'en_ruta', 'entregado'];

    public const RELEASE_STATUSES = ['cancelado', 'rechazado'];

    /** Unidades apartadas por otros pedidos, por producto. */
    public static function reservedMap(array $productIds, ?int $exceptOrderId = null): array
    {
        if ($productIds === []) {
            return [];
        }

        return StockReservation::active()
            ->whereIn('product_id', $productIds)
            ->when($exceptOrderId, fn ($q) => $q->where('order_id', '!=', $exceptOrderId))
            ->groupBy('product_id')
            ->selectRaw('product_id, SUM(quantity) as qty')
            ->pluck('qty', 'product_id')
            ->map(fn ($v) => (float) $v)
            ->all();
    }

    /** Lo que se puede vender ahora; null si el producto no controla stock. */
    public static function available(Product $product, ?int $exceptOrderId = null, ?array $reserved = null): ?float
    {
        if (! $product->tracksStock()) {
            return null;
        }
        $reserved ??= self::reservedMap([$product->id], $exceptOrderId);

        return max(0.0, round((float) $product->stock - (float) ($reserved[$product->id] ?? 0), 3));
    }

    /**
     * Aparta las unidades del pedido. Llamar dentro de una transacción: bloquea
     * los productos para que dos pedidos simultáneos no tomen la misma unidad.
     *
     * @param  array<int, array{product_id: int, cantidad: float, nombre?: string, unidad?: string}>  $items
     *
     * @throws InsufficientStock
     */
    public function reserve(Order $order, array $items): void
    {
        $qty = [];
        foreach ($items as $item) {
            $id = (int) ($item['product_id'] ?? 0);
            if ($id > 0) {
                $qty[$id] = ($qty[$id] ?? 0) + (float) ($item['cantidad'] ?? 0);
            }
        }

        $products = Product::whereIn('id', array_keys($qty))->lockForUpdate()->get()->keyBy('id');
        $reserved = self::reservedMap(array_keys($qty), $order->id);

        foreach ($qty as $id => $wanted) {
            $product = $products[$id] ?? null;
            if (! $product || ! $product->tracksStock()) {
                continue;
            }
            $available = self::available($product, $order->id, $reserved);
            if ($wanted > $available + 0.0001) {
                $unit = $product->unidad === 'kilo' ? 'kg' : 'unidades';
                throw new InsufficientStock($available > 0
                    ? "Solo quedan {$this->fmt($available)} {$unit} de {$product->nombre} (el resto está apartado o vendido). Ofrece esa cantidad o una alternativa."
                    : "{$product->nombre} se acaba de agotar. Ofrece una alternativa.");
            }
        }

        $minutes = OrderSyncSetting::current()->reserve_minutes;
        StockReservation::where('order_id', $order->id)->delete();
        if ($minutes <= 0 || ! in_array($order->status, self::OPEN_STATUSES, true)) {
            return;
        }

        $expires = $order->status === 'pendiente_pago' ? now()->addMinutes($minutes) : null;
        foreach ($qty as $id => $wanted) {
            if (($products[$id] ?? null)?->tracksStock()) {
                StockReservation::create(['order_id' => $order->id, 'product_id' => $id, 'quantity' => $wanted, 'expires_at' => $expires]);
            }
        }
    }

    /** El pedido cambió de estado (se llama después de guardar). */
    public function statusChanged(Order $order): void
    {
        if ($order->status === 'pago_revision') {
            // El cliente ya pagó o pagará al recibir: se aparta hasta que el asesor decida.
            StockReservation::where('order_id', $order->id)->update(['expires_at' => null]);
        } elseif (in_array($order->status, self::COMMIT_STATUSES, true)) {
            $this->commit($order);
        } elseif (in_array($order->status, self::RELEASE_STATUSES, true)) {
            $this->release($order);
        }
    }

    /** Descuenta el stock una sola vez por pedido. */
    public function commit(Order $order): void
    {
        DB::transaction(function () use ($order) {
            $fresh = Order::lockForUpdate()->find($order->id);
            if (! $fresh || $fresh->stock_committed_at) {
                return;
            }

            foreach ($this->quantities($fresh) as $id => $qty) {
                $product = Product::lockForUpdate()->find($id);
                if ($product?->tracksStock()) {
                    $product->forceFill(['stock' => max(0, round((float) $product->stock - $qty, 3))])->save();
                }
            }

            StockReservation::where('order_id', $fresh->id)->delete();
            Order::withoutEvents(fn () => $fresh->forceFill(['stock_committed_at' => now()])->save());
            $order->stock_committed_at = $fresh->stock_committed_at;
        });
    }

    /**
     * Libera la reserva. Si ya se había descontado, devuelve el stock de los
     * productos propios; los externos los corrige la siguiente sincronización.
     */
    public function release(Order $order): void
    {
        DB::transaction(function () use ($order) {
            StockReservation::where('order_id', $order->id)->delete();

            $fresh = Order::lockForUpdate()->find($order->id);
            if (! $fresh?->stock_committed_at) {
                return;
            }
            foreach ($this->quantities($fresh) as $id => $qty) {
                $product = Product::lockForUpdate()->find($id);
                if ($product?->tracksStock() && ! $product->is_external) {
                    $product->forceFill(['stock' => round((float) $product->stock + $qty, 3)])->save();
                }
            }
            Order::withoutEvents(fn () => $fresh->forceFill(['stock_committed_at' => null])->save());
            $order->stock_committed_at = null;
        });
    }

    /** Borra las reservas vencidas (ya no cuentan; es solo limpieza). */
    public function pruneExpired(): int
    {
        return StockReservation::whereNotNull('expires_at')->where('expires_at', '<=', now())->delete();
    }

    /** @return array<int, float> */
    private function quantities(Order $order): array
    {
        $qty = [];
        foreach ((array) ($order->items ?? []) as $item) {
            $id = (int) ($item['product_id'] ?? 0);
            if ($id > 0) {
                $qty[$id] = ($qty[$id] ?? 0) + (float) ($item['cantidad'] ?? 0);
            }
        }

        return $qty;
    }

    private function fmt(float $n): string
    {
        return rtrim(rtrim(number_format($n, 3, '.', ''), '0'), '.');
    }
}
