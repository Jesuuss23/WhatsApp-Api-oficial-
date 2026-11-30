<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CulqiEvent extends Model
{
    protected $fillable = ['event_id', 'type', 'payload', 'status', 'error', 'attempts', 'processed_at'];

    protected $casts = [
        'payload' => 'array',
        'processed_at' => 'datetime',
    ];
}
