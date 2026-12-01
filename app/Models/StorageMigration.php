<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Una migración de archivos existentes hacia otra conexión (o al disco local). */
class StorageMigration extends Model
{
    public const OPEN = ['pending', 'running', 'paused'];

    protected $fillable = [
        'target_storage_config_id', 'target_name', 'status', 'delete_source', 'total', 'moved', 'failed',
        'bytes_moved', 'last_media_file_id', 'errors', 'user_id', 'started_at', 'finished_at',
    ];

    protected $casts = [
        'delete_source' => 'boolean',
        'errors' => 'array',
        'started_at' => 'datetime',
        'finished_at' => 'datetime',
    ];

    public function target(): BelongsTo
    {
        return $this->belongsTo(StorageConfig::class, 'target_storage_config_id');
    }

    public function scopeOpen(Builder $query): Builder
    {
        return $query->whereIn('status', self::OPEN);
    }

    public function isOpen(): bool
    {
        return in_array($this->status, self::OPEN, true);
    }

    /** Archivos que todavía no están en la conexión destino. */
    public function pendingFiles(): Builder
    {
        $query = MediaFile::query();

        return $this->target_storage_config_id
            ? $query->where(fn ($q) => $q->whereNull('storage_config_id')->orWhere('storage_config_id', '!=', $this->target_storage_config_id))
            : $query->whereNotNull('storage_config_id');
    }

    public function addError(string $path, string $reason): void
    {
        $errors = $this->errors ?? [];
        array_unshift($errors, ['path' => $path, 'reason' => mb_substr($reason, 0, 200), 'at' => now()->toIso8601String()]);
        $this->errors = array_slice($errors, 0, 20);
    }

    public function toPanel(): array
    {
        return [
            'id' => $this->id,
            'target_name' => $this->target_name,
            'status' => $this->status,
            'delete_source' => $this->delete_source,
            'total' => $this->total,
            'moved' => $this->moved,
            'failed' => $this->failed,
            'bytes_moved' => (int) $this->bytes_moved,
            'errors' => $this->errors ?? [],
            'started_at' => $this->started_at?->toIso8601String(),
            'finished_at' => $this->finished_at?->toIso8601String(),
        ];
    }
}
