<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Reparto automático de chats entre asesores (Plan 14). */
class ChatRoutingSetting extends Model
{
    use Concerns\SingleRow;

    protected $fillable = ['is_active', 'default_max_chats', 'alert_after_minutes'];

    protected $casts = [
        'is_active' => 'boolean',
        'default_max_chats' => 'integer',
        'alert_after_minutes' => 'integer',
    ];

    public static function current(): self
    {
        return static::singleRow();
    }
}
