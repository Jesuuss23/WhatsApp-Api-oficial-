<?php

namespace App\Console\Commands;

use App\Models\Automation;
use App\Services\Flows\FlowService;
use Illuminate\Console\Command;

class ImportAutomations extends Command
{
    protected $signature = 'flows:import-automations';

    protected $description = 'Convierte las automatizaciones por pasos en flujos visuales (conserva el avance de cada conversación)';

    public function handle(FlowService $flows): int
    {
        $automations = Automation::whereDoesntHave('flow')->get();

        foreach ($automations as $automation) {
            $flow = $flows->importAutomation($automation);
            $this->line("✓ «{$automation->name}» → flujo #{$flow->id} ({$flow->status})");
        }

        $this->info($automations->isEmpty() ? 'No hay automatizaciones por migrar.' : "{$automations->count()} automatizaciones migradas.");

        return self::SUCCESS;
    }
}
