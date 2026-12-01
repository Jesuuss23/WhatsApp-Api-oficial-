<?php

namespace App\Services\Storage;

use App\Models\StorageConfig;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * Resuelve el disco de cada archivo según la conexión con la que se guardó.
 * Sin conexión (null) es el disco local «public». Los discos se arman con
 * Storage::build() una vez por proceso y se rearman si la conexión cambia.
 */
class MediaDisks
{
    public const LOCAL_DISK = 'public';

    /** @var array<string, Filesystem> */
    protected array $built = [];

    /** @var array<int, StorageConfig|null> */
    protected array $configs = [];

    public function for(StorageConfig|int|null $config): Filesystem
    {
        $config = $this->resolve($config);
        if (! $config) {
            return Storage::disk(self::LOCAL_DISK);
        }
        $key = $config->id.':'.$config->updated_at?->getTimestamp();

        return $this->built[$key] ??= $this->build($config);
    }

    /** La conexión donde se guardan los archivos nuevos (null = disco local). */
    public function activeConfig(): ?StorageConfig
    {
        return StorageConfig::active();
    }

    public function url(StorageConfig|int|null $config, string $path, int $minutes = 60): string
    {
        $config = $this->resolve($config);
        if (! $config) {
            return asset('storage/'.ltrim($path, '/'));
        }
        if ($config->public_url) {
            return rtrim($config->public_url, '/').'/'.ltrim($path, '/');
        }

        return $this->for($config)->temporaryUrl($path, now()->addMinutes($minutes));
    }

    /**
     * Prueba real: sube, lee y borra un archivo pequeño. Devuelve null si todo
     * salió bien o el motivo en palabras simples.
     */
    public function test(StorageConfig $config): ?string
    {
        $path = '.crm-check/'.Str::random(12).'.txt';
        $contents = 'crm-check '.now()->toIso8601String();
        try {
            $disk = $this->build($config);
            $disk->put($path, $contents);
            $ok = $disk->get($path) === $contents;
            $disk->delete($path);

            return $ok ? null : 'El archivo de prueba se subió pero volvió distinto.';
        } catch (Throwable $e) {
            return self::explain($e);
        }
    }

    protected function build(StorageConfig $config): Filesystem
    {
        return Storage::build($config->diskConfig());
    }

    public function forget(): void
    {
        $this->built = [];
        $this->configs = [];
    }

    protected function resolve(StorageConfig|int|null $config): ?StorageConfig
    {
        if ($config === null || $config instanceof StorageConfig) {
            return $config;
        }

        return $this->configs[$config] ??= StorageConfig::find($config);
    }

    public static function explain(Throwable $e): string
    {
        $message = $e->getMessage();
        $previous = $e->getPrevious()?->getMessage() ?? '';
        $all = $message.' '.$previous;

        return match (true) {
            str_contains($all, 'InvalidAccessKeyId'), str_contains($all, 'SignatureDoesNotMatch'), str_contains($all, '403') => 'Las llaves no son válidas o no tienen permiso sobre ese bucket.',
            str_contains($all, 'NoSuchBucket'), str_contains($all, '404') => 'No existe un bucket con ese nombre en esa cuenta.',
            str_contains($all, 'Could not resolve host'), str_contains($all, 'cURL error') => 'No se pudo conectar al endpoint. Revisa la dirección.',
            default => mb_substr('No se pudo usar el almacenamiento: '.trim($previous ?: $message), 0, 300),
        };
    }
}
