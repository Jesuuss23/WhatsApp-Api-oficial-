<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Tag extends Model
{
    protected $fillable = [
        'nombre',
        'color_hex',
    ];

    public function contacts()
    {
        return $this->belongsToMany(Contact::class, 'contact_tag')->using(ContactTag::class);
    }
    public function rules()
    {
        return $this->hasMany(TagRule::class);
    }
}