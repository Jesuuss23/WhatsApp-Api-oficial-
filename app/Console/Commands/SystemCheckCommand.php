<?php

namespace App\Console\Commands;

use App\Services\System\SystemCheck;
use Illuminate\Console\Command;

class SystemCheckCommand extends Command
{
    protected $signature = 'system:check';

    protected $description = 'Revisa que la instalación tenga todo lo que producción necesita';

    public function handle(SystemCheck $check): int
    {
        $results = $check->run();
        $icons = ['ok' => '<fg=green>✓</>', 'warn' => '<fg=yellow>!</>', 'fail' => '<fg=red>✗</>'];
        foreach ($results as $r) {
            $this->line(" {$icons[$r['status']]} ".mb_str_pad($r['label'], 28).$r['message']);
        }

        $fails = collect($results)->where('status', 'fail')->count();
        $this->newLine();
        $fails ? $this->error("{$fails} punto(s) por corregir.") : $this->info('Listo para producción.');

        return $fails ? self::FAILURE : self::SUCCESS;
    }
}
