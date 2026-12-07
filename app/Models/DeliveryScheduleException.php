<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DeliveryScheduleException extends Model
{
    protected $fillable = [
        'exception_date',
        'kind',
        'schedule_id',
        'name',
        'departure_time',
        'cutoff_time',
        'cutoff_days_before',
        'max_stops',
        'note',
    ];

    protected $casts = [
        'exception_date' => 'date',
        'schedule_id' => 'integer',
        'cutoff_days_before' => 'integer',
        'max_stops' => 'integer',
    ];

    public function schedule(): BelongsTo
    {
        return $this->belongsTo(DeliverySchedule::class);
    }
}
