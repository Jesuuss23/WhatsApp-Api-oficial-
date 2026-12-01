<?php

namespace App\Console\Commands;

use App\Jobs\HeartbeatJob;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

class HeartbeatCommand extends Command
{
    protected $signature = 'system:heartbeat';

    protected $description = 'Marca que el programador de tareas corre y envía una prueba de vida a la cola';

    public function handle(): int
    {
        $now = now()->getTimestamp();
        Cache::forever('heartbeat:scheduler', $now);

        // Solo se envía una prueba nueva cuando la anterior ya se procesó,
        // para que el tiempo de espera mida cuánto lleva detenida la cola.
        $sent = (int) Cache::get('heartbeat:queue_sent', 0);
        $done = (int) Cache::get('heartbeat:queue', 0);
        if ($sent === 0 || $done >= $sent) {
            Cache::forever('heartbeat:queue_sent', $now);
            HeartbeatJob::dispatch();
        }

        return self::SUCCESS;
    }
}
