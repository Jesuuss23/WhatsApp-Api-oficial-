<?php

namespace App\Console\Commands;

use App\Models\PersonalAccount;
use App\Services\Evolution\EvolutionClient;
use Illuminate\Console\Command;
use Throwable;

/**
 * Vuelve a configurar los avisos de cada número personal en Evolution.
 * Hace falta una vez tras actualizar, para que los mensajes que reciben
 * esos números lleguen a la bandeja de chats.
 */
class SyncPersonalWebhooksCommand extends Command
{
    protected $signature = 'personal-whatsapp:sync-webhooks';

    protected $description = 'Actualiza los avisos (webhooks) de los números personales en Evolution';

    public function handle(EvolutionClient $client): int
    {
        $failed = 0;
        foreach (PersonalAccount::orderBy('id')->get() as $account) {
            try {
                $client->setWebhook($account, route('webhooks.evolution', $account->webhook_token));
                $this->line("✓ {$account->name}");
            } catch (Throwable $e) {
                $failed++;
                $this->warn("✗ {$account->name}: ".$e->getMessage());
            }
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
