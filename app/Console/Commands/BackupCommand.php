<?php

namespace App\Console\Commands;

use App\Models\SystemBackup;
use App\Services\System\BackupService;
use Illuminate\Console\Command;

class BackupCommand extends Command
{
    protected $signature = 'system:backup
        {--verify : En vez de copiar, prueba la última copia buena}
        {--manual : Marca la copia como manual}';

    protected $description = 'Copia de seguridad de la base de datos y de los archivos subidos';

    public function handle(BackupService $service): int
    {
        if ($this->option('verify')) {
            $last = SystemBackup::lastGood();
            if (! $last) {
                $this->error('No hay ninguna copia buena para probar.');

                return self::FAILURE;
            }
            $result = $service->verify($last);
            $this->line(($result->verify_result === 'ok' ? '✓ ' : '✗ ').$result->verify_message);

            return $result->verify_result === 'ok' ? self::SUCCESS : self::FAILURE;
        }

        $backup = $service->run($this->option('manual') ? 'manual' : 'schedule');
        if ($backup->status !== 'ok') {
            $this->error('La copia falló: '.$backup->error);

            return self::FAILURE;
        }

        $this->info(sprintf('Copia guardada en %s:%s (%.1f MB, %d s).', $backup->disk, $backup->path, $backup->size / 1048576, $backup->duration_ms / 1000));

        return self::SUCCESS;
    }
}
