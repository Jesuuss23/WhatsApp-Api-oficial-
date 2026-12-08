<?php

namespace App\Jobs;

use App\Models\Contact;
use App\Models\GoogleContactsSetting;
use App\Services\Google\GoogleContactsException;
use App\Services\Google\GoogleContactsSync;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;

/** Envía a Google Contacts un contacto nuevo o con el nombre cambiado. */
class PushContactToGoogleJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 4;

    public function __construct(public int $contactId) {}

    /** Dos envíos del mismo contacto a la vez podrían crearlo dos veces en Google. */
    public function middleware(): array
    {
        return [(new WithoutOverlapping('google-contact-'.$this->contactId))->releaseAfter(15)->expireAfter(120)];
    }

    public function handle(): void
    {
        $contact = Contact::find($this->contactId);
        if (! $contact || ! GoogleContactsSetting::active() || ! GoogleContactsSync::isEligible($contact)) {
            return;
        }

        try {
            GoogleContactsSync::make()->push($contact);
        } catch (GoogleContactsException $e) {
            self::handleError($e, $contact, $this);
        }
    }

    /** Errores de Google: cuota o caída se reintentan; permiso revocado se avisa en Ajustes. */
    public static function handleError(GoogleContactsException $e, ?Contact $contact, ?ShouldQueue $job = null): void
    {
        if ($e->needsReconnect()) {
            GoogleContactsSetting::current()->recordError($e->getMessage());

            return;
        }
        if (($e->status === 429 || $e->status >= 500) && $job && method_exists($job, 'attempts') && $job->attempts() < $job->tries) {
            $job->release(60 * $job->attempts());

            return;
        }
        $contact?->forceFill(['google_error' => mb_substr($e->getMessage(), 0, 255)])->saveQuietly();
        GoogleContactsSetting::current()->recordError($e->getMessage());
    }
}
