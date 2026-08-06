<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AutomationStep extends Model
{
    protected $fillable = [
        'automation_id', 'step_order', 'message_text', 'template_name',
        'language', 'delay_minutes', 'use_ia_for_message', 'ia_prompt',
        'ia_window_messages', 'attachment_path', 'stop_on_response'
    ];

    protected $casts = [
        'use_ia_for_message' => 'boolean',
        'stop_on_response'   => 'boolean',
    ];

    public function automation()
    {
        return $this->belongsTo(Automation::class);
    }
}