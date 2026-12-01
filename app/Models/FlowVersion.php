<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class FlowVersion extends Model
{
    protected $fillable = ['flow_id', 'version', 'graph', 'note', 'published_by'];

    protected $casts = ['graph' => 'array'];

    public function flow()
    {
        return $this->belongsTo(Flow::class);
    }

    public function publisher()
    {
        return $this->belongsTo(User::class, 'published_by');
    }
}
