<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class AiAlert extends Model
{
    use HasFactory;

    protected $guarded = [];

    /** Motivo de una derivación a un asesor (lo elige la IA o el sistema). */
    public const REASONS = [
        'precio' => 'Precio',
        'sin_cobertura' => 'Sin cobertura de delivery',
        'sin_stock' => 'Sin stock',
        'molesto' => 'Cliente molesto o reclamo',
        'pide_persona' => 'Pidió hablar con una persona',
        'pedido_especial' => 'Pedido especial o fuera del catálogo',
        'pago' => 'Pago por validar',
        'sin_cierre' => 'Límite de mensajes sin cerrar',
        'error_ia' => 'Error de la IA',
        'presupuesto' => 'Tope de gasto de la IA',
        'otro' => 'Otro',
    ];

    /** Los que la IA puede elegir al derivar. */
    public const AI_REASONS = ['precio', 'sin_cobertura', 'sin_stock', 'molesto', 'pide_persona', 'pedido_especial', 'otro'];

    /** Tipos de alerta que significan que la conversación pasó a un asesor. */
    public const HANDOFF_TYPES = ['derivacion_humana', 'limite_intercambios', 'error_ia', 'pago_revision', 'presupuesto_ia'];

    public function conversation()
    {
        return $this->belongsTo(Conversation::class);
    }

    public function order()
    {
        return $this->belongsTo(Order::class);
    }

    public function resolvedBy()
    {
        return $this->belongsTo(User::class, 'resolved_by_user_id');
    }
}