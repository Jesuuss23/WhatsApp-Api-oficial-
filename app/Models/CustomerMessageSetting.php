<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Avisos automáticos al cliente. Cada aviso guarda:
 * enabled, text (si la ventana de 24 h está abierta), template {name, language, params[], header_url}
 * y, según el caso, delay_hours / delay_minutes.
 */
class CustomerMessageSetting extends Model
{
    use Concerns\SingleRow;

    public const EVENTS = [
        'order_confirmed' => 'Pedido confirmado',
        'order_preparing' => 'Pedido en preparación',
        'order_dispatched' => 'Pedido despachado',
        'order_on_route' => 'Pedido en camino',
        'order_arrived' => 'Repartidor llegó a la dirección',
        'order_delivered' => 'Pedido entregado',
        'order_failed' => 'Pedido no entregado',
        'cart_reminder' => 'Recordatorio de carrito',
        'survey' => 'Encuesta de satisfacción',
    ];

    /** Estado del pedido → aviso. */
    public const ORDER_EVENTS = [
        'aprobado_delivery' => 'order_confirmed',
        'en_ruta' => 'order_on_route',
        'entregado' => 'order_delivered',
        'no_entregado' => 'order_failed',
    ];

    /** Estado informado por el otro sistema → aviso. */
    public const FULFILLMENT_EVENTS = [
        'preparando' => 'order_preparing',
        'despachado' => 'order_dispatched',
    ];

    protected $fillable = ['events'];

    protected $casts = ['events' => 'array'];

    public static function current(): self
    {
        return static::singleRow();
    }

    public static function defaults(): array
    {
        $template = ['name' => null, 'language' => null, 'params' => [], 'header_url' => null];

        return [
            'order_confirmed' => [
                'enabled' => false,
                'text' => "✅ ¡Listo, {cliente}! Tu pedido #{pedido} está confirmado por S/ {total}. Te avisamos cuando salga a reparto.",
                'template' => $template,
            ],
            'order_preparing' => [
                'enabled' => false,
                'text' => "👩‍🍳 {cliente}, ya estamos preparando tu pedido #{pedido}.",
                'template' => $template,
            ],
            'order_dispatched' => [
                'enabled' => false,
                'text' => "📦 Tu pedido #{pedido} ya salió de nuestro local. Te avisamos cuando esté en camino.",
                'template' => $template,
            ],
            'order_on_route' => [
                'enabled' => false,
                'text' => "🛵 Tu pedido #{pedido} ya está en camino con {repartidor}. Síguelo aquí: {seguimiento}\nTen a la mano S/ {total} si pagas en efectivo.",
                'template' => $template,
            ],
            // Activo por defecto: es el aviso que el sistema ya enviaba al entregar.
            'order_arrived' => [
                'enabled' => false,
                'text' => "📍 Hola {cliente}, el repartidor llegó a la dirección para entregar tu pedido #{pedido}.",
                'template' => $template,
            ],
            'order_delivered' => [
                'enabled' => true,
                'text' => "✅ Tu pedido #{pedido} fue entregado. ¡Gracias por tu compra, {cliente}!",
                'template' => $template,
            ],
            'order_failed' => [
                'enabled' => false,
                'text' => "😕 {cliente}, hoy no pudimos entregar tu pedido #{pedido} ({motivo}). Te escribimos para coordinar otra entrega.",
                'template' => $template,
            ],
            'cart_reminder' => [
                'enabled' => false,
                'delay_hours' => 3,
                'text' => "Hola {nombre} 👋 ¿Pudiste revisar lo que conversamos? Si quieres, te ayudo a cerrar tu pedido ahora mismo.",
                'template' => $template,
            ],
            'survey' => [
                'enabled' => false,
                'delay_minutes' => 30,
                'text' => "¿Qué tal estuvo tu pedido #{pedido}, {cliente}? Califícanos del 1 al 5 (5 es excelente).",
                'template' => $template,
            ],
        ];
    }

    /** Configuración completa (lo guardado sobre los valores por defecto). */
    public function resolved(): array
    {
        $saved = $this->events ?? [];
        $out = [];

        foreach (static::defaults() as $key => $default) {
            $item = array_replace($default, $saved[$key] ?? []);
            $item['template'] = array_replace($default['template'], (array) ($saved[$key]['template'] ?? []));
            $out[$key] = $item;
        }

        return $out;
    }

    public function event(string $key): array
    {
        return $this->resolved()[$key];
    }
}
