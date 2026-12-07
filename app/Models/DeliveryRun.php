<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class DeliveryRun extends Model
{
    public const PLANNED = 'planned';
    public const IN_ROUTE = 'in_route';
    public const COMPLETED = 'completed';
    public const CANCELLED = 'cancelled';

    protected $fillable = [
        'delivery_date',
        'schedule_id',
        'schedule_exception_id',
        'name',
        'departure_time',
        'cutoff_time',
        'cutoff_days_before',
        'max_stops',
        'repartidor_id',
        'status',
        'started_at',
        'completed_at',
        'last_lat',
        'last_lng',
        'last_accuracy',
        'last_location_at',
    ];

    protected $casts = [
        'delivery_date' => 'date',
        'cutoff_days_before' => 'integer',
        'max_stops' => 'integer',
        'started_at' => 'datetime',
        'completed_at' => 'datetime',
        'last_lat' => 'float',
        'last_lng' => 'float',
        'last_accuracy' => 'float',
        'last_location_at' => 'datetime',
    ];

    public function schedule(): BelongsTo
    {
        return $this->belongsTo(DeliverySchedule::class);
    }

    public function exception(): BelongsTo
    {
        return $this->belongsTo(DeliveryScheduleException::class, 'schedule_exception_id');
    }

    public function courier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'repartidor_id');
    }

    public function orders(): HasMany
    {
        return $this->hasMany(Order::class, 'delivery_run_id');
    }
}
