<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ArchivoComando extends Model
{
    protected $table = 'archivos_comandos';

    protected $fillable = [
        'nombre_original', 'ruta_archivo', 'mime_type', 'tamano_bytes', 'tipo_archivo'
    ];

    public function quickReplies()
    {
        return $this->hasMany(QuickReply::class, 'archivo_id');
    }

    protected $appends = ['url'];

    /** Enlace para ver el archivo, esté en el disco local o en S3 / R2. */
    public function getUrlAttribute(): ?string
    {
        return \App\Support\MediaStore::url($this->ruta_archivo);
    }
}