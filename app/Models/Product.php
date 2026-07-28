<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Product extends Model
{
    protected $fillable = ['nombre', 'unidad', 'precio', 'descripcion', 'activo'];

    public function iaSections()
    {
        return $this->belongsToMany(IaSection::class, 'ia_section_product');
    }

}