<?php

namespace App\Console\Commands;

use App\Services\Flows\FlowTriggers;
use Illuminate\Console\Command;

class ProcessFlows extends Command
{
    protected $signature = 'flows:tick';

    protected $description = 'Reanuda esperas de flujos y lanza los disparadores por tiempo (inactividad, programados)';

    public function handle(FlowTriggers $triggers): int
    {
        $result = $triggers->tick();
        $this->line(collect($result)->map(fn ($v, $k) => "{$k}: {$v}")->implode(' · '));

        return self::SUCCESS;
    }
}
