<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Laravel\Sanctum\HasApiTokens;

/**
 * Un sistema externo que usa la API (/api/v1). Sus tokens se guardan solo
 * como hash (Sanctum) y cada uno lleva los permisos de la integración.
 */
class ApiClient extends Model
{
    use HasApiTokens;

    public const ABILITIES = [
        'contacts:read' => 'Ver contactos',
        'contacts:write' => 'Crear y actualizar contactos',
        'conversations:read' => 'Ver conversaciones y mensajes',
        'messages:send' => 'Enviar mensajes de WhatsApp',
        'orders:read' => 'Ver pedidos',
    ];

    protected $fillable = ['name', 'description', 'abilities', 'is_active', 'created_by', 'last_used_at'];

    protected $casts = [
        'abilities' => 'array',
        'is_active' => 'boolean',
        'last_used_at' => 'datetime',
    ];

    /** Token nuevo: invalida los anteriores. Devuelve el texto plano (se muestra una sola vez). */
    public function issueToken(?int $days = null): string
    {
        $this->tokens()->delete();

        return $this->createToken('api', $this->abilities ?? [], $days ? now()->addDays($days) : null)->plainTextToken;
    }
}
