<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class LinkPreview extends Model
{
    protected $fillable = [
        'url',
        'url_hash',
        'title',
        'description',
        'image',
        'domain',
        'processed_at',
    ];

    protected $casts = [
        'processed_at' => 'datetime',
    ];
}