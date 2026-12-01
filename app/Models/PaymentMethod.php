<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class PaymentMethod extends Model
{
    use HasFactory;

    protected $fillable = ['type', 'title', 'account_number', 'account_holder', 'instructions', 'qr_image', 'is_active', 'sort_order'];

    protected $casts = ['is_active' => 'boolean', 'sort_order' => 'integer'];

    protected $appends = ['qr_url'];

    public function getQrUrlAttribute(): ?string
    {
        return \App\Support\MediaStore::url($this->qr_image);
    }
}