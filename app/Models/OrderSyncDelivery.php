<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/** Un envío de un evento de pedido al otro sistema, con sus intentos. */
class OrderSyncDelivery extends Model
{
    public const STATUSES = ['pending' => 'Pendiente', 'sent' => 'Enviado', 'failed' => 'Falló'];

    protected $fillable = [
        'uuid', 'order_id', 'event', 'payload', 'status', 'attempts', 'next_attempt_at',
        'last_status', 'last_error', 'response_excerpt', 'duration_ms', 'sent_at',
    ];

    protected $casts = [
        'payload' => 'array',
        'attempts' => 'integer',
        'last_status' => 'integer',
        'next_attempt_at' => 'datetime',
        'sent_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::creating(function (self $delivery) {
            $delivery->uuid ??= (string) Str::uuid();
        });
    }

    public function order()
    {
        return $this->belongsTo(Order::class);
    }
}
