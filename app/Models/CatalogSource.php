<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * Conexión con el catálogo de otro sistema: de dónde se leen los productos,
 * cómo se autentica y qué campo del JSON corresponde a cada dato.
 */
class CatalogSource extends Model
{
    /** Campos del producto que se pueden mapear desde el JSON externo. */
    public const FIELDS = [
        'external_id' => ['label' => 'ID único', 'default' => 'id', 'required' => true],
        'nombre' => ['label' => 'Nombre', 'default' => 'nombre', 'required' => true],
        'precio' => ['label' => 'Precio', 'default' => 'precio', 'required' => true],
        'stock' => ['label' => 'Stock', 'default' => 'stock', 'required' => false],
        'unidad' => ['label' => 'Unidad (kilo o unidad)', 'default' => 'unidad', 'required' => false],
        'categoria' => ['label' => 'Categoría', 'default' => 'categoria', 'required' => false],
        'imagen_url' => ['label' => 'Imagen (URL)', 'default' => 'imagen', 'required' => false],
        'descripcion' => ['label' => 'Descripción', 'default' => 'descripcion', 'required' => false],
        'activo' => ['label' => 'Activo (true o false)', 'default' => 'activo', 'required' => false],
    ];

    protected $fillable = [
        'name', 'url', 'auth_type', 'auth_header', 'auth_secret', 'items_path', 'field_map',
        'sync_minutes', 'webhook_secret', 'is_active', 'last_synced_at', 'last_success_at',
        'last_error', 'last_count', 'consecutive_failures',
    ];

    protected $hidden = ['auth_secret', 'webhook_secret'];

    protected $casts = [
        'auth_secret' => 'encrypted',
        'webhook_secret' => 'encrypted',
        'field_map' => 'array',
        'is_active' => 'boolean',
        'last_synced_at' => 'datetime',
        'last_success_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::creating(function (self $source) {
            $source->webhook_secret ??= Str::random(40);
        });
    }

    public function products()
    {
        return $this->hasMany(Product::class);
    }

    public function syncs()
    {
        return $this->hasMany(CatalogSync::class)->latest('created_at');
    }

    /**
     * Mapa completo: lo guardado o, si el campo nunca se configuró, el nombre
     * por defecto. Un campo guardado vacío significa «no usar».
     */
    public function mapping(): array
    {
        $map = $this->field_map ?? [];

        return collect(self::FIELDS)->mapWithKeys(fn ($f, $key) => [
            $key => trim((string) (array_key_exists($key, $map) ? $map[$key] : $f['default'])),
        ])->all();
    }

    public function isDue(): bool
    {
        return $this->is_active && $this->sync_minutes > 0
            && (! $this->last_synced_at || $this->last_synced_at->lte(now()->subMinutes($this->sync_minutes)));
    }
}
