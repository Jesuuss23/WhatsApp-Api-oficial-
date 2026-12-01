<?php

namespace App\Models;

use App\Services\Storage\MediaDisks;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Registro central de un archivo: dónde quedó guardado (conexión + ruta) y su
 * huella sha256, para no volver a subir el mismo archivo.
 */
class MediaFile extends Model
{
    protected $fillable = ['storage_config_id', 'file_path', 'sha256_hash', 'mime_type', 'size'];

    protected $casts = ['size' => 'integer'];

    public function storageConfig(): BelongsTo
    {
        return $this->belongsTo(StorageConfig::class);
    }

    public function isLocal(): bool
    {
        return $this->storage_config_id === null;
    }

    /** El disco con el que se guardó, aunque ya no sea la conexión activa. */
    public function disk(): Filesystem
    {
        return app(MediaDisks::class)->for($this->storage_config_id ? $this->storageConfig : null);
    }

    public function contents(): ?string
    {
        return $this->disk()->get($this->file_path);
    }

    /** Enlace para ver o descargar. En un bucket privado es un enlace firmado que vence. */
    public function url(int $minutes = 60): string
    {
        return app(MediaDisks::class)->url($this->storage_config_id ? $this->storageConfig : null, $this->file_path, $minutes);
    }
}
