<?php

namespace App\Console\Commands;

use App\Services\Messaging\TemplateCatalog;
use Illuminate\Console\Command;
use Throwable;

class SyncTemplatesCommand extends Command
{
    protected $signature = 'whatsapp:sync-templates';

    protected $description = 'Actualiza la lista local de plantillas aprobadas en Meta';

    public function handle(TemplateCatalog $catalog): int
    {
        try {
            $r = $catalog->sync();
        } catch (Throwable $e) {
            $this->error('No se pudo leer las plantillas: '.$e->getMessage());

            return self::FAILURE;
        }

        $this->info("Plantillas: {$r['total']} ({$r['approved']} aprobadas).");

        return self::SUCCESS;
    }
}
