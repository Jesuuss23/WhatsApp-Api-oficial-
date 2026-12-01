<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class FlowRun extends Model
{
    public const ACTIVE = ['running', 'waiting'];

    protected $fillable = [
        'flow_id', 'flow_version_id', 'conversation_id', 'status', 'is_test', 'graph',
        'current_node_id', 'waiting_for', 'wait_until', 'variables', 'trigger_data',
        'steps_count', 'messages_sent', 'error', 'finished_at',
    ];

    protected $casts = [
        'is_test' => 'boolean',
        'graph' => 'array',
        'variables' => 'array',
        'trigger_data' => 'array',
        'wait_until' => 'datetime',
        'finished_at' => 'datetime',
    ];

    public function flow()
    {
        return $this->belongsTo(Flow::class);
    }

    public function version()
    {
        return $this->belongsTo(FlowVersion::class, 'flow_version_id');
    }

    public function conversation()
    {
        return $this->belongsTo(Conversation::class);
    }

    public function steps()
    {
        return $this->hasMany(FlowRunStep::class)->orderBy('id');
    }

    /** Grafo con el que corre: el de la versión publicada o el borrador en pruebas. */
    public function resolveGraph(): array
    {
        return $this->graph ?? $this->version?->graph ?? ['nodes' => [], 'edges' => []];
    }
}
