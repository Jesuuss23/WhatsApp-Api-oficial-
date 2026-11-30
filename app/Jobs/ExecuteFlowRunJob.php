<?php

namespace App\Jobs;

use App\Models\FlowRun;
use App\Models\Message;
use App\Services\Flows\FlowEngine;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Avanza una ejecución de flujo. Con $resume, reanuda el nodo que esperaba
 * (por una respuesta del cliente o porque se cumplió el tiempo).
 */
class ExecuteFlowRunJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 120;

    public function __construct(public int $runId, public bool $resume = false, public ?int $replyMessageId = null) {}

    public function handle(FlowEngine $engine): void
    {
        $run = FlowRun::find($this->runId);
        if (! $run) {
            return;
        }

        $engine->execute($run, $this->resume, $this->replyMessageId ? Message::find($this->replyMessageId) : null);
    }
}
