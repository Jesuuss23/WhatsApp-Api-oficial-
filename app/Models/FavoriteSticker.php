<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class FavoriteSticker extends Model
{
    protected $fillable = ['user_id', 'ruta_archivo', 'nombre'];

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}