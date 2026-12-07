<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Product extends Model
{
    /** Unidades de medida: kg se vende por peso; el resto, por cantidad entera. */
    public const UNITS = ['kg' => 'Kilogramo (kg)', 'g' => 'Gramo (g)', 'unidad' => 'Unidad', 'paquete' => 'Paquete', 'caja' => 'Caja', 'litro' => 'Litro'];

    /** activo: se vende · inactivo: oculto · agotado: visible pero no se vende. */
    public const STATES = ['activo' => 'Activo', 'inactivo' => 'Inactivo', 'agotado' => 'Agotado'];

    protected $fillable = [
        'sku', 'nombre', 'presentacion', 'unidad', 'unidad_medida', 'precio', 'descripcion', 'activo', 'estado',
        'catalog_source_id', 'external_id', 'stock', 'categoria', 'imagen_url', 'synced_at',
    ];

    protected $casts = [
        'activo' => 'boolean',
        'precio' => 'float',
        'stock' => 'float',
        'synced_at' => 'datetime',
    ];

    protected $appends = ['is_external'];

    protected static function booted(): void
    {
        // «unidad» (kilo o unidad) es lo que usan pedidos, stock y la IA para las cantidades.
        static::saving(function (self $product) {
            if ($product->isDirty('unidad_medida') && $product->unidad_medida) {
                $product->unidad = $product->unidad_medida === 'kg' ? 'kilo' : 'unidad';
            } elseif (! $product->unidad_medida && $product->unidad) {
                $product->unidad_medida = $product->unidad === 'kilo' ? 'kg' : 'unidad';
            }

            // «activo» sigue indicando si el producto está a la venta o oculto.
            if ($product->isDirty('estado')) {
                $product->activo = $product->estado !== 'inactivo';
            } elseif ($product->isDirty('activo')) {
                $product->estado = $product->activo ? ($product->estado === 'inactivo' ? 'activo' : ($product->estado ?? 'activo')) : 'inactivo';
            }
        });
    }

    public function isSoldOut(): bool
    {
        return $this->estado === 'agotado';
    }

    public function iaSections()
    {
        return $this->belongsToMany(IaSection::class, 'ia_section_product');
    }

    public function catalogSource()
    {
        return $this->belongsTo(CatalogSource::class);
    }

    /** Los productos externos son de solo lectura: los cambia el otro sistema. */
    public function getIsExternalAttribute(): bool
    {
        return $this->catalog_source_id !== null;
    }

    /** null = el negocio no controla stock de este producto. */
    public function tracksStock(): bool
    {
        return $this->stock !== null;
    }

    public function scopeAvailable($query)
    {
        return $query->where('activo', true)->where('estado', '!=', 'agotado')->where(fn ($q) => $q->whereNull('stock')->orWhere('stock', '>', 0));
    }
}
