<?php

namespace App\Console\Commands;

use App\Services\System\DataRetention;
use Illuminate\Console\Command;

class PruneDataCommand extends Command
{
    protected $signature = 'system:prune-data';

    protected $description = 'Borra mensajes, archivos y contactos antiguos según los plazos de conservación';

    public function handle(DataRetention $retention): int
    {
        $stats = $retention->run();
        $this->info("Archivos: {$stats['media_files']} · Mensajes: {$stats['messages']} · Contactos anonimizados: {$stats['contacts']} · Eventos de webhook: {$stats['webhook_events']}");

        return self::SUCCESS;
    }
}
