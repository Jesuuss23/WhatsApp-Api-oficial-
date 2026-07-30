<?php

namespace App\Console\Commands;

use App\Models\Automation;
use Illuminate\Console\Command;

class RunSingleAutomation extends Command
{
    protected $signature = 'automation:run {id}';
    protected $description = 'Ejecuta una automatización específica por ID';

    public function handle()
    {
        $id = $this->argument('id');
        $automation = Automation::find($id);

        if (!$automation) {
            $this->error("Automatización con ID {$id} no encontrada.");
            return;
        }

        // Llamar al mismo procesamiento que ProcessAutomations, pero para una sola
        app(\App\Console\Commands\ProcessAutomations::class)->processSingle($automation);

        $this->info("Automatización #{$id} ejecutada.");
    }
}