<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class TagRuleKeyword extends Model
{
    public $timestamps = false;

    protected $fillable = ['tag_rule_id', 'palabra_clave', 'tipo_coincidencia'];

    public function rule()
    {
        return $this->belongsTo(TagRule::class, 'tag_rule_id');
    }
}