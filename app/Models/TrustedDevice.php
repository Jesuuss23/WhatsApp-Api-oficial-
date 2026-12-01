<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TrustedDevice extends Model
{
    protected $fillable = ['user_id', 'token_hash', 'name', 'user_agent', 'ip_address', 'trusted_until', 'last_used_at'];

    protected $hidden = ['token_hash'];

    protected $casts = [
        'trusted_until' => 'datetime',
        'last_used_at' => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** No pide el código del celular mientras no venza. */
    public function isTrusted(): bool
    {
        return $this->trusted_until !== null && $this->trusted_until->isFuture();
    }
}
