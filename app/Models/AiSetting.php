<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class AiSetting extends Model
{
    use HasFactory;

    protected $fillable = [
        'id',
        'bot_name',
        'bot_role',
        'tone',
        'system_prompt',
        'is_global_active',
        'handoff_keywords',
    ];

    protected $casts = [
        'is_global_active' => 'boolean',
        'handoff_keywords' => 'array',
    ];
}