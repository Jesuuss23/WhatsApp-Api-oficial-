<?php

namespace App\Jobs;

use App\Models\OrderSyncDelivery;
use App\Services\Orders\OrderSync;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;

/** Un intento de envío de un pedido al otro sistema. Los reintentos los agenda OrderSync. */
class DeliverOrderWebhookJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public int $timeout = 60;

    public function __construct(public int $deliveryId) {}

    public function handle(OrderSync $sync): void
    {
        // Evita dos envíos simultáneos del mismo evento (reintento manual + automático).
        $lock = Cache::lock("order-sync-delivery:{$this->deliveryId}", 60);
        if (! $lock->get()) {
            return;
        }

        try {
            $delivery = OrderSyncDelivery::find($this->deliveryId);
            if ($delivery && $delivery->status === 'pending') {
                $sync->deliver($delivery);
            }
        } finally {
            $lock->release();
        }
    }
}
