<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class PaymentLink extends Model
{
    protected $fillable = [
        'order_id', 'token', 'amount', 'currency', 'status', 'email', 'culqi_order_id',
        'expires_at', 'paid_at', 'created_by',
    ];

    protected $casts = [
        'amount' => 'float',
        'expires_at' => 'datetime',
        'paid_at' => 'datetime',
    ];

    public static function generateToken(): string
    {
        return Str::random(48);
    }

    public function order()
    {
        return $this->belongsTo(Order::class);
    }

    public function payments()
    {
        return $this->hasMany(Payment::class);
    }

    public function url(): string
    {
        return route('pay.show', $this->token);
    }

    public function amountInCents(): int
    {
        return (int) round($this->amount * 100);
    }

    public function isExpired(): bool
    {
        return $this->status === 'expired' || ($this->status === 'active' && $this->expires_at->isPast());
    }

    public function isPayable(): bool
    {
        return $this->status === 'active' && ! $this->expires_at->isPast();
    }
}
