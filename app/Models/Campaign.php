<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Campaign extends Model
{
    public const STATUSES = [
        'draft' => 'Borrador',
        'scheduled' => 'Programada',
        'sending' => 'Enviando',
        'paused' => 'Pausada',
        'completed' => 'Terminada',
        'cancelled' => 'Cancelada',
    ];

    protected $fillable = [
        'name', 'status', 'template_name', 'template_language', 'params', 'header_url', 'filters',
        'per_minute', 'scheduled_at', 'started_at', 'finished_at', 'recipients_count', 'created_by',
    ];

    protected $casts = [
        'params' => 'array',
        'filters' => 'array',
        'per_minute' => 'integer',
        'recipients_count' => 'integer',
        'scheduled_at' => 'datetime',
        'started_at' => 'datetime',
        'finished_at' => 'datetime',
    ];

    public function recipients()
    {
        return $this->hasMany(CampaignRecipient::class);
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function template(): ?WhatsAppTemplate
    {
        return WhatsAppTemplate::findByKey($this->template_name, $this->template_language);
    }

    public function isEditable(): bool
    {
        return in_array($this->status, ['draft', 'scheduled'], true);
    }
}
