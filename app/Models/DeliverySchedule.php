<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class DeliverySchedule extends Model
{
    protected $fillable = [
        'name',
        'weekday',
        'departure_time',
        'cutoff_time',
        'cutoff_days_before',
        'max_stops',
        'is_active',
    ];

    protected $casts = [
        'weekday' => 'integer',
        'cutoff_days_before' => 'integer',
        'max_stops' => 'integer',
        'is_active' => 'boolean',
    ];

    public function exceptions(): HasMany
    {
        return $this->hasMany(DeliveryScheduleException::class, 'schedule_id');
    }
}
