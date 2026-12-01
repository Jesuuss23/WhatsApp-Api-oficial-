<?php

namespace App\Support;

use App\Models\MediaFile;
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
        $hash = hash('sha256', $contents);
        $path = self::pathFor($hash, $origin, $folder, $extension);
        $disk = Storage::disk('public');
        if (! $disk->exists($path)) {
            $disk->put($path, $contents);
        }
        self::record($path, $hash, null, strlen($contents));

        return $path;
    }

    public static function putUpload(UploadedFile $file, string $origin, string $folder): string
    {
        $extension = strtolower($file->guessExtension() ?: $file->getClientOriginalExtension() ?: 'bin');
        $hash = hash_file('sha256', $file->getRealPath());
        $path = self::pathFor($hash, $origin, $folder, $extension);
        $disk = Storage::disk('public');
        if (! $disk->exists($path)) {
            $disk->putFileAs(dirname($path), $file, basename($path));
        }
        self::record($path, $hash, $file->getMimeType(), $file->getSize());

        return $path;
    }

    /**
     * Anota el archivo en el registro central «media_files» (una fila por ruta).
     * Por ahora todo se guarda en el disco local; la conexión activa de
     * almacenamiento se empieza a usar cuando el chat lea por este registro.
     */
    public static function record(string $path, string $hash, ?string $mime = null, ?int $size = null): MediaFile
    {
        return MediaFile::firstOrCreate(
            ['storage_config_id' => null, 'file_path' => $path],
            ['sha256_hash' => $hash, 'mime_type' => $mime ?: self::mimeFor($path), 'size' => $size],
        );
    }

    protected static function mimeFor(string $path): ?string
    {
        return match (strtolower(pathinfo($path, PATHINFO_EXTENSION))) {
            'jpg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp', 'gif' => 'image/gif',
            'mp4' => 'video/mp4', '3gp' => 'video/3gpp', 'ogg', 'opus' => 'audio/ogg', 'mp3' => 'audio/mpeg', 'm4a' => 'audio/mp4', 'aac' => 'audio/aac', 'amr' => 'audio/amr',
            'pdf' => 'application/pdf',
            default => null,
        };
    }

    protected static function pathFor(string $hash, string $origin, string $folder, string $extension): string
    {
        $extension = preg_replace('/[^a-z0-9]/', '', strtolower($extension)) ?: 'bin';
        $folder = trim(preg_replace('#[^a-z0-9_/-]#', '', strtolower($folder)), '/');

        // Dos niveles por las primeras letras del hash para no llenar una sola carpeta.
        return "{$origin}/{$folder}/".substr($hash, 0, 2)."/{$hash}.{$extension}";
    }
}
