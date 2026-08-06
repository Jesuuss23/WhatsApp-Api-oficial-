<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AutomationConversationProgress extends Model
{
    protected $table = 'automation_conversation_progress';

    protected $fillable = [
        'automation_id',
        'conversation_id',
        'last_step_order',
        'last_sent_at',
    ];

    protected $casts = [
        'last_sent_at' => 'datetime',
        'cancelled_at' => 'datetime',
    ];

    public function automation()
    {
        return $this->belongsTo(Automation::class);
    }

    public function conversation()
    {
        return $this->belongsTo(Conversation::class);
    }
}