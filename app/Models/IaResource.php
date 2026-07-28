<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class IaResource extends Model
{
    protected $fillable = ['name', 'type', 'path', 'is_active'];
    protected $casts = ['is_active' => 'boolean'];

    public function sections()
    {
        return $this->belongsToMany(IaSection::class, 'ia_section_resource')
                    ->withPivot('order', 'is_active');
    }
}