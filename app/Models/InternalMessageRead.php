<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class InternalMessageRead extends Model
{
    public $timestamps = false;

    protected $fillable = ['internal_conversation_id', 'user_id', 'read_at'];

    protected $casts = ['read_at' => 'datetime'];
}