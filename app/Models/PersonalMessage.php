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
        'source_message_id', 'message_id', 'user_id', 'status', 'evolution_message_id', 'error', 'attempts',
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

    /** Mensaje de la bandeja de chats que este envío representa. */
    public function inboxMessage(): BelongsTo
    {
        return $this->belongsTo(Message::class, 'message_id');
    }

    protected static function booted(): void
    {
        static::updated(function (self $sent) {
            if ($sent->message_id && $sent->wasChanged(['status', 'evolution_message_id'])) {
                $sent->syncInbox();
            }
        });
    }

    /** Lleva el estado del envío (en cola, enviado, entregado, leído, fallido) al mensaje del chat. */
    public function syncInbox(): void
    {
        $message = $this->inboxMessage;
        if (! $message) {
            return;
        }
        $estado = match ($this->status) {
            'sent' => 'sent',
            'delivered' => 'delivered',
            'read' => 'read',
            'failed' => 'failed',
            default => 'pending',
        };
        $changes = ['estado' => $estado];
        if ($this->evolution_message_id && ! $message->meta_message_id && ! Message::where('meta_message_id', 'evo:'.$this->evolution_message_id)->exists()) {
            $changes['meta_message_id'] = 'evo:'.$this->evolution_message_id;
        }
        if ($estado === 'sent' && ! $message->sent_at) {
            $changes['sent_at'] = $this->sent_at ?? now();
        }
        if ($estado === 'failed') {
            $changes += ['error_code' => 'evolution', 'error_message' => mb_substr((string) $this->error, 0, 500), 'failed_at' => $this->failed_at ?? now()];
        }
        Message::withoutTouching(fn () => $message->update($changes));
        \App\Events\MessageStatusUpdated::dispatch($message);
    }
}
