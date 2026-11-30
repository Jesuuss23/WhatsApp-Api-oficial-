<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Payment extends Model
{
    protected $fillable = [
        'order_id', 'payment_link_id', 'payment_method_id', 'provider', 'method', 'status', 'amount',
        'refunded_amount', 'currency', 'external_id', 'proof_path', 'failure_message', 'mode', 'raw',
        'reviewed_by', 'reviewed_at', 'paid_at',
    ];

    protected $casts = [
        'amount' => 'float',
        'refunded_amount' => 'float',
        'raw' => 'array',
        'reviewed_at' => 'datetime',
        'paid_at' => 'datetime',
    ];

    public function order()
    {
        return $this->belongsTo(Order::class);
    }

    public function link()
    {
        return $this->belongsTo(PaymentLink::class, 'payment_link_id');
    }

    public function paymentMethod()
    {
        return $this->belongsTo(PaymentMethod::class);
    }

    public function reviewer()
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function isChargeRefundable(): bool
    {
        return $this->provider === 'culqi'
            && str_starts_with((string) $this->external_id, 'chr_')
            && in_array($this->status, ['paid', 'partially_refunded'], true)
            && $this->refunded_amount < $this->amount;
    }
}
