<?php

namespace App\Jobs;

use App\Models\GoogleContactsSetting;
use App\Services\Google\GoogleContactsException;
use App\Services\Google\GoogleContactsSync;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/** Borra de Google un contacto anonimizado en el CRM. */
class DeleteGoogleContactJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 4;

    public function __construct(public string $resourceName) {}

    public function handle(): void
    {
        if (! GoogleContactsSetting::current()->isConnected()) {
            return;
        }

        try {
            GoogleContactsSync::make()->delete($this->resourceName);
        } catch (GoogleContactsException $e) {
            PushContactToGoogleJob::handleError($e, null, $this);
        }
    }
}
