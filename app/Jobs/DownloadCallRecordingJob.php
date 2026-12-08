<?php

namespace App\Jobs;

use App\Models\Call;
use App\Models\TelephonySetting;
use App\Services\Telephony\TelephonyException;
use App\Services\Telephony\TelephonyProviders;
use App\Support\MediaStore;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Trae el mensaje de voz del proveedor a nuestro almacenamiento (el mismo de
 * los archivos del chat), para escucharlo en el CRM sin depender del proveedor.
 */
class DownloadCallRecordingJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 5;

    public function __construct(public int $callId) {}

    public function backoff(): array
    {
        return [30, 60, 300, 900];
    }

    public function handle(): void
    {
        $call = Call::find($this->callId);
        $settings = TelephonySetting::current();
        if (! $call || blank($call->voicemail_url) || filled($call->voicemail_path) || ! $settings->hasCredentials($call->provider)) {
            return;
        }

        try {
            $file = TelephonyProviders::make($settings, $call->provider)->downloadRecording($call->voicemail_url);
        } catch (TelephonyException $e) {
            // Recién grabado puede no estar listo todavía: se reintenta.
            if ($this->attempts() < $this->tries) {
                $this->release($this->backoff()[$this->attempts() - 1] ?? 900);

                return;
            }
            throw $e;
        }

        if ($file['contents'] === '') {
            return;
        }

        $call->update(['voicemail_path' => MediaStore::putContents($file['contents'], MediaStore::APP, 'calls/voicemail', $file['extension'])]);
    }
}
