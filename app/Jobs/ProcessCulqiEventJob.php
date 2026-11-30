<?php

namespace App\Jobs;

use App\Models\CulqiEvent;
use App\Models\PaymentLink;
use App\Services\Payments\CulqiClient;
use App\Services\Payments\PaymentService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Procesa un evento de Culqi consultando su estado real en la API.
 */
class ProcessCulqiEventJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 4;

    public array $backoff = [15, 60, 300];

    public function __construct(public int $eventId) {}

    public function handle(PaymentService $payments): void
    {
        $event = CulqiEvent::find($this->eventId);
        if (! $event || $event->status === 'processed') {
            return;
        }

        $event->increment('attempts');
        $data = $event->payload['data'] ?? [];
        if (is_string($data)) {
            $data = json_decode($data, true) ?: [];
        }

        $id = is_array($data) ? ($data['id'] ?? null) : null;
        $result = 'ignored';

        if (is_string($id) && str_starts_with($id, 'ord_')) {
            $link = PaymentLink::where('culqi_order_id', $id)->first();
            if ($link && $payments->syncCulqiOrder($link)) {
                $result = 'processed';
            }
        } elseif (is_string($id) && str_starts_with($id, 'chr_')) {
            $charge = CulqiClient::make()->getCharge($id);
            $linkId = $charge['metadata']['payment_link_id'] ?? null;
            $link = $linkId ? PaymentLink::find((int) $linkId) : null;

            if ($link && CulqiClient::chargeSucceeded($charge)) {
                $payments->markPaid($link, $charge['id'], PaymentService::methodFromSource($charge['source']['id'] ?? ''), (int) ($charge['amount'] ?? 0), $charge);
                $result = 'processed';
            }
        }

        $event->update(['status' => $result, 'processed_at' => now(), 'error' => null]);
    }

    public function failed(\Throwable $e): void
    {
        CulqiEvent::whereKey($this->eventId)->update(['status' => 'failed', 'error' => mb_substr($e->getMessage(), 0, 2000)]);
    }
}
