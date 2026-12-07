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
    'delivery_lat', 'delivery_lng', 'location_source', 'route_position', 'cash_collected', 'delivery_note',
    'offline_ref', 'delivery_synced_at', 'cash_settlement_id', 'internal_conversation_id',
    'delivery_run_id', 'delivery_window_start', 'delivery_window_end',
    'arrived_at', 'arrival_lat', 'arrival_lng', 'arrival_accuracy',
    'delivery_attempts', 'failed_at', 'failure_reason', 'failure_note', 'failure_ref', 'loaded_at', 'loaded_by',
    'tracking_token',
];

    /** Ubicaciones exactas; «distrito» es solo el centro del distrito. «pin» = confirmada en el mapa. */
    public const PRECISE_SOURCES = ['pin', 'whatsapp', 'enlace', 'manual'];

    public const LOCATION_SOURCES = [
        'pin' => 'Pin confirmado',
        'whatsapp' => 'Ubicación de WhatsApp',
        'enlace' => 'Enlace o coordenadas',
        'manual' => 'Escrita a mano',
        'distrito' => 'Centro del distrito',
    ];

    /** Motivos de «No entregado». */
    public const FAILURE_REASONS = [
        'no_responde' => 'Cliente no responde',
        'direccion' => 'Dirección incorrecta o no ubicada',
        'otro_horario' => 'Pidió otro horario',
        'rechazo' => 'Rechazó el pedido',
        'no_visitado' => 'No se llegó a visitar',
        'otro' => 'Otro motivo',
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
        'delivery_lat' => 'float',
        'delivery_lng' => 'float',
        'route_position' => 'integer',
        'cash_collected' => 'float',
        'delivery_synced_at' => 'datetime',
        'arrived_at' => 'datetime',
        'arrival_lat' => 'float',
        'arrival_lng' => 'float',
        'arrival_accuracy' => 'float',
        'delivery_attempts' => 'integer',
        'failed_at' => 'datetime',
        'loaded_at' => 'datetime',
    ];

    /** ¿Se cobra en la puerta (efectivo o contra entrega)? */
    /** Enlace del comprobante de pago (se agrega con ->append('payment_proof_url') donde se muestra). */
    public function getPaymentProofUrlAttribute(): ?string
    {
        return \App\Support\MediaStore::url($this->payment_proof_photo);
    }

    /** Horas que el enlace de seguimiento sigue abierto después de cerrarse el pedido. */
    public const TRACKING_HOURS_AFTER = 48;

    /** Enlace privado de seguimiento (se crea la primera vez que se pide). */
    public function trackingUrl(): string
    {
        if (! $this->tracking_token) {
            $this->forceFill(['tracking_token' => \Illuminate\Support\Str::random(40)])->saveQuietly();
        }

        return route('tracking.show', $this->tracking_token);
    }

    public function paysOnDelivery(): bool
    {
        return in_array($this->paymentMethod?->type, \App\Services\Ai\AiToolbox::CASH_TYPES, true);
    }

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

    public function deliveryRun()
    {
        return $this->belongsTo(DeliveryRun::class, 'delivery_run_id');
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
