<?php

namespace App\Jobs;

use App\Models\WebhookDelivery;
use App\Services\Integrations\Webhooks;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Cache;

/** Un intento de envío de un webhook. Los reintentos los agenda Webhooks::retryDue. */
class DeliverWebhookJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 30;

    public function __construct(public int $deliveryId) {}

    public function handle(Webhooks $webhooks): void
    {
        $lock = Cache::lock("webhook-delivery:{$this->deliveryId}", 60);
        if (! $lock->get()) {
            return;
        }

        try {
            $delivery = WebhookDelivery::find($this->deliveryId);
            if ($delivery && $delivery->status === 'pending') {
                $webhooks->deliver($delivery);
            }
        } finally {
            $lock->release();
        }
    }
}
