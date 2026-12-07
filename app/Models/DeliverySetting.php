<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Punto de partida de los repartos (almacén o tienda). */
class DeliverySetting extends Model
{
    use Concerns\SingleRow;

    protected $fillable = [
        'depot_address', 'depot_lat', 'depot_lng', 'average_speed_kmh', 'distance_margin_percent', 'stop_service_minutes',
        'google_routes_key', 'google_routes_monthly_limit', 'google_routes_used', 'google_routes_month',
        'google_routes_last_error', 'google_routes_last_used_at',
    ];

    protected $hidden = ['google_routes_key'];

    protected $casts = [
        'google_routes_key' => 'encrypted',
        'google_routes_monthly_limit' => 'integer',
        'google_routes_used' => 'integer',
        'google_routes_last_used_at' => 'datetime',
        'depot_lat' => 'float',
        'depot_lng' => 'float',
        'average_speed_kmh' => 'float',
        'distance_margin_percent' => 'integer',
        'stop_service_minutes' => 'integer',
    ];

    public static function current(): self
    {
        return static::singleRow();
    }

    public function hasDepot(): bool
    {
        return $this->depot_lat !== null && $this->depot_lng !== null;
    }

    /** Consultas a Google usadas este mes (el contador se reinicia al cambiar de mes). */
    public function googleRoutesUsedThisMonth(): int
    {
        return $this->google_routes_month === now('America/Lima')->format('Y-m') ? (int) $this->google_routes_used : 0;
    }
}
