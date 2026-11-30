<?php

namespace App\Jobs;

use App\Models\WhatsAppWebhookEvent;
use App\Services\WebhookService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;

class ProcessWhatsAppWebhookJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    public array $backoff = [10, 60];

    public function __construct(public int $eventId) {}

    public function handle(WebhookService $webhooks): void
    {
        $event = WhatsAppWebhookEvent::find($this->eventId);

        if (! $event || $event->status === 'processed') {
            return;
        }

        $event->increment('attempts');

        try {
            $webhooks->process($event->payload ?? []);
            $event->update(['status' => 'processed', 'processed_at' => now(), 'error' => null]);
        } catch (\Throwable $e) {
            $event->update(['status' => 'failed', 'error' => mb_substr($e->getMessage(), 0, 2000)]);
            Log::error("Error procesando webhook #{$event->id}: ".$e->getMessage(), ['exception' => $e]);

            throw $e;
        }
    }
}
