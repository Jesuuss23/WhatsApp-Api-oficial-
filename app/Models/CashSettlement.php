<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Cierre de caja de un repartidor en un día. */
class CashSettlement extends Model
{
    protected $fillable = ['repartidor_id', 'date', 'orders_count', 'expected', 'collected', 'handed_over', 'difference', 'order_ids', 'note', 'closed_by'];

    protected $casts = [
        'date' => 'date',
        'expected' => 'float',
        'collected' => 'float',
        'handed_over' => 'float',
        'difference' => 'float',
        'order_ids' => 'array',
    ];

    public function repartidor()
    {
        return $this->belongsTo(User::class, 'repartidor_id');
    }

    public function closer()
    {
        return $this->belongsTo(User::class, 'closed_by');
    }
}
