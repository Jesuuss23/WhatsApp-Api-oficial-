<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Message extends Model
{
    protected $fillable = [
        'conversation_id',
        'contact_id',
        'sender_wa_id',
        'sender_name',
        'whatsapp_account_id',
        'personal_account_id',
        'user_id',
        'meta_message_id',
        'direccion',
        'origin',
        'tipo',
        'estado',
        'texto_cuerpo',
        'reply_to_message_id',
        'quick_reply_id',
        'transcripcion',
        'referral_data',
        'client_id',
        'outbound_payload',
        'error_code',
        'error_message',
        'send_attempts',
        'sent_at',
        'delivered_at',
        'read_at',
        'failed_at',
        'interactive_reply_id',
    ];

    protected $touches = ['conversation'];
    protected $casts = [
        'referral_data' => 'array',
        'outbound_payload' => 'array',
        'sent_at' => 'datetime',
        'delivered_at' => 'datetime',
        'read_at' => 'datetime',
        'failed_at' => 'datetime',
    ];
    public function conversation()
    {
        return $this->belongsTo(Conversation::class);
    }

    public function contact()
    {
        return $this->belongsTo(Contact::class);
    }

    public function personalAccount()
    {
        return $this->belongsTo(PersonalAccount::class, 'personal_account_id');
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }
    public function attachments()
    {
        return $this->hasMany(MessageAttachment::class);
    }
    public function location()
    {
        return $this->hasOne(MessageLocation::class);
    }
    public function replyTo()
    {
        return $this->belongsTo(Message::class, 'reply_to_message_id');
    }
    public function quickReply()
    {
        return $this->belongsTo(QuickReply::class);
    }
}