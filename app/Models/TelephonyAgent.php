<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/** Agente que contesta llamadas desde el navegador. */
class TelephonyAgent extends Model
{
    /** Sin latido del navegador en este tiempo, el agente ya no se considera conectado. */
    public const ONLINE_SECONDS = 90;

    protected $fillable = ['user_id', 'provider', 'credential_id', 'sip_username', 'is_available', 'last_seen_at'];

    protected $casts = [
        'is_available' => 'boolean',
        'last_seen_at' => 'datetime',
    ];

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public static function for(User $user): self
    {
        return static::firstOrCreate(['user_id' => $user->id]);
    }

    /** Disponibles y con el teléfono web abierto ahora mismo. */
    public function scopeReachable(Builder $query): Builder
    {
        return $query->where('is_available', true)
            ->where('last_seen_at', '>=', now()->subSeconds(self::ONLINE_SECONDS))
            ->whereHas('user', fn ($u) => $u->where('activo', true));
    }

    /** Identidad del agente en Twilio (<Client>) y en el token del navegador. */
    public function identity(): string
    {
        return 'agent_'.$this->user_id;
    }
}
