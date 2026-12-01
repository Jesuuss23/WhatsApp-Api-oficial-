<?php

namespace App\Jobs;

use App\Models\CatalogSource;
use App\Services\Catalog\CatalogSyncService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class SyncCatalogJob implements ShouldQueue, ShouldBeUnique
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public int $timeout = 300;

    public int $uniqueFor = 600;

    public function __construct(public int $sourceId, public string $trigger = 'schedule') {}

    public function uniqueId(): string
    {
        return (string) $this->sourceId;
    }

    public function handle(CatalogSyncService $service): void
    {
        $source = CatalogSource::find($this->sourceId);
        if ($source && $source->is_active) {
            $service->sync($source, $this->trigger);
        }
    }
}
