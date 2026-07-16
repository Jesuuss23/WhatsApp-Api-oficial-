<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class QuickReplyCategory extends Model
{
    protected $fillable = ['nombre', 'icono'];

    public function quickReplies()
    {
        return $this->hasMany(QuickReply::class, 'category_id');
    }
}