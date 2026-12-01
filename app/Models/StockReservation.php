<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Unidades apartadas para un pedido que todavía no se confirma. */
class StockReservation extends Model
{
    protected $fillable = ['order_id', 'product_id', 'quantity', 'expires_at'];

    protected $casts = [
        'quantity' => 'float',
        'expires_at' => 'datetime',
    ];

    public function scopeActive($query)
    {
        return $query->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()));
    }

    public function order()
    {
        return $this->belongsTo(Order::class);
    }

    public function product()
    {
        return $this->belongsTo(Product::class);
    }
}
