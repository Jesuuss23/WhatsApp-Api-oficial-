<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class EvolutionWebhookEvent extends Model
{
    protected $fillable = ['personal_account_id', 'event', 'payload', 'processed_at', 'error'];

    protected $casts = ['payload' => 'array', 'processed_at' => 'datetime'];
}
