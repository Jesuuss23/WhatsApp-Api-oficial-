<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Contact extends Model
{
    use HasFactory;

    protected $fillable = [
        'whatsapp_id',
        'nombre_whatsapp',
        'nombre_personalizado',
        'contador_sin_leer',
        'esta_intervenido',
        'marketing_opt_out_at',
        'opt_out_source',
    ];

    protected $casts = ['marketing_opt_out_at' => 'datetime'];

    public function conversations()
    {
        return $this->hasMany(Conversation::class);
    }

    public function messages()
    {
        return $this->hasMany(Message::class);
    }
    public function tags()
    {
        return $this->belongsToMany(Tag::class, 'contact_tag')->using(ContactTag::class);
    }

    public function notes()
    {
        return $this->hasMany(ContactNote::class)->latest();
    }

    public function orders()
    {
        return $this->hasMany(Order::class);
    }
}
