<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Lo que pasó en un chat en un día: métricas calculadas y resumen de la IA. */
class DailyConversationSummary extends Model
{
    public const SENTIMENTS = ['positivo' => 'Positivo', 'neutral' => 'Neutral', 'negativo' => 'Negativo'];

    public const OUTCOMES = [
        'venta' => 'Venta',
        'resuelto' => 'Resuelto',
        'pendiente' => 'Pendiente',
        'reclamo' => 'Reclamo',
        'consulta' => 'Solo consulta',
        'sin_respuesta' => 'Sin respuesta',
    ];

    protected $guarded = ['id'];

    protected $casts = [
        'agent_ids' => 'array',
        'human_intervened' => 'boolean',
        'unanswered' => 'boolean',
        'orders_amount' => 'float',
        'cost' => 'float',
    ];

    public function conversation()
    {
        return $this->belongsTo(Conversation::class);
    }

    public function contact()
    {
        return $this->belongsTo(Contact::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
