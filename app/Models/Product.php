<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Product extends Model
{
    protected $fillable = [
        'nombre', 'unidad', 'precio', 'descripcion', 'activo',
        'catalog_source_id', 'external_id', 'stock', 'categoria', 'imagen_url', 'synced_at',
    ];

    protected $casts = [
        'activo' => 'boolean',
        'precio' => 'float',
        'stock' => 'float',
        'synced_at' => 'datetime',
    ];

    protected $appends = ['is_external'];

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
        return $query->where('activo', true)->where(fn ($q) => $q->whereNull('stock')->orWhere('stock', '>', 0));
    }
}
