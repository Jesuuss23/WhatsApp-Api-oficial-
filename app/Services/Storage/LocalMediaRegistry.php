<?php

namespace App\Services\Storage;

use App\Models\MediaFile;
use App\Models\MessageAttachment;
use App\Models\PersonalMessage;
use Illuminate\Support\Facades\Storage;

/**
 * Anota en «media_files» los archivos del chat que ya estaban en el disco
 * local antes del registro central, con su huella sha256. Idempotente.
 */
class LocalMediaRegistry
{
    /** @return array{registered: int, known: int, missing: int} */
    public function register(int $chunk = 500): array
    {
        $disk = Storage::disk(MediaDisks::LOCAL_DISK);
        $registered = 0;
        $missing = 0;

        $paths = MessageAttachment::query()->whereNotNull('ruta_archivo')->distinct()->pluck('ruta_archivo')
            ->merge(PersonalMessage::query()->whereNotNull('media_path')->distinct()->pluck('media_path'))
            ->filter(fn ($p) => filled($p) && ! str_starts_with($p, 'http') && ! str_contains($p, '..'))
            ->unique()->values();

        foreach ($paths->chunk($chunk) as $part) {
            $known = MediaFile::whereIn('file_path', $part)->pluck('file_path')->flip();
            foreach ($part as $path) {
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

        return ['registered' => $registered, 'known' => $paths->count() - $registered - $missing, 'missing' => $missing];
    }
}
