<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class LinkComando extends Model
{
    protected $table = 'links_comandos';

    protected $fillable = [
        'url', 'titulo', 'descripcion', 'imagen', 'domain'
    ];

    public function quickReplies()
    {
        return $this->hasMany(QuickReply::class, 'link_id');
    }
}