<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class InternalMessage extends Model
{
    protected $fillable = ['internal_conversation_id', 'sender_id', 'body', 'attachment_path', 'mime_type'];
    protected $touches = ['conversation'];
    public function conversation()
    {
        return $this->belongsTo(InternalConversation::class, 'internal_conversation_id');
    }

    public function sender()
    {
        return $this->belongsTo(User::class, 'sender_id');
    }
}