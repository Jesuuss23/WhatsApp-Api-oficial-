<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class FlowRunStep extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['flow_run_id', 'node_id', 'node_type', 'label', 'status', 'output', 'detail'];

    public function run()
    {
        return $this->belongsTo(FlowRun::class, 'flow_run_id');
    }
}
