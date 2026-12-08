<?php

namespace App\Jobs;

use App\Models\Call;
use App\Models\TelephonySetting;
use App\Services\Telephony\TelephonyException;
use App\Services\Telephony\TelephonyProviders;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * El proveedor (Twilio o Telnyx) calcula el precio unos minutos después de
 * colgar: se consulta la llamada hasta que lo tenga o se agoten los intentos.
 */
class FetchCallPriceJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 6;

    public function __construct(public int $callId) {}

    public function handle(): void
    {
        $call = Call::find($this->callId);
        $settings = TelephonySetting::current();
        // Cada llamada se consulta con el proveedor por el que entró.
        if (! $call || $call->price !== null || ! $settings->hasCredentials($call->provider)) {
            return;
        }

        try {
            $price = TelephonyProviders::make($settings, $call->provider)->callPrice($call);
        } catch (TelephonyException $e) {
            if ($e->getCode() !== 404) {
                $this->release(300);
            }

            return;
        }

        $call->price_checked_at = now();
        if ($price) {
            $call->price = $price['price'];
            $call->price_unit = $price['unit'];
            if ($price['duration'] !== null) {
                $call->duration = max($call->duration, $price['duration']);
            }
        }
        $call->save();

        if ($call->price === null && $this->attempts() < $this->tries) {
            $this->release(300);
        }
    }
}
