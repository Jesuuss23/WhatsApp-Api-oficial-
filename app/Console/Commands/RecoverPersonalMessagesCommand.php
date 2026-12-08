<?php

namespace App\Console\Commands;

use App\Models\EvolutionWebhookEvent;
use App\Models\Message;
use App\Models\PersonalAccount;
use App\Services\Evolution\PersonalInbox;
use Carbon\Carbon;
use Illuminate\Console\Command;

/**
 * Vuelve a pasar por la bandeja los avisos de mensajes que Evolution ya mandó
 * (quedan en el registro de avisos). Recupera los mensajes que no entraron, por
 * ejemplo los de clientes que llegaban solo con su id anónimo «@lid». Los que ya
 * están en la bandeja no se duplican. Al final dice qué avisos siguen sin entrar y por qué.
 */
class RecoverPersonalMessagesCommand extends Command
{
    protected $signature = 'personal-whatsapp:recover-messages {--hours=72 : Avisos de las últimas N horas} {--account= : Solo este número personal (id)}';

    protected $description = 'Recupera en la bandeja los mensajes de los números personales que Evolution avisó y no entraron';

    public function handle(PersonalInbox $inbox): int
    {
        $since = now()->subHours(max(1, (int) $this->option('hours')));
        $recovered = 0;
        $failed = [];

        EvolutionWebhookEvent::query()
            ->whereIn('event', ['messages.upsert', 'MESSAGES_UPSERT', 'messages_upsert'])
            ->where('created_at', '>=', $since)
            ->when($this->option('account'), fn ($q, $id) => $q->where('personal_account_id', (int) $id))
            ->orderBy('id')
            ->chunkById(200, function ($events) use ($inbox, &$recovered, &$failed) {
                foreach ($events as $event) {
                    $account = PersonalAccount::find($event->personal_account_id);
                    $data = $event->payload['data'] ?? null;
                    if (! $account || ! is_array($data)) {
                        continue;
                    }
                    $items = array_values(array_filter(array_is_list($data) ? $data : [$data], 'is_array'));
                    $ids = collect($items)->map(fn ($i) => 'evo:'.($i['key']['id'] ?? ''))->all();
                    $before = Message::whereIn('meta_message_id', $ids)->pluck('meta_message_id')->all();

                    try {
                        $inbox->receive($account, $items);
                        $event->update(['processed_at' => now(), 'error' => null]);
                    } catch (\Throwable $e) {
                        $event->update(['error' => mb_substr($e->getMessage(), 0, 500)]);
                        $failed[] = "#{$event->id}: ".$e->getMessage();
                    }

                    // Los recuperados conservan la hora en que se escribieron.
                    foreach ($items as $item) {
                        $id = 'evo:'.($item['key']['id'] ?? '');
                        if (in_array($id, $before, true) || ! ($message = Message::where('meta_message_id', $id)->first())) {
                            continue;
                        }
                        $at = self::time($item['messageTimestamp'] ?? null);
                        $at && $message->forceFill(['created_at' => $at])->saveQuietly();
                        $recovered++;
                    }
                }
            });

        $this->info("Mensajes recuperados: {$recovered}.");
        if ($failed) {
            $this->warn(count($failed).' avisos siguen sin entrar:');
            foreach (array_slice($failed, 0, 20) as $line) {
                $this->line('  '.$line);
            }
        }

        return self::SUCCESS;
    }

    private static function time(mixed $timestamp): ?Carbon
    {
        if (is_array($timestamp)) {
            $timestamp = $timestamp['low'] ?? null;
        }

        return is_numeric($timestamp) && (int) $timestamp > 0 ? Carbon::createFromTimestamp((int) $timestamp)->setTimezone(config('app.timezone')) : null;
    }
}
