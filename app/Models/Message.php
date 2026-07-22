<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Message extends Model
{
    protected $fillable = [
        'conversation_id',
        'contact_id',
        'user_id',
        'meta_message_id',
        'direccion',
        'tipo',
        'estado',
        'texto_cuerpo',
        'reply_to_message_id',
        'quick_reply_id',
        'transcripcion',
        'referral_data'
    ];

    protected $touches = ['conversation'];
    protected $casts = [
        'referral_data' => 'array',
    ];
    public function conversation()
    {
        return $this->belongsTo(Conversation::class);
    }

    public function contact()
    {
        return $this->belongsTo(Contact::class);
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