<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class QuickReply extends Model
{
    protected $fillable = [
        'atajo',
        'tipo',
        'mensaje',
        'titulo',
        'category_id',
        'archivo_id',
        'activo',
        'link_id',
    ];

    protected $casts = [
        'activo' => 'boolean',
    ];

    public function category()
    {
        return $this->belongsTo(QuickReplyCategory::class, 'category_id');
    }

    public function archivo()
    {
        return $this->belongsTo(ArchivoComando::class, 'archivo_id');
    }
    public function link()
    {
        return $this->belongsTo(LinkComando::class, 'link_id');
    }
}