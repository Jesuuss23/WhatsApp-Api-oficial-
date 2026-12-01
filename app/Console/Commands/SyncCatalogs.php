<?php

namespace App\Console\Commands;

use App\Jobs\SyncCatalogJob;
use App\Models\CatalogSource;
use Illuminate\Console\Command;

class SyncCatalogs extends Command
{
    protected $signature = 'catalog:sync {--source= : Sincroniza solo esta fuente, ahora}';

    protected $description = 'Encola la sincronización de los catálogos externos que ya toca actualizar';

    public function handle(): int
    {
        if ($id = $this->option('source')) {
            SyncCatalogJob::dispatchSync((int) $id, 'manual');
            $this->info('Sincronización terminada.');

            return self::SUCCESS;
        }

        $due = CatalogSource::where('is_active', true)->where('sync_minutes', '>', 0)->get()->filter->isDue();
        $due->each(fn ($s) => SyncCatalogJob::dispatch($s->id, 'schedule'));
        $this->info("{$due->count()} catálogo(s) en cola.");

        return self::SUCCESS;
    }
}
