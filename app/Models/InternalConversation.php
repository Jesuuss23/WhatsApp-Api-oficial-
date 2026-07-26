<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class InternalConversation extends Model
{
    protected $fillable = ['title', 'is_group'];

    public function users()
    {
        return $this->belongsToMany(User::class, 'internal_conversation_user');
    }

    public function messages()
    {
        return $this->hasMany(InternalMessage::class);
    }
    public function reads()
    {
        return $this->hasMany(InternalMessageRead::class, 'internal_conversation_id');
    }
}