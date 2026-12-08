<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Pregunta al asistente de auditoría y su respuesta. */
class AuditQuestion extends Model
{
    protected $guarded = ['id'];

    protected $casts = [
        'context' => 'array',
        'tool_calls' => 'array',
        'cost' => 'float',
    ];

    public function audit()
    {
        return $this->belongsTo(Audit::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
