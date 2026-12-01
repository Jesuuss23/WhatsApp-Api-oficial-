<?php

namespace App\Console\Commands;

use App\Services\Storage\LocalMediaRegistry;
use Illuminate\Console\Command;

/**
 * Anota en «media_files» los archivos del chat que ya estaban en el disco
 * local antes del registro central (con su huella sha256). Se puede correr
 * varias veces: lo ya anotado no se toca.
 */
class RegisterMediaFilesCommand extends Command
{
    protected $signature = 'media:register {--chunk=500}';

    protected $description = 'Registra en media_files los archivos del chat que están en el disco local';

    public function handle(LocalMediaRegistry $registry): int
    {
        $result = $registry->register((int) $this->option('chunk'));
        $this->info("Registrados: {$result['registered']}. Ya estaban: {$result['known']}. No encontrados en disco: {$result['missing']}.");

        return self::SUCCESS;
    }
}
