<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SystemSetting extends Model
{
    use Concerns\SingleRow;

    protected $fillable = ['retention_messages_days', 'retention_media_days', 'retention_closed_contacts_days', 'last_pruned_at', 'last_prune_stats', 'superadmin_allowed_ips'];

    protected $casts = [
        'retention_messages_days' => 'integer',
        'retention_media_days' => 'integer',
        'retention_closed_contacts_days' => 'integer',
        'last_pruned_at' => 'datetime',
        'last_prune_stats' => 'array',
        'superadmin_allowed_ips' => 'array',
    ];

    public static function current(): self
    {
        return static::singleRow();
    }
}
