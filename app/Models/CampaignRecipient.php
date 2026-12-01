<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CampaignRecipient extends Model
{
    protected $fillable = [
        'campaign_id', 'contact_id', 'message_id', 'status', 'skip_reason',
        'sent_at', 'replied_at', 'unsubscribed_at', 'order_id',
    ];

    protected $casts = [
        'sent_at' => 'datetime',
        'replied_at' => 'datetime',
        'unsubscribed_at' => 'datetime',
    ];

    public function campaign()
    {
        return $this->belongsTo(Campaign::class);
    }

    public function contact()
    {
        return $this->belongsTo(Contact::class);
    }

    public function message()
    {
        return $this->belongsTo(Message::class);
    }

    public function order()
    {
        return $this->belongsTo(Order::class);
    }
}
