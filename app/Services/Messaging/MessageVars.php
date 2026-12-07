<?php

namespace App\Services\Messaging;

use App\Models\Contact;
use App\Models\Order;

/**
 * Datos que se pueden poner en avisos y campañas con {llave}.
 */
class MessageVars
{
    public const ORDER = [
        'cliente' => 'Nombre del cliente',
        'pedido' => 'Número de pedido',
        'total' => 'Total en soles',
        'detalle' => 'Productos del pedido',
        'repartidor' => 'Nombre del repartidor',
        'direccion' => 'Dirección',
        'distrito' => 'Distrito',
        'seguimiento' => 'Enlace para seguir el pedido',
        'motivo' => 'Motivo de «no entregado»',
        'negocio' => 'Nombre del negocio',
    ];

    public const CONTACT = [
        'nombre' => 'Nombre del cliente',
        'ultima_compra' => 'Fecha de su última compra',
        'negocio' => 'Nombre del negocio',
    ];

    public static function render(string $text, array $vars): string
    {
        return preg_replace_callback('/\{([a-z_]+)\}/', fn ($m) => array_key_exists($m[1], $vars) ? (string) $vars[$m[1]] : $m[0], $text);
    }

    public static function forOrder(Order $order): array
    {
        $order->loadMissing(['contact', 'repartidor']);
        $name = self::firstName($order->client_name ?: self::contactName($order->contact));

        return [
            'cliente' => $name,
            'nombre' => $name,
            'pedido' => (string) $order->id,
            'total' => number_format((float) $order->total, 2),
            'detalle' => mb_substr(str_replace("\n", ', ', (string) $order->order_details), 0, 300) ?: 'tu pedido',
            'repartidor' => $order->repartidor?->name ? self::firstName($order->repartidor->name) : 'nuestro repartidor',
            'direccion' => (string) ($order->address ?? ''),
            'distrito' => (string) ($order->district ?? ''),
            'seguimiento' => $order->exists ? $order->trackingUrl() : '',
            'motivo' => mb_strtolower(Order::FAILURE_REASONS[$order->failure_reason] ?? 'no pudimos ubicarte'),
            'negocio' => (string) config('app.name'),
        ];
    }

    public static function forContact(Contact $contact): array
    {
        $last = $contact->relationLoaded('lastOrder') ? $contact->lastOrder : Order::where('contact_id', $contact->id)
            ->whereNotIn('status', ['cancelado', 'rechazado'])->latest('id')->first();

        return [
            'nombre' => self::firstName(self::contactName($contact)),
            'cliente' => self::firstName(self::contactName($contact)),
            'ultima_compra' => $last ? $last->created_at->timezone('America/Lima')->format('d/m/Y') : 'hace tiempo',
            'negocio' => (string) config('app.name'),
        ];
    }

    private static function contactName(?Contact $contact): string
    {
        return (string) ($contact?->nombre_personalizado ?: $contact?->nombre_whatsapp ?: '');
    }

    /** "rosa maría pérez" → "Rosa". Sin nombre: "cliente". */
    private static function firstName(string $name): string
    {
        $first = trim(strtok(trim($name), ' ') ?: '');

        return $first !== '' ? mb_convert_case($first, MB_CASE_TITLE) : 'cliente';
    }
}
