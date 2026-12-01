<?php

namespace App\Support;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

/**
 * Guarda archivos por su contenido (sha256): el mismo archivo subido o
 * recibido dos veces queda una sola vez en disco. Cada origen tiene su
 * carpeta raíz: «official/» (API oficial de Meta) y «evolution/» (WhatsApp
 * personal), para saber de dónde vino cada archivo.
 */
class MediaStore
{
    public const OFFICIAL = 'official';

    public const EVOLUTION = 'evolution';

    public static function putContents(string $contents, string $origin, string $folder, string $extension): string
    {
        $path = self::pathFor(hash('sha256', $contents), $origin, $folder, $extension);
        $disk = Storage::disk('public');
        if (! $disk->exists($path)) {
            $disk->put($path, $contents);
        }

        return $path;
    }

    public static function putUpload(UploadedFile $file, string $origin, string $folder): string
    {
        $extension = strtolower($file->guessExtension() ?: $file->getClientOriginalExtension() ?: 'bin');
        $path = self::pathFor(hash_file('sha256', $file->getRealPath()), $origin, $folder, $extension);
        $disk = Storage::disk('public');
        if (! $disk->exists($path)) {
            $disk->putFileAs(dirname($path), $file, basename($path));
        }

        return $path;
    }

    protected static function pathFor(string $hash, string $origin, string $folder, string $extension): string
    {
        $extension = preg_replace('/[^a-z0-9]/', '', strtolower($extension)) ?: 'bin';
        $folder = trim(preg_replace('#[^a-z0-9_/-]#', '', strtolower($folder)), '/');

        // Dos niveles por las primeras letras del hash para no llenar una sola carpeta.
        return "{$origin}/{$folder}/".substr($hash, 0, 2)."/{$hash}.{$extension}";
    }
}
