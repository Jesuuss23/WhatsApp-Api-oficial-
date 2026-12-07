<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Punto de partida de los repartos (almacén o tienda). */
class DeliverySetting extends Model
{
    use Concerns\SingleRow;

    protected $fillable = ['depot_address', 'depot_lat', 'depot_lng', 'average_speed_kmh', 'distance_margin_percent', 'stop_service_minutes'];

    protected $casts = [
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
}
