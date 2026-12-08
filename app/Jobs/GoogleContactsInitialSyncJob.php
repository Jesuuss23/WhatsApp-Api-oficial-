<?php

namespace App\Jobs;

use App\Models\GoogleContactsSetting;
use App\Services\Google\GoogleContactsException;
use App\Services\Google\GoogleContactsSync;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;

/**
 * Carga inicial: sube a Google, de 200 en 200, los contactos que aún no están.
 * Entre lote y lote espera unos segundos para no pasar la cuota por minuto.
 */
class GoogleContactsInitialSyncJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 5;

    public const PAUSE_SECONDS = 5;

    public function middleware(): array
    {
        return [(new WithoutOverlapping('google-contacts-initial'))->releaseAfter(30)->expireAfter(600)];
    }

    public function handle(): void
    {
        $settings = GoogleContactsSetting::current();
        if (! $settings->isActive()) {
            return;
        }

        $sync = GoogleContactsSync::make();
        try {
            $sync->pushBatch();
        } catch (GoogleContactsException $e) {
            PushContactToGoogleJob::handleError($e, null, $this);

            return;
        }

        if ($sync->pendingCount() > 0) {
            self::dispatch()->delay(now()->addSeconds(self::PAUSE_SECONDS));

            return;
        }

        $settings->refresh()->forceFill(['initial_sync_finished_at' => now(), 'last_error' => null, 'last_error_at' => null])->save();
    }
}
