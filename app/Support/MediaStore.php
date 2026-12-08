<?php

namespace App\Support;

use App\Models\MediaFile;
use App\Services\Storage\MediaDisks;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Punto único para guardar y leer los archivos del chat.
 *
 * - Guarda por contenido (sha256): el mismo archivo subido o recibido varias
 *   veces queda una sola vez, aunque esté en otra conexión.
 * - Los nuevos van a la conexión de almacenamiento activa (S3 / R2) o, sin
 *   ninguna, al disco local «public». Cada origen tiene su carpeta raíz:
 *   «official/» (API oficial) y «evolution/» (WhatsApp personal).
 * - Para leer, la ruta basta: el registro «media_files» dice en qué conexión
 *   quedó. Una ruta sin registro es un archivo antiguo del disco local.
 */
class MediaStore
{
    public const OFFICIAL = 'official';

    public const EVOLUTION = 'evolution';

    /** Archivos del resto del sistema: respuestas rápidas, pagos, pedidos, chat interno, IA, flujos. */
    public const APP = 'app';

    /** Columnas que guardan rutas de archivos: un archivo se borra solo si ninguna lo usa. */
    public const REFERENCES = [
        ['message_attachments', 'ruta_archivo'],
        ['personal_messages', 'media_path'],
        ['favorite_stickers', 'ruta_archivo'],
        ['archivos_comandos', 'ruta_archivo'],
        ['payment_methods', 'qr_image'],
        ['orders', 'payment_proof_photo'],
        ['orders', 'delivery_evidence_photo'],
        ['payments', 'proof_path'],
        ['internal_messages', 'attachment_path'],
        ['ia_resources', 'path'],
        ['automation_steps', 'attachment_path'],
        ['calls', 'voicemail_path'],
        ['calls', 'recording_path'],
    ];

    /** Columnas JSON (grafos de flujos) que pueden nombrar archivos en sus nodos. */
    public const JSON_REFERENCES = [
        ['flows', 'draft_graph'],
        ['flow_versions', 'graph'],
    ];

    // ---------------------------------------------------------------- guardar

    public static function putContents(string $contents, string $origin, string $folder, string $extension): string
    {
        $hash = hash('sha256', $contents);
        if ($existing = self::existingByHash($hash)) {
            return $existing;
        }
        $path = self::pathFor($hash, $origin, $folder, $extension);
        $config = self::disks()->activeConfig();
        $disk = self::disks()->for($config);
        if (! $disk->exists($path)) {
            $disk->put($path, $contents);
        }
        self::record($path, $hash, null, strlen($contents), $config?->id);

        return $path;
    }

    public static function putUpload(UploadedFile $file, string $origin, string $folder): string
    {
        $hash = hash_file('sha256', $file->getRealPath());
        if ($existing = self::existingByHash($hash)) {
            return $existing;
        }
        $extension = strtolower($file->guessExtension() ?: $file->getClientOriginalExtension() ?: 'bin');
        $path = self::pathFor($hash, $origin, $folder, $extension);
        $config = self::disks()->activeConfig();
        $disk = self::disks()->for($config);
        if (! $disk->exists($path)) {
            $disk->putFileAs(dirname($path), $file, basename($path));
        }
        self::record($path, $hash, $file->getMimeType(), $file->getSize(), $config?->id);

        return $path;
    }

    /** Guarda un archivo local (por ejemplo, el resultado de ffmpeg) en una ruta exacta. */
    public static function storeFileAt(string $path, string $localFile, ?string $mime = null): MediaFile
    {
        $config = self::disks()->activeConfig();
        $stream = fopen($localFile, 'r');
        try {
            self::disks()->for($config)->writeStream($path, $stream);
        } finally {
            is_resource($stream) && fclose($stream);
        }

        return self::record($path, hash_file('sha256', $localFile), $mime, filesize($localFile) ?: null, $config?->id);
    }

    /** Anota el archivo en el registro central «media_files» (una fila por ruta). */
    public static function record(string $path, string $hash, ?string $mime = null, ?int $size = null, ?int $configId = null): MediaFile
    {
        $file = MediaFile::firstOrCreate(
            ['file_path' => $path],
            ['storage_config_id' => $configId, 'sha256_hash' => $hash, 'mime_type' => $mime ?: self::mimeFor($path), 'size' => $size],
        );
        self::disks()->remember($file->loadMissing('storageConfig'));

        return $file;
    }

    // ------------------------------------------------------------------- leer

    public static function file(?string $path): ?MediaFile
    {
        $path = self::normalize($path);

        return filled($path) ? self::disks()->file($path) : null;
    }

    /** Algunas rutas antiguas se guardaron como «/storage/carpeta/archivo». */
    public static function normalize(?string $path): ?string
    {
        if (blank($path) || str_starts_with($path, 'http')) {
            return $path;
        }

        return ltrim(preg_replace('#^/?storage/#', '', $path), '/');
    }

    /** El disco donde está esa ruta (la conexión con la que se guardó). */
    public static function disk(string $path): Filesystem
    {
        $path = self::normalize($path);
        $file = self::file($path);

        return $file ? $file->disk() : Storage::disk(MediaDisks::LOCAL_DISK);
    }

    public static function exists(?string $path): bool
    {
        $path = self::normalize($path);

        return filled($path) && ! str_contains($path, '..') && self::disk($path)->exists($path);
    }

    public static function get(string $path): ?string
    {
        $path = self::normalize($path);

        return self::disk($path)->get($path);
    }

    public static function preload(iterable $paths): void
    {
        self::disks()->preload($paths);
    }

