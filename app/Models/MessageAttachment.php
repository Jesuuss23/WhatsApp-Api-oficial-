<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class MessageAttachment extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'message_id',
        'meta_media_id',
        'ruta_archivo',
        'nombre_original',
        'mime_type',
        'tamano_bytes',
    ];

    public function message()
    {
        return $this->belongsTo(Message::class);
    }
}