<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Chat o grupo de un número personal (destino para reenviar). */
class PersonalChat extends Model
{
    protected $fillable = ['personal_account_id', 'remote_jid', 'is_group', 'name', 'last_activity_at'];

    protected $casts = ['is_group' => 'boolean', 'last_activity_at' => 'datetime'];

    public function account(): BelongsTo
    {
        return $this->belongsTo(PersonalAccount::class, 'personal_account_id');
    }

    /** «51987654321@s.whatsapp.net» → «51987654321»; los grupos conservan su jid. */
    public function label(): string
    {
        return $this->name ?: ($this->is_group ? 'Grupo' : '+'.preg_replace('/@.*$/', '', $this->remote_jid));
    }
}
