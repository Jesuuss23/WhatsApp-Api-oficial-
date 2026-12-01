<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * Conexión de salida con el otro sistema: a qué URL se envían los pedidos,
 * qué eventos y con qué secreto se firman (el mismo firma los avisos de vuelta).
 */
class OrderSyncSetting extends Model
{
    use Concerns\SingleRow;

    public const EVENTS = [
        'order.created' => 'Pedido registrado (todavía sin pagar)',
        'order.confirmed' => 'Pedido confirmado (pasa a «Aprobado para delivery»)',
        'order.status_changed' => 'Cualquier cambio de estado',
        'order.cancelled' => 'Pedido cancelado o rechazado (si ya se había enviado)',
    ];

    public const DEFAULT_EVENTS = ['order.confirmed', 'order.cancelled'];

    protected $fillable = [
        'is_active', 'url', 'auth_type', 'auth_header', 'auth_secret', 'signing_secret', 'events',
        'reserve_minutes', 'last_success_at', 'last_failure_at', 'last_error', 'consecutive_failures',
    ];

    protected $hidden = ['auth_secret', 'signing_secret'];

    protected $casts = [
        'is_active' => 'boolean',
        'auth_secret' => 'encrypted',
        'signing_secret' => 'encrypted',
        'events' => 'array',
        'reserve_minutes' => 'integer',
        'last_success_at' => 'datetime',
        'last_failure_at' => 'datetime',
    ];

    public static function current(): self
    {
        $row = static::singleRow();
        if (blank($row->signing_secret)) {
            $row->forceFill(['signing_secret' => Str::random(40)])->save();
        }

        return $row;
    }

    public function enabledEvents(): array
    {
        return array_values(array_intersect(array_keys(self::EVENTS), $this->events ?? self::DEFAULT_EVENTS));
    }

    public function sends(string $event): bool
    {
        return $this->is_active && filled($this->url) && in_array($event, $this->enabledEvents(), true);
    }

    /** Firma HMAC-SHA256 de «timestamp.cuerpo», en el formato de las cabeceras. */
    public function sign(string $timestamp, string $body): string
    {
        return 'sha256='.hash_hmac('sha256', $timestamp.'.'.$body, (string) $this->signing_secret);
    }
}
