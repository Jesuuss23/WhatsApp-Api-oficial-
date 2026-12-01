<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class WebhookDelivery extends Model
{
    protected $fillable = ['uuid', 'webhook_endpoint_id', 'event', 'payload', 'status', 'attempts', 'next_attempt_at', 'last_status', 'last_error', 'response_excerpt', 'duration_ms', 'sent_at'];

    protected $casts = [
        'payload' => 'array',
        'attempts' => 'integer',
        'next_attempt_at' => 'datetime',
        'sent_at' => 'datetime',
    ];

    public function endpoint()
    {
        return $this->belongsTo(WebhookEndpoint::class, 'webhook_endpoint_id');
    }
}
