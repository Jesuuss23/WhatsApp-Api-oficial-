<?php

namespace App\Support;

use App\Models\DeliveryRun;
use App\Models\Message;
use App\Models\Order;
use App\Services\Alerts\AlertService;
use Illuminate\Support\Str;

/**
 * Avisos personales al celular (push) para quien tiene el trabajo en la mano:
 * el asesor del chat y el repartidor del pedido.
 */
class PushEvents
{
    /** El cliente escribió en un chat que atiende una persona. Como mucho uno cada 3 min por chat. */
    public static function customerMessage(Message $message): void
    {
        $conversation = $message->conversation;
        if (! $conversation?->user_id || $conversation->estado === 'cerrada') {
            return;
        }

        $contact = $message->contact;
        $name = $contact ? ($contact->nombre_personalizado ?: $contact->nombre_whatsapp ?: $contact->whatsapp_id) : 'Cliente';
        $text = filled($message->texto_cuerpo) ? Str::limit($message->texto_cuerpo, 140) : self::label($message->tipo);

        rescue(fn () => app(AlertService::class)->send('customer_message', $name, $text, [
            'users' => [$conversation->user_id],
            'url' => route('chat.show', $conversation->id, false),
            'data' => ['conversation_id' => $conversation->id],
            'throttle_key' => "conv-{$conversation->id}",
            'throttle_minutes' => 3,
        ]), report: true);
    }

    public static function deliveryAssigned(Order $order): void
    {
        // Los pedidos de una salida programada se avisan una sola vez, al asignar la salida.
        if ($order->delivery_run_id) {
            return;
        }

        rescue(fn () => app(AlertService::class)->send(
            'delivery_assigned',
            "Reparto: pedido #{$order->id}",
            trim(($order->client_name ?? '').($order->district ? " · {$order->district}" : '').($order->address ? " · {$order->address}" : ''), ' ·'),
            [
                'users' => [$order->repartidor_id],
                'url' => route('delivery.index', [], false),
                'data' => ['order_id' => $order->id],
            ],
        ), report: true);
    }

    /** Se asignó (o cambió) el repartidor de una salida programada. */
    public static function runAssigned(DeliveryRun $run): void
    {
        if (! $run->repartidor_id) {
            return;
        }

        rescue(fn () => app(AlertService::class)->send(
            'delivery_assigned',
            "Salida {$run->name}",
            $run->delivery_date->format('d/m/Y').' a las '.substr((string) $run->departure_time, 0, 5).' · '.$run->orders()->count().' pedido(s)',
            [
                'users' => [$run->repartidor_id],
                'url' => route('delivery.index', [], false),
                'data' => ['delivery_run_id' => $run->id],
            ],
        ), report: true);
    }

    private static function label(?string $type): string
    {
        return match ($type) {
            'image' => '📷 Foto',
            'audio' => '🎤 Audio',
            'video' => '🎬 Video',
            'document' => '📄 Documento',
            'location' => '📍 Ubicación',
            'sticker' => 'Sticker',
            default => 'Mensaje nuevo',
        };
    }
}
