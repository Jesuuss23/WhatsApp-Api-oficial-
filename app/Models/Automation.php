<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Automation extends Model
{
    protected $fillable = [
        'name', 'tag_ids', 'message_text', 'template_name', 'language',
        'delay_minutes', 'use_ia_for_message', 'ia_window_messages', 'is_active',
        'frequency_minutes', 'last_run_at', 'last_message_direction', 'attachment_path', 'ia_prompt'
    ];

    protected $casts = [
        'tag_ids'            => 'array',
        'is_active'           => 'boolean',
        'use_ia_for_message' => 'boolean',
        'last_run_at' => 'datetime',
    ];
}