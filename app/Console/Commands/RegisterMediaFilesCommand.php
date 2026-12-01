<?php

namespace App\Console\Commands;

use App\Models\MediaFile;
use App\Models\MessageAttachment;
use App\Models\PersonalMessage;
use App\Services\Storage\MediaDisks;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

/**
 * Anota en «media_files» los archivos del chat que ya estaban en el disco
 * local antes del registro central (con su huella sha256). Se puede correr
 * varias veces: lo ya anotado no se toca.
 */
class RegisterMediaFilesCommand extends Command
{
    protected $signature = 'media:register {--chunk=500}';

    protected $description = 'Registra en media_files los archivos del chat que están en el disco local';

    public function handle(): int
    {
        $disk = Storage::disk(MediaDisks::LOCAL_DISK);
        $registered = 0;
        $missing = 0;

        $paths = MessageAttachment::query()->whereNotNull('ruta_archivo')->distinct()->pluck('ruta_archivo')
            ->merge(PersonalMessage::query()->whereNotNull('media_path')->distinct()->pluck('media_path'))
            ->filter(fn ($p) => filled($p) && ! str_starts_with($p, 'http') && ! str_contains($p, '..'))
            ->unique()->values();

        foreach ($paths->chunk((int) $this->option('chunk')) as $chunk) {
            $known = MediaFile::whereIn('file_path', $chunk)->pluck('file_path')->flip();
            foreach ($chunk as $path) {
                if (isset($known[$path])) {
                    continue;
                }
                if (! $disk->exists($path)) {
                    $missing++;

                    continue;
                }
                MediaFile::firstOrCreate(['file_path' => $path], [
                    'storage_config_id' => null,
                    'sha256_hash' => hash_file('sha256', $disk->path($path)),
                    'mime_type' => $disk->mimeType($path) ?: null,
                    'size' => $disk->size($path),
                ]);
                $registered++;
            }
        }

        $this->info("Registrados: {$registered}. Ya estaban: ".($paths->count() - $registered - $missing).". No encontrados en disco: {$missing}.");

        return self::SUCCESS;
    }
}
