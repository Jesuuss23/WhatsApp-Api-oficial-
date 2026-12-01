<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * URL que la IA puede consultar para responder (horarios, estado de un pedido
 * en otro sistema, preguntas frecuentes). La respuesta se guarda en caché.
 */
class InfoSource extends Model
{
    protected $fillable = [
        'name', 'description', 'url', 'auth_type', 'auth_header', 'auth_secret', 'needs_query',
        'cache_minutes', 'max_chars', 'is_active', 'last_used_at', 'last_error',
    ];

    protected $hidden = ['auth_secret'];

    protected $casts = [
        'auth_secret' => 'encrypted',
        'needs_query' => 'boolean',
        'is_active' => 'boolean',
        'last_used_at' => 'datetime',
    ];
}
