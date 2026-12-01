<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ErrorReport extends Model
{
    public $timestamps = false;

    protected $fillable = ['fingerprint', 'exception', 'message', 'file', 'line', 'url', 'count', 'first_seen_at', 'last_seen_at', 'resolved_at'];

    protected $casts = [
        'first_seen_at' => 'datetime',
        'last_seen_at' => 'datetime',
        'resolved_at' => 'datetime',
    ];
}
