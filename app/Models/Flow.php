<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Flow extends Model
{
    protected $fillable = [
        'name', 'description', 'status', 'trigger_type', 'trigger_config', 'draft_graph',
        'published_version_id', 'reentry', 'cooldown_minutes', 'pause_ai', 'last_scheduled_at',
        'created_by', 'migrated_from_automation_id',
    ];

    protected $casts = [
        'trigger_config' => 'array',
        'draft_graph' => 'array',
        'pause_ai' => 'boolean',
        'cooldown_minutes' => 'integer',
        'last_scheduled_at' => 'datetime',
    ];

    public function versions()
    {
        return $this->hasMany(FlowVersion::class)->orderByDesc('version');
    }

    public function publishedVersion()
    {
        return $this->belongsTo(FlowVersion::class, 'published_version_id');
    }

    public function runs()
    {
        return $this->hasMany(FlowRun::class);
    }

    public function scopeActive($query)
    {
        return $query->where('status', 'active')->whereNotNull('published_version_id');
    }

    /** Cambios del borrador que aún no se publicaron. */
    public function hasUnpublishedChanges(): bool
    {
        return ! $this->publishedVersion || $this->publishedVersion->graph != $this->draft_graph;
    }
}
