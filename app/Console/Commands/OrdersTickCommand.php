<?php

namespace App\Console\Commands;

use App\Services\Integrations\Webhooks;
use App\Services\Orders\OrderSync;
use App\Services\Orders\StockService;
use Illuminate\Console\Command;

/** Cada minuto: reintenta pedidos y webhooks que no llegaron al otro sistema y limpia reservas vencidas. */
class OrdersTickCommand extends Command
{
    protected $signature = 'orders:tick';

    protected $description = 'Reintenta envíos de pedidos al otro sistema y limpia reservas de stock vencidas';

    public function handle(OrderSync $sync, StockService $stock, Webhooks $webhooks): int
    {
        $retried = $sync->retryDue() + $webhooks->retryDue();
        $pruned = $stock->pruneExpired();

        if ($retried || $pruned) {
            $this->info("Reintentos: {$retried} · reservas vencidas: {$pruned}");
        }

        return self::SUCCESS;
    }
}
