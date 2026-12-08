<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Resumen semanal o mensual de un operador (o de todo el equipo si user_id es null). */
class PeriodSummary extends Model
{
    protected $guarded = ['id'];

    protected $casts = [
        'metrics' => 'array',
        'top_reasons' => 'array',
        'cost' => 'float',
    ];

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
