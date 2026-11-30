<?php

namespace App\Console\Commands;

use App\Services\Alerts\HealthMonitor;
use Illuminate\Console\Command;

class CheckSystemHealth extends Command
{
    protected $signature = 'system:health';

    protected $description = 'Revisa WhatsApp, webhook, cola y Culqi; avisa al equipo si algo falla';

    public function handle(HealthMonitor $monitor): int
    {
        foreach ($monitor->run() as $check => $result) {
            $this->line(str_pad($check, 10).strtoupper($result['status']).'  '.$result['message']);
        }

        return self::SUCCESS;
    }
}
