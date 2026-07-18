<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class TagRule extends Model
{
    protected $fillable = ['tag_id', 'disparador', 'activo'];

    protected $casts = [
        'activo' => 'boolean',
    ];

    public function tag()
    {
        return $this->belongsTo(Tag::class);
    }

    public function keywords()
    {
        return $this->hasMany(TagRuleKeyword::class);
    }
}