<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Foto diaria del trabajo de un operador (la llena el job nocturno). */
class AgentDailyMetric extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['sales_amount' => 'float'];

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
