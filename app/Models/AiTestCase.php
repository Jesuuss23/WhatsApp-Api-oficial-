<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Conversación de prueba: mensajes del cliente y lo que se espera de la IA. */
class AiTestCase extends Model
{
    protected $fillable = ['name', 'turns', 'expect', 'is_active', 'created_by'];

    protected $casts = [
        'turns' => 'array',
        'expect' => 'array',
        'is_active' => 'boolean',
    ];

    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }
}
