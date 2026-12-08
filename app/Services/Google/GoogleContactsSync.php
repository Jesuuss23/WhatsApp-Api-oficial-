<?php

namespace App\Services\Google;

use App\Models\Contact;
use App\Models\GoogleContactsSetting;
use App\Support\Audit;
use Illuminate\Database\Eloquent\Builder;

/**
 * Sincroniza los contactos de WhatsApp API con el Google Contacts de la empresa.
 * El nombre del CRM es el personalizado (o, si no hay, el de WhatsApp); un cambio
 * hecho en Google vuelve como nombre personalizado. Los contactos que solo
 * escribieron a números de Evolution no se suben: esos números son privados.
 */
class GoogleContactsSync
{
    public function __construct(private GooglePeopleClient $client) {}

    public static function make(): self
    {
        return new self(GooglePeopleClient::make());
    }

    /** Contactos que se suben: WhatsApp, con teléfono real y con chat en la línea oficial. */
    public static function eligible(): Builder
    {
        return Contact::query()
            ->where(fn ($q) => $q->whereNull('channel')->orWhere('channel', 'whatsapp'))
            ->where('whatsapp_id', 'not like', 'anon-%')
            ->where('whatsapp_id', 'not like', '%@%')
            ->whereHas('conversations', fn ($q) => $q->whereNull('personal_account_id'));
    }

    public static function isEligible(Contact $contact): bool
    {
        return $contact->phone() !== null && self::eligible()->whereKey($contact->id)->exists();
    }

    public static function nameFor(Contact $contact): ?string
    {
        $name = $contact->nombre_personalizado ?: $contact->nombre_whatsapp;

        return filled($name) ? (string) $name : null;
    }

    /** Crea o actualiza un contacto en Google. */
    public function push(Contact $contact): void
    {
        $name = self::nameFor($contact);
        $phone = (string) $contact->phone();

        if ($contact->google_resource_name) {
            try {
                $person = $this->updateWithFreshEtag($contact, $name, $phone);
            } catch (GoogleContactsException $e) {
                if (! $e->notFound()) {
                    throw $e;
                }
                // Lo borraron en Google: se vuelve a crear.
                $person = $this->client->create($name, $phone);
            }
        } else {
            $person = $this->client->create($name, $phone);
        }

        $this->remember($contact, $person);
        GoogleContactsSetting::current()->forceFill(['last_push_at' => now()])->save();
    }

    /**
     * Sube un lote de contactos que aún no están en Google.
     *
     * @return int cuántos se crearon
     */
    public function pushBatch(int $limit = GooglePeopleClient::BATCH_SIZE): int
    {
        $contacts = self::eligible()->whereNull('google_resource_name')->whereNull('google_error')->orderBy('id')->limit($limit)->get();
        if ($contacts->isEmpty()) {
            return 0;
        }

        $created = $this->client->batchCreate($contacts->map(fn ($c) => ['name' => self::nameFor($c), 'phone' => (string) $c->phone()])->all());

        // Se empareja por teléfono: no se depende del orden de la respuesta.
        $byPhone = $contacts->keyBy(fn ($c) => self::digits((string) $c->phone()));
        $count = 0;
        foreach ($created as $person) {
            $digits = self::digits((string) ($person['phoneNumbers'][0]['value'] ?? ''));
            $contact = $byPhone->pull($digits);
            if ($contact && isset($person['resourceName'])) {
                $this->remember($contact, $person);
                $count++;
            }
        }
        // Los que Google no devolvió quedan marcados para no reintentarlos en bucle.
        foreach ($byPhone as $contact) {
            $contact->forceFill(['google_error' => 'Google no creó el contacto.'])->saveQuietly();
        }

        GoogleContactsSetting::current()->forceFill(['last_push_at' => now()])->save();

        return $count;
    }

    public function pendingCount(): int
    {
        return self::eligible()->whereNull('google_resource_name')->whereNull('google_error')->count();
    }

