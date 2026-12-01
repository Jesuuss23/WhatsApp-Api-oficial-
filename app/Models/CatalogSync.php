<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CatalogSync extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = [
        'catalog_source_id', 'trigger', 'status', 'received', 'created', 'updated',
        'deactivated', 'skipped', 'error', 'duration_ms',
    ];

    public function source()
    {
        return $this->belongsTo(CatalogSource::class, 'catalog_source_id');
    }
}
