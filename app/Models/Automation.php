<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Automatización por pasos del sistema anterior. Solo se conserva para migrarla
 * a un flujo visual (flows:import-automations).
 */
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

        public function flow()
    {
        return $this->hasOne(Flow::class, 'migrated_from_automation_id');
    }

    public function steps()
    {
        return $this->hasMany(AutomationStep::class)->orderBy('step_order');
    }
}