<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Número del proveedor conectado al CRM (su VoiceUrl apunta a nuestro webhook). */
class TelephonyNumber extends Model
{
    protected $fillable = [
        'provider', 'provider_sid', 'phone_number', 'friendly_name',
        'previous_voice_url', 'previous_voice_method', 'previous_status_callback', 'previous_connection_id',
        'is_active', 'configured_at', 'last_error',
    ];

    protected $casts = [
        'is_active' => 'boolean',
        'configured_at' => 'datetime',
    ];

    public function calls()
    {
        return $this->hasMany(Call::class);
    }
}
