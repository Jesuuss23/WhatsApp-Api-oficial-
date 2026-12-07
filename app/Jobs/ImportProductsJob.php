<?php

namespace App\Jobs;

use App\Models\ProductImport;
use App\Services\Catalog\ProductImporter;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Throwable;

/** Guarda en segundo plano las filas elegidas de una importación de productos. */
class ImportProductsJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 300;

    public function __construct(public int $importId, public array $selected, public array $options = []) {}

    public function handle(ProductImporter $importer): void
    {
        $import = ProductImport::find($this->importId);
        if (! $import || ! in_array($import->status, ['queued', 'draft'], true)) {
            return;
        }
        $import->update(['status' => 'running']);

        $report = $importer->apply($import, $this->selected, $this->options);

        $import->update(['status' => 'done', 'report' => $report, 'finished_at' => now()]);
    }

    public function failed(?Throwable $e): void
    {
        ProductImport::whereKey($this->importId)->update([
            'status' => 'failed',
            'report' => json_encode(['error' => 'La importación se detuvo: '.mb_substr((string) $e?->getMessage(), 0, 300)]),
            'finished_at' => now(),
        ]);
    }
}
