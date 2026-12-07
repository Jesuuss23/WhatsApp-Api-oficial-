<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ProductImport extends Model
{
    protected $fillable = ['user_id', 'filename', 'headers', 'rows', 'mapping', 'values', 'ai', 'status', 'report', 'finished_at'];

    protected $casts = [
        'headers' => 'array',
        'rows' => 'array',
        'mapping' => 'array',
        'values' => 'array',
        'ai' => 'array',
        'report' => 'array',
        'finished_at' => 'datetime',
    ];

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
