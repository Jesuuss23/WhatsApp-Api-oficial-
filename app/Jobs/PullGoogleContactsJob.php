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

/** Trae de Google los nombres editados y los contactos borrados (cada 15 minutos). */
class PullGoogleContactsJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public function middleware(): array
    {
        return [(new WithoutOverlapping('google-contacts-pull'))->dontRelease()->expireAfter(600)];
    }

    public function handle(): void
    {
        if (! GoogleContactsSetting::active()) {
            return;
        }

        try {
            GoogleContactsSync::make()->pull();
        } catch (GoogleContactsException $e) {
            PushContactToGoogleJob::handleError($e, null);
        }
    }
}
