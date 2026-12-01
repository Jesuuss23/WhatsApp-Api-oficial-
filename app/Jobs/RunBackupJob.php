<?php

namespace App\Jobs;

use App\Models\SystemBackup;
use App\Services\System\BackupService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/** Copia o prueba de copia pedida desde el panel (corre en la cola, no en la petición). */
class RunBackupJob implements ShouldQueue, ShouldBeUnique
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 1800;

    public int $uniqueFor = 1800;

    public function __construct(public string $action = 'backup', public ?int $backupId = null)
    {
        // Cola larga: su worker tolera 30 minutos sin reintentar (config/queue.php).
        $this->onConnection('long')->onQueue('long');
    }

    public function uniqueId(): string
    {
        return $this->action;
    }

    public function handle(BackupService $service): void
    {
        if ($this->action === 'verify') {
            $backup = $this->backupId ? SystemBackup::find($this->backupId) : SystemBackup::lastGood();
            $backup && $service->verify($backup);

            return;
        }
        $service->run('manual');
    }
}
