<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

/**
 * Una conexión de almacenamiento compatible con S3 (Amazon S3 o Cloudflare R2).
 * Solo una está activa: ahí van los archivos nuevos. Las demás siguen sirviendo
 * los archivos que ya guardaron. Sin ninguna activa se usa el disco local.
 */
class StorageConfig extends Model
{
    public const PROVIDERS = ['s3' => 'Amazon S3 (o compatible)', 'r2' => 'Cloudflare R2'];

    protected $fillable = [
        'name', 'provider', 'endpoint', 'region', 'bucket', 'access_key_id', 'secret_access_key',
        'public_url', 'use_path_style', 'is_active', 'read_only', 'last_checked_at', 'last_error',
    ];

    protected $hidden = ['access_key_id', 'secret_access_key'];

    protected $casts = [
        'access_key_id' => 'encrypted',
        'secret_access_key' => 'encrypted',
        'use_path_style' => 'boolean',
        'is_active' => 'boolean',
        'read_only' => 'boolean',
        'last_checked_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        // Las conexiones cambian qué disco usa cada archivo: se olvida lo armado en este proceso.
        $reset = fn () => app(\App\Services\Storage\MediaDisks::class)->forget();
        static::saved($reset);
        static::deleted($reset);
    }

    public function files(): HasMany
    {
        return $this->hasMany(MediaFile::class);
    }

    public static function active(): ?self
    {
        return static::query()->where('is_active', true)->first();
    }

    /** Deja esta conexión como la única activa (o ninguna, para volver al disco local). */
    public static function activate(?self $config): void
    {
        DB::transaction(function () use ($config) {
            static::query()->where('is_active', true)->update(['is_active' => false]);
            $config?->forceFill(['is_active' => true, 'read_only' => false])->save();
        });
    }

    /** Configuración de disco «s3» de Laravel para Storage::build(). */
    public function diskConfig(): array
    {
        return array_filter([
            'driver' => 's3',
            'key' => $this->access_key_id,
            'secret' => $this->secret_access_key,
            'region' => $this->region ?: ($this->provider === 'r2' ? 'auto' : 'us-east-1'),
            'bucket' => $this->bucket,
            'endpoint' => $this->endpoint ?: null,
            'url' => $this->public_url ? rtrim($this->public_url, '/') : null,
            'use_path_style_endpoint' => $this->use_path_style,
            'visibility' => 'private',
            'throw' => true,
            'report' => false,
        ], fn ($v) => $v !== null);
    }

    public function maskedKey(): string
    {
        $key = (string) $this->access_key_id;

        return strlen($key) > 4 ? str_repeat('•', 6).substr($key, -4) : '';
    }
}
