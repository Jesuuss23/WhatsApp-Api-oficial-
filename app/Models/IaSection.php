<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class IaSection extends Model
{
    protected $fillable = ['name', 'slug', 'description', 'is_active'];
    protected $casts = ['is_active' => 'boolean'];

    public function products()
    {
        return $this->belongsToMany(Product::class, 'ia_section_product');
    }

    public function resources()
    {
        return $this->belongsToMany(IaResource::class, 'ia_section_resource')
                    ->withPivot('order', 'is_active');
    }
}