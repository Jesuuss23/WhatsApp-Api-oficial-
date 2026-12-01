<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Mensaje que sale por un número personal (Evolution). */
class PersonalMessage extends Model
{
    /** Orden de los estados: uno nunca retrocede. */
    public const RANK = ['queued' => 0, 'sending' => 1, 'sent' => 2, 'delivered' => 3, 'read' => 4];

    protected $fillable = [
        'personal_account_id', 'personal_chat_id', 'remote_jid', 'type', 'body', 'media_path', 'mime_type', 'filename',
        'source_message_id', 'user_id', 'status', 'evolution_message_id', 'error', 'attempts',
        'sent_at', 'delivered_at', 'read_at', 'failed_at',
    ];

    protected $casts = ['sent_at' => 'datetime', 'delivered_at' => 'datetime', 'read_at' => 'datetime', 'failed_at' => 'datetime'];

    public function account(): BelongsTo
    {
        return $this->belongsTo(PersonalAccount::class, 'personal_account_id');
    }

    public function chat(): BelongsTo
    {
        return $this->belongsTo(PersonalChat::class, 'personal_chat_id');
    }

    public function source(): BelongsTo
    {
        return $this->belongsTo(Message::class, 'source_message_id');
    }
}