    /**
     * Trae los cambios hechos en Google desde la última vez: nombres editados y
     * contactos borrados. Devuelve cuántos contactos del CRM cambiaron.
     */
    public function pull(): int
    {
        $settings = GoogleContactsSetting::current();

        try {
            [$changed, $token] = $this->pullPages($settings->sync_token);
        } catch (GoogleContactsException $e) {
            if (! $e->expiredSyncToken() || ! $settings->sync_token) {
                throw $e;
            }
            // El token de cambios venció (Google lo guarda 7 días): se recorre todo otra vez.
            [$changed, $token] = $this->pullPages(null);
        }

        $settings->forceFill(['sync_token' => $token, 'last_pull_at' => now()])->save();

        return $changed;
    }

    /** @return array{0: int, 1: ?string} */
    private function pullPages(?string $syncToken): array
    {
        $changed = 0;
        $pageToken = null;
        $next = $syncToken;
        do {
            $page = $this->client->connections($syncToken, $pageToken);
            $changed += $this->applyRemote($page['connections']);
            $pageToken = $page['nextPageToken'];
            $next = $page['nextSyncToken'] ?? $next;
        } while ($pageToken);

        return [$changed, $next];
    }

    private function applyRemote(array $people): int
    {
        $byResource = collect($people)->filter(fn ($p) => isset($p['resourceName']))->keyBy('resourceName');
        if ($byResource->isEmpty()) {
            return 0;
        }

        $changed = 0;
        Contact::whereIn('google_resource_name', $byResource->keys())->get()->each(function (Contact $contact) use ($byResource, &$changed) {
            $person = $byResource[$contact->google_resource_name];

            if (GooglePeopleClient::isDeleted($person)) {
                $contact->forceFill(['google_resource_name' => null, 'google_etag' => null, 'google_synced_at' => null])->saveQuietly();
                Audit::log('contact.google_deleted', $contact);
                $changed++;

                return;
            }

            $updates = ['google_etag' => $person['etag'] ?? $contact->google_etag];
            $remote = GooglePeopleClient::nameOf($person);
            if ($remote && $remote !== self::nameFor($contact)) {
                $updates['nombre_personalizado'] = $remote;
                Audit::log('contact.renamed_from_google', $contact, ['from' => self::nameFor($contact), 'to' => $remote]);
                $changed++;
            }
            // Sin eventos: un cambio que viene de Google no se vuelve a enviar a Google.
            $contact->forceFill($updates)->saveQuietly();
        });

        return $changed;
    }

    public function delete(string $resourceName): void
    {
        try {
            $this->client->delete($resourceName);
        } catch (GoogleContactsException $e) {
            if (! $e->notFound()) {
                throw $e;
            }
        }
    }

    /** Actualiza con el etag guardado; si cambió en Google, lo vuelve a pedir una vez. */
    private function updateWithFreshEtag(Contact $contact, ?string $name, string $phone): array
    {
        $etag = $contact->google_etag ?: ($this->client->get($contact->google_resource_name)['etag'] ?? '');
        try {
            return $this->client->update($contact->google_resource_name, $etag, $name, $phone);
        } catch (GoogleContactsException $e) {
            if (! $e->etagMismatch()) {
                throw $e;
            }
            $fresh = $this->client->get($contact->google_resource_name);

            return $this->client->update($contact->google_resource_name, (string) ($fresh['etag'] ?? ''), $name, $phone);
        }
    }

    private function remember(Contact $contact, array $person): void
    {
        $contact->forceFill([
            'google_resource_name' => $person['resourceName'] ?? $contact->google_resource_name,
            'google_etag' => $person['etag'] ?? null,
            'google_synced_at' => now(),
            'google_error' => null,
        ])->saveQuietly();
    }

    private static function digits(string $value): string
    {
        return preg_replace('/\D+/', '', $value);
    }
}
