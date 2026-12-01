<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Order extends Model
{
    use HasFactory;

    protected $fillable = [
    'conversation_id', 'contact_id', 'seller_type', 'user_id', 'repartidor_id',
    'client_name', 'phone', 'address', 'district', 'reference', 'order_details',
    'subtotal', 'delivery_cost', 'total', 'payment_method_id', 'payment_proof_photo',
    'operation_number', 'status', 'context', 'referral_data', 'items', 'delivery_zone_id', 'paid_at',
    'delivery_evidence_photo', 'delivered_at', 'notified', 'survey_due_at', 'survey_sent_at', 'rating', 'rated_at',
    'external_ref', 'fulfillment_status', 'fulfillment_note', 'fulfillment_at', 'stock_committed_at',
];

    protected $casts = [
        'referral_data' => 'array',
        'items'         => 'array',
        'subtotal'      => 'float',
        'delivery_cost' => 'float',
        'total'         => 'float',
        'delivered_at'  => 'datetime',
        'paid_at'       => 'datetime',
        'notified'      => 'array',
        'survey_due_at' => 'datetime',
        'survey_sent_at' => 'datetime',
        'rated_at'      => 'datetime',
        'rating'        => 'integer',
        'fulfillment_at' => 'datetime',
        'stock_committed_at' => 'datetime',
    ];

    public function conversation()
    {
        return $this->belongsTo(Conversation::class);
    }

    public function contact()
    {
        return $this->belongsTo(Contact::class);
    }

    public function seller()
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function repartidor()
    {
        return $this->belongsTo(User::class, 'repartidor_id');
    }

    public function paymentMethod()
    {
        return $this->belongsTo(PaymentMethod::class);
    }

    public function internalMessages()
    {
        return $this->hasMany(OrderMessage::class);
    }
    public function internalConversation()
    {
        return $this->belongsTo(InternalConversation::class, 'internal_conversation_id');
    }

    public function payments()
    {
        return $this->hasMany(Payment::class);
    }

    public function paymentLinks()
    {
        return $this->hasMany(PaymentLink::class);
    }

    public function syncDeliveries()
    {
        return $this->hasMany(OrderSyncDelivery::class);
    }

    public function stockReservations()
    {
        return $this->hasMany(StockReservation::class);
    }

    public function aiAlerts()
    {
        return $this->hasMany(AiAlert::class);
    }
}
