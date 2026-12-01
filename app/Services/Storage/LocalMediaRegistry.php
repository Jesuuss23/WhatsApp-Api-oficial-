<?php

namespace App\Services\Storage;

use App\Models\MediaFile;
use App\Support\MediaStore;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

/**
 * Anota en «media_files» los archivos (del chat y del resto del sistema) que ya estaban en el disco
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

        // Todas las columnas que guardan rutas: chat, respuestas rápidas, pagos, pedidos, chat interno, IA.
        $paths = collect(MediaStore::REFERENCES)
            ->filter(fn ($ref) => Schema::hasTable($ref[0]))
            ->flatMap(fn ($ref) => DB::table($ref[0])->whereNotNull($ref[1])->distinct()->pluck($ref[1]))
            ->filter(fn ($p) => filled($p) && ! str_starts_with($p, 'http') && ! str_contains($p, '..'))
            ->map(fn ($p) => MediaStore::normalize($p))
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
