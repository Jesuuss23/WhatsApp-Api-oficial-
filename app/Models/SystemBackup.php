<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SystemBackup extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = [
        'trigger', 'status', 'disk', 'path', 'size', 'checksum', 'error', 'duration_ms',
        'verified_at', 'verify_result', 'verify_message', 'pruned_at',
    ];

    protected $casts = [
        'size' => 'integer',
        'duration_ms' => 'integer',
        'verified_at' => 'datetime',
        'pruned_at' => 'datetime',
    ];

    public static function lastGood(): ?self
    {
        return static::where('status', 'ok')->whereNull('pruned_at')->latest('id')->first();
    }
}
