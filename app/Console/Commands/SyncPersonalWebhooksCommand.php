<?php

namespace App\Console\Commands;

use App\Jobs\ImportPersonalHistoryJob;
use App\Models\PersonalAccount;
use App\Services\Evolution\EvolutionEvents;
use Illuminate\Console\Command;

/**
 * Vuelve a configurar los avisos de cada número personal en Evolution, para que
 * los mensajes que reciben y envían esos números lleguen a la bandeja de chats.
 * Con --pending solo atiende los números conectados que aún no se configuraron
 * (corre solo cada 10 minutos) y les trae el historial la primera vez.
 */
class SyncPersonalWebhooksCommand extends Command
{
    protected $signature = 'personal-whatsapp:sync-webhooks {--pending : Solo números conectados sin configurar}';

    protected $description = 'Actualiza los avisos (webhooks) de los números personales en Evolution y trae su historial';

    public function handle(): int
    {
        $pending = (bool) $this->option('pending');
        $accounts = PersonalAccount::query()
            ->when($pending, fn ($q) => $q->where('status', 'connected')->where(fn ($w) => $w->whereNull('webhook_synced_at')->orWhereNull('history_imported_at')))
            ->orderBy('id')->get();

        $failed = 0;
        foreach ($accounts as $account) {
            if (! $pending || ! $account->webhook_synced_at) {
                if (EvolutionEvents::syncWebhook($account)) {
                    $this->line("✓ {$account->name}");
                } else {
                    $failed++;
                    $this->warn("✗ {$account->name}: Evolution no respondió.");

                    continue;
                }
            }
            if ($account->isConnected() && ! $account->history_imported_at) {
                ImportPersonalHistoryJob::dispatch($account->id);
                $this->line("  Trayendo historial de {$account->name}…");
            }
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
