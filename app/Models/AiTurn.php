<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AiTurn extends Model
{
    protected $fillable = [
        'conversation_id', 'is_simulation', 'prompt_version_id', 'provider', 'model',
        'trigger_message_ids', 'input', 'tool_calls', 'reply', 'status', 'error',
        'input_tokens', 'output_tokens', 'cache_read_tokens', 'cache_write_tokens', 'cost', 'duration_ms',
    ];

    protected $casts = [
        'is_simulation' => 'boolean',
        'trigger_message_ids' => 'array',
        'input' => 'array',
        'tool_calls' => 'array',
        'cost' => 'float',
    ];

    public function conversation()
    {
        return $this->belongsTo(Conversation::class);
    }
}
