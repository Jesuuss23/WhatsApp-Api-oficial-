<?php

namespace App\Jobs;

use App\Models\PersonalAccount;
use App\Models\PersonalMessage;
use App\Services\Evolution\EvolutionClient;
use App\Services\Evolution\EvolutionException;
use App\Services\Evolution\PersonalSender;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;

/**
 * Cola de un número personal. Envía UN mensaje por vez y deja una pausa al
 * azar (entre la espera mínima y máxima del número) antes del siguiente, con
 * «escribiendo…» antes de cada envío. Así parece una persona, no un bot.
 */
class ProcessPersonalQueueJob implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $timeout = 150;

    public int $tries = 1;

    public const MAX_ATTEMPTS = 3;

    public const MAX_MEDIA_BYTES = 50 * 1024 * 1024;

    public function __construct(public int $accountId) {}

    public function uniqueId(): string
    {
        return (string) $this->accountId;
    }

    public static function nextAllowedKey(int $accountId): string
    {
        return "evolution-next-send:{$accountId}";
    }

    public function handle(EvolutionClient $client): void
    {
        $lock = Cache::lock("evolution-sending:{$this->accountId}", 200);
        if (! $lock->get()) {
            // Otro proceso está enviando por este número. Con cola «sync» (sin worker) ese proceso ya vacía la cola.
            if (! self::isSync()) {
                self::dispatch($this->accountId)->delay(now()->addSeconds(random_int(5, 10)));
            }

            return;
        }

        try {
            $this->work($client);
        } finally {
            $lock->release();
        }
    }

    /** Sin worker de colas los «delay» no esperan: se envía en el mismo proceso con pausas reales. */
    protected static function isSync(): bool
    {
        return config('queue.connections.'.config('queue.default').'.driver') === 'sync';
    }

    protected function later(int $seconds): void
    {
        if (self::isSync()) {
            sleep(max(0, $seconds));
            $this->work(app(EvolutionClient::class));

            return;
        }
        self::dispatch($this->accountId)->delay(now()->addSeconds(max(1, $seconds)));
    }

    protected function work(EvolutionClient $client): void
    {
        $account = PersonalAccount::find($this->accountId);
        $next = $account?->messages()->where('status', 'queued')->oldest('id')->first();
        if (! $next) {
            return;
        }

        if (! $account->isConnected()) {
            $this->failQueued($account, 'El número personal no está conectado. Vincúlalo otra vez y reintenta.');

            return;
        }
        if ($account->sentToday() >= $account->daily_limit) {
            $this->failQueued($account, "Se llegó al límite de {$account->daily_limit} envíos de hoy para este número (protege contra bloqueos).");

            return;
        }

        // Pausa humana desde el envío anterior.
        $allowedAt = (int) Cache::get(self::nextAllowedKey($account->id), 0);
        if ($allowedAt > now()->getTimestamp()) {
            $this->later($allowedAt - now()->getTimestamp());

            return;
        }

        $this->send($client, $account, $next);

        Cache::put(self::nextAllowedKey($account->id), now()->getTimestamp() + random_int($account->min_delay_seconds, max($account->min_delay_seconds, $account->max_delay_seconds)), now()->addHour());

        if ($account->messages()->where('status', 'queued')->exists()) {
            $this->later((int) Cache::get(self::nextAllowedKey($account->id)) - now()->getTimestamp());
        }
    }

    protected function send(EvolutionClient $client, PersonalAccount $account, PersonalMessage $message): void
    {
        $message->update(['status' => 'sending', 'attempts' => $message->attempts + 1, 'error' => null]);
        $typing = PersonalSender::typingMs($message);

        try {
            if ($message->type === 'text') {
                $id = $client->sendText($account, $message->remote_jid, (string) $message->body, $typing);
            } else {
                if (! \App\Support\MediaStore::exists($message->media_path)) {
                    throw new EvolutionException('El archivo ya no está en el servidor.');
                }
                $disk = \App\Support\MediaStore::disk($message->media_path);
                if ($disk->size($message->media_path) > self::MAX_MEDIA_BYTES) {
                    throw new EvolutionException('El archivo pesa más de 50 MB.');
                }
                $id = $message->type === 'audio'
                    ? $client->sendAudio($account, $message->remote_jid, base64_encode($disk->get($message->media_path)), $typing)
                    : $client->sendMedia($account, $message->remote_jid, $message->type, base64_encode($disk->get($message->media_path)),
                    $message->mime_type ?: $disk->mimeType($message->media_path) ?: null,
                    $message->filename ?: basename($message->media_path), $message->body, $typing);
            }
        } catch (EvolutionException $e) {
            if ($e->transient && $message->attempts < self::MAX_ATTEMPTS) {
                $message->update(['status' => 'queued', 'error' => $e->getMessage()]);

                return;
            }
            $message->update(['status' => 'failed', 'error' => mb_substr($e->getMessage(), 0, 500), 'failed_at' => now()]);

            return;
        }

        $message->update(['status' => 'sent', 'evolution_message_id' => $id, 'sent_at' => now()]);
        $message->chat?->forceFill(['last_activity_at' => now()])->save();
    }

    protected function failQueued(PersonalAccount $account, string $reason): void
    {
        $account->messages()->where('status', 'queued')->get()
            ->each(fn (PersonalMessage $message) => $message->update(['status' => 'failed', 'error' => $reason, 'failed_at' => now()]));
    }
}
