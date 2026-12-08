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
 * Trae la grabación de la llamada o el mensaje de voz del proveedor a nuestro
 * almacenamiento (el mismo de los archivos del chat). Después, si está
 * configurado, la borra en el proveedor y pide la transcripción.
 */
class DownloadCallRecordingJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 5;

    /** @param  string  $kind  'voicemail' | 'recording' */
    public function __construct(public int $callId, public string $kind = 'voicemail') {}

    public function backoff(): array
    {
        return [30, 60, 300, 900];
    }

    public function handle(): void
    {
        $call = Call::find($this->callId);
        $settings = TelephonySetting::current();
        $url = $this->kind === 'recording' ? $call?->recording_url : $call?->voicemail_url;
        $pathColumn = $this->kind === 'recording' ? 'recording_path' : 'voicemail_path';

        if (! $call || blank($url) || filled($call->{$pathColumn}) || ! $settings->hasCredentials($call->provider)) {
            return;
        }

        $provider = TelephonyProviders::make($settings, $call->provider);

        try {
            $file = $provider->downloadRecording($url);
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

        $folder = $this->kind === 'recording' ? 'calls/recordings' : 'calls/voicemail';
        $call->update([$pathColumn => MediaStore::putContents($file['contents'], MediaStore::APP, $folder, $file['extension'])]);

        // Ya está guardada aquí: se puede borrar en el proveedor (no ocupa espacio ni queda allá).
        if ($this->kind === 'recording' && $settings->recording_delete_remote) {
            try {
                $provider->deleteRecording($call);
            } catch (TelephonyException $e) {
                report($e);
            }
        }

        if ($settings->recording_transcribe && blank($call->transcript)) {
            TranscribeCallJob::dispatch($call->id);
        }
    }
}
