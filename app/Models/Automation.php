<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Automation extends Model
{
    protected $fillable = [
        'name',
        'tag_ids',
        'frequency_minutes',
        'is_active',
        'last_run_at',
        'last_message_direction',
    ];

    protected $casts = [
        'tag_ids'     => 'array',
        'is_active'   => 'boolean',
        'last_run_at' => 'datetime',
    ];

    /**
     * Relación con los pasos secuenciales de la automatización
     */
    public function steps()
    {
        return $this->hasMany(AutomationStep::class)->orderBy('step_order');
    }
}