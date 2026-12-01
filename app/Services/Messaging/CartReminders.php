<?php

namespace App\Services\Messaging;

use App\Models\AiTurn;
use App\Models\Conversation;
use App\Models\CustomerMessageSetting;
use App\Models\Message;
use App\Models\Order;
use Illuminate\Support\Carbon;

/**
 * Recordatorio de carrito: la IA buscó productos o cotizó el envío, el cliente
 * dejó de escribir hace X horas y no hizo el pedido. Se envía una sola vez por
 * cotización, y nunca a quien pidió no recibir promociones.
 */
class CartReminders
{
    /** Herramientas de la IA que cuentan como "cotizó". */
    public const QUOTE_TOOLS = ['buscar_productos', 'consultar_delivery'];

    public function __construct(private CustomerNotifier $notifier) {}

    /** @return int recordatorios enviados */
    public function run(): int
    {
        $event = CustomerMessageSetting::current()->event('cart_reminder');
        if (! $event['enabled']) {
            return 0;
        }

        $delay = min(23, max(1, (int) ($event['delay_hours'] ?? 3)));
        $limit = now()->subHours($delay);

        $quotes = AiTurn::query()
            ->where('is_simulation', false)->where('status', 'ok')->whereNotNull('conversation_id')
            ->whereBetween('created_at', [now()->subHours(48), $limit])
            ->where(function ($q) {
                foreach (self::QUOTE_TOOLS as $tool) {
                    $q->orWhere('tool_calls', 'like', '%"'.$tool.'"%');
                }
            })
            ->selectRaw('conversation_id, MAX(created_at) as quoted_at')
            ->groupBy('conversation_id')
            ->limit(200)
            ->get();

        $sent = 0;

        foreach ($quotes as $quote) {
            $quotedAt = Carbon::parse($quote->quoted_at);
            $conversation = Conversation::with('contact')->find($quote->conversation_id);

            if (! $conversation || ! $conversation->contact || $conversation->estado === 'humano'
                || ($conversation->cart_reminded_at && $conversation->cart_reminded_at->gte($quotedAt))
                || $conversation->contact->marketing_opt_out_at
                || ! CustomerNotifier::reachable($conversation->contact)) {
                continue;
            }

            $lastIncoming = Message::where('conversation_id', $conversation->id)->where('direccion', 'incoming')->max('created_at');
            if ($lastIncoming && Carbon::parse($lastIncoming)->gt($limit)) {
                continue; // el cliente sigue conversando
            }

            $ordered = Order::where('conversation_id', $conversation->id)
                ->where('created_at', '>=', $quotedAt->copy()->subMinutes(30))->exists();

            // Se marca aunque no se pueda enviar, para no reintentar cada minuto.
            Conversation::withoutTimestamps(fn () => $conversation->forceFill(['cart_reminded_at' => now()])->save());

            if ($ordered) {
                continue;
            }

            $result = $this->notifier->send($conversation, $event, MessageVars::forContact($conversation->contact));
            $sent += $result['status'] !== 'skipped' ? 1 : 0;
        }

        return $sent;
    }
}
