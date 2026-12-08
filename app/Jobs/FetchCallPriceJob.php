<?php

namespace App\Jobs;

use App\Models\Call;
use App\Models\TelephonySetting;
use App\Services\Telephony\TwilioClient;
use App\Services\Telephony\TwilioException;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Twilio calcula el precio de la llamada unos minutos después de colgar: se
 * consulta la llamada hasta que lo tenga (o se rinde tras varios intentos).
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
        if (! $call || $call->price !== null || ! $settings->hasCredentials()) {
            return;
        }

        try {
            $data = TwilioClient::fromSettings($settings)->call($call->provider_sid);
        } catch (TwilioException $e) {
            if ($e->getCode() === 404) {
                return;
            }
            $this->release(300);

            return;
        }

        $call->price_checked_at = now();
        if (isset($data['price']) && $data['price'] !== null && $data['price'] !== '') {
            $call->price = abs((float) $data['price']);
            $call->price_unit = mb_substr((string) ($data['price_unit'] ?? 'USD'), 0, 8);
        }
        if (isset($data['duration']) && is_numeric($data['duration'])) {
            $call->duration = max($call->duration, (int) $data['duration']);
        }
        $call->save();

        if ($call->price === null && $this->attempts() < $this->tries) {
            $this->release(300);
        }
    }
}