    /**
     * Enlace para el panel. En un bucket privado pasa por el CRM
     * (/media/f/{id}), que redirige a un enlace firmado nuevo: así el chat
     * abierto por horas no se queda con enlaces vencidos.
     */
    public static function url(?string $path): ?string
    {
        if (blank($path)) {
            return null;
        }
        if (str_starts_with($path, 'http')) {
            return $path;
        }
        $path = self::normalize($path);
        $file = self::file($path);
        if (! $file || $file->isLocal()) {
            return asset('storage/'.ltrim($path, '/'));
        }
        if ($file->storageConfig?->public_url) {
            return $file->url();
        }

        return route('media.file', $file->id);
    }

    /** Enlace para un servicio externo (Meta descarga el archivo): firmado por 1 hora si el bucket es privado. */
    public static function externalUrl(string $path, int $minutes = 60): string
    {
        $path = self::normalize($path);
        $file = self::file($path);

        return $file ? $file->url($minutes) : asset('storage/'.ltrim($path, '/'));
    }

    /**
     * Da una ruta local del archivo a herramientas que la necesitan (ffmpeg,
     * transcripción). Si el archivo está en S3 / R2 se descarga a una carpeta
     * temporal y se borra al terminar, pase lo que pase.
     *
     * @template T
     *
     * @param  callable(string): T  $callback
     * @return T
     */
    public static function withLocalPath(string $path, callable $callback): mixed
    {
        $path = self::normalize($path);
        $file = self::file($path);
        if (! $file || $file->isLocal()) {
            return $callback(Storage::disk(MediaDisks::LOCAL_DISK)->path($path));
        }

        $extension = pathinfo($path, PATHINFO_EXTENSION);
        $temp = sys_get_temp_dir().'/crm-media-'.Str::random(20).($extension ? '.'.$extension : '');
        try {
            $source = $file->disk()->readStream($path);
            $target = fopen($temp, 'w');
            stream_copy_to_stream($source, $target);
            fclose($target);
            is_resource($source) && fclose($source);

            return $callback($temp);
        } finally {
            if (is_file($temp)) {
                @unlink($temp);
            }
        }
    }

    /**
     * Ruta de un archivo a partir del enlace que muestra el panel (la galería
     * devuelve enlaces, no rutas). Solo acepta archivos de nuestro almacenamiento.
     */
    public static function pathFromUrl(string $url): ?string
    {
        $local = rtrim(asset('storage'), '/').'/';
        if (str_starts_with($url, $local)) {
            $path = rawurldecode(substr($url, strlen($local)));

            return str_contains($path, '..') ? null : $path;
        }
        $proxy = rtrim(url('/media/f'), '/').'/';
        if (str_starts_with($url, $proxy) && ctype_digit($id = strtok(substr($url, strlen($proxy)), '?/'))) {
            return MediaFile::whereKey((int) $id)->value('file_path');
        }
        foreach (\App\Models\StorageConfig::whereNotNull('public_url')->get() as $config) {
            $prefix = rtrim($config->public_url, '/').'/';
            if (str_starts_with($url, $prefix)) {
                $path = rawurldecode(strtok(substr($url, strlen($prefix)), '?'));

                return MediaFile::where('storage_config_id', $config->id)->where('file_path', $path)->exists() ? $path : null;
            }
        }

        return null;
    }

    // ------------------------------------------------------------------ borrar

    /**
     * Borra el archivo solo si ya nadie lo usa: como los reenvíos comparten el
     * mismo archivo, borrar un mensaje no debe dejar sin imagen a los demás.
     */
    public static function release(?string $path): bool
    {
        $path = self::normalize($path);
        if (blank($path) || str_starts_with($path, 'http') || str_contains($path, '..')) {
            return false;
        }
        if (self::inUse($path)) {
            return false;
        }
        $deleted = self::disk($path)->delete($path);
        MediaFile::where('file_path', $path)->delete();
        self::disks()->forget();

        return $deleted;
    }

    public static function inUse(string $path): bool
    {
        foreach (self::REFERENCES as [$table, $column]) {
            if (Schema::hasTable($table) && DB::table($table)->whereIn($column, [$path, '/storage/'.$path])->exists()) {
                return true;
            }
        }
        foreach (self::JSON_REFERENCES as [$table, $column]) {
            if (Schema::hasTable($table) && DB::table($table)->where($column, 'like', '%'.str_replace('/', '%', $path).'%')->exists()) {
                return true;
            }
        }

        return false;
    }

    // ---------------------------------------------------------------- interno

    protected static function disks(): MediaDisks
    {
        return app(MediaDisks::class);
    }

    /** Si el mismo contenido ya está guardado (en cualquier conexión), se reutiliza esa ruta. */
    protected static function existingByHash(string $hash): ?string
    {
        $file = MediaFile::with('storageConfig')->where('sha256_hash', $hash)->orderBy('id')->first();
        if (! $file) {
            return null;
        }
        self::disks()->remember($file);

        return $file->file_path;
    }

    protected static function pathFor(string $hash, string $origin, string $folder, string $extension): string
    {
        $extension = preg_replace('/[^a-z0-9]/', '', strtolower($extension)) ?: 'bin';
        $folder = trim(preg_replace('#[^a-z0-9_/-]#', '', strtolower($folder)), '/');

        // Dos niveles por las primeras letras del hash para no llenar una sola carpeta.
        return "{$origin}/{$folder}/".substr($hash, 0, 2)."/{$hash}.{$extension}";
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
}
