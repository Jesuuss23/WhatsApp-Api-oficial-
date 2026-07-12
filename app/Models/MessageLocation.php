<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class MessageLocation extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'message_id',
        'latitud',
        'longitud',
        'nombre_lugar',
        'direccion_lugar',
    ];

    public function message()
    {
        return $this->belongsTo(Message::class);
    }
}