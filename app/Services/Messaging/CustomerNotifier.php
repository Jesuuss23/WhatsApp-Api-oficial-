<?php

namespace App\Services\Messaging;

use App\Models\Contact;
use App\Models\Conversation;
use App\Models\CustomerMessageSetting;
use App\Models\Order;
use App\Models\WhatsAppTemplate;
use App\Services\Ai\BotMessenger;
use App\Services\Flows\NodeExecutor;

/**
 * Avisos que el negocio envía primero (pedido, carrito, encuesta).
 *
 * Regla de WhatsApp: con la ventana de 24 h abierta sale el texto libre;
 * cerrada, solo una plantilla aprobada. Si no hay plantilla, no se envía nada.
 */
class CustomerNotifier
{
    public function __construct(private BotMessenger $messenger) {}

    /**
     * @param  array  $event  configuración del aviso (enabled, text, template)
     * @param  array|null  $interactive  si se envía en ventana, como lista o botones con este texto
     * @return array{status: string, reason?: string, message_id?: int}
     */
    public function send(Conversation $conversation, array $event, array $vars, ?array $interactive = null): array
    {
        $contact = $conversation->contact;
        if (! $contact || ! self::reachable($contact)) {
            return ['status' => 'skipped', 'reason' => 'El cliente no tiene un número válido.'];
        }
        // Los avisos salen solo por la línea oficial, en su chat (y con su ventana de 24 h).
        $conversation = BotMessenger::official($conversation);

        $text = trim(MessageVars::render((string) ($event['text'] ?? ''), $vars));

        if ($text !== '' && NodeExecutor::windowOpen($conversation)) {
            $data = $interactive
                ? ['type' => 'interactive', 'text' => $text, 'interactive' => $interactive + ['body' => ['text' => mb_substr($text, 0, 1024)]]]
                : ['type' => 'text', 'text' => $text];
            $message = $this->messenger->send($conversation, $data, 'notice');

            return ['status' => 'text', 'message_id' => $message->id];
        }

        $tpl = (array) ($event['template'] ?? []);
        if (blank($tpl['name'] ?? null)) {
            return ['status' => 'skipped', 'reason' => 'Pasaron más de 24 h desde el último mensaje del cliente y este aviso no tiene plantilla.'];
        }

        $language = (string) ($tpl['language'] ?: 'es');
        $template = WhatsAppTemplate::findByKey($tpl['name'], $language);
        // Si la lista de plantillas nunca se actualizó, se intenta igual (Meta dirá si no existe).
        if ($template && ($problem = TemplateCatalog::problem($template, (array) ($tpl['params'] ?? []), $tpl['header_url'] ?? null))) {
            return ['status' => 'skipped', 'reason' => $problem];
        }

        $built = TemplateCatalog::build($template, $tpl['name'], $language, (array) ($tpl['params'] ?? []), $tpl['header_url'] ?? null, $vars);
        $message = $this->messenger->send($conversation, ['type' => 'template'] + $built, 'notice');

        return ['status' => 'template', 'message_id' => $message->id];
    }

    public static function reachable(Contact $contact): bool
    {
        // Un id anónimo de WhatsApp («…@lid») o un grupo no tienen número al que escribir por la API.
        return $contact->isWhatsApp() && filled($contact->whatsapp_id) && ! str_starts_with((string) $contact->whatsapp_id, 'anon-')
            && ! str_contains((string) $contact->whatsapp_id, '@');
    }

    // ------------------------------------------------------------------
    // Pedidos
    // ------------------------------------------------------------------

    /** El pedido cambió de estado: avisa una sola vez por estado. */
    public function orderStatusChanged(Order $order): void
    {
        $key = CustomerMessageSetting::ORDER_EVENTS[$order->status] ?? null;
        // Un pedido reprogramado tras un intento fallido no se vuelve a «confirmar» al cliente.
        if ($order->status === 'aprobado_delivery' && $order->delivery_attempts > 0) {
            $key = null;
        }
        $settings = CustomerMessageSetting::current();

        if ($order->status === 'entregado') {
            $this->scheduleSurvey($order, $settings);
        }

        $this->notifyOrder($order, $key, $settings);
    }

    /** Envía el aviso opcional cuando el repartidor registra su llegada. */
    public function orderArrived(Order $order): void
    {
        $this->notifyOrder($order, 'order_arrived', CustomerMessageSetting::current());
    }

    /** El otro sistema informó un avance (preparando, despachado). */
    public function fulfillmentChanged(Order $order): void
    {
        $key = CustomerMessageSetting::FULFILLMENT_EVENTS[$order->fulfillment_status] ?? null;
        $this->notifyOrder($order, $key, CustomerMessageSetting::current());
    }

    private function notifyOrder(Order $order, ?string $key, CustomerMessageSetting $settings): void
    {
        if (! $key || isset(($order->notified ?? [])[$key])) {
            return;
        }

        $event = $settings->event($key);
        $conversation = $order->conversation_id ? Conversation::with('contact')->find($order->conversation_id) : null;
        if (! $event['enabled'] || ! $conversation) {
            return;
        }

        $result = $this->send($conversation, $event, MessageVars::forOrder($order));
        $this->remember($order, $key, $result);
    }

    private function scheduleSurvey(Order $order, CustomerMessageSetting $settings): void
    {
        $survey = $settings->event('survey');
        if (! $survey['enabled'] || $order->survey_due_at || $order->survey_sent_at) {
            return;
        }

        Order::withoutEvents(fn () => $order->forceFill([
            'survey_due_at' => now()->addMinutes(max(0, (int) ($survey['delay_minutes'] ?? 30))),
        ])->save());
    }

    /** Envía la encuesta de un pedido entregado. */
    public function sendSurvey(Order $order): array
    {
        $survey = CustomerMessageSetting::current()->event('survey');
        $conversation = $order->conversation_id ? Conversation::with('contact')->find($order->conversation_id) : null;

        Order::withoutEvents(fn () => $order->forceFill(['survey_sent_at' => now(), 'survey_due_at' => null])->save());

        if (! $conversation || ! $survey['enabled']) {
            return ['status' => 'skipped', 'reason' => 'Sin conversación o encuesta apagada.'];
        }

        $labels = [5 => 'Excelente', 4 => 'Buena', 3 => 'Regular', 2 => 'Mala', 1 => 'Muy mala'];
        $interactive = [
            'type' => 'list',
            'action' => [
                'button' => 'Calificar',
                'sections' => [[
                    'title' => 'Tu calificación',
                    'rows' => collect($labels)->map(fn ($label, $n) => [
                        'id' => "survey:{$order->id}:{$n}",
                        'title' => str_repeat('⭐', $n),
                        'description' => "{$n} · {$label}",
                    ])->values()->all(),
                ]],
            ],
        ];

        $result = $this->send($conversation, $survey, MessageVars::forOrder($order), $interactive);
        $this->remember($order, 'survey', $result);

        return $result;
    }

    private function remember(Order $order, string $key, array $result): void
    {
        $notified = $order->notified ?? [];
        $notified[$key] = array_filter([
            'at' => now()->toIso8601String(),
            'status' => $result['status'],
            'reason' => $result['reason'] ?? null,
        ]);

        Order::withoutEvents(fn () => $order->forceFill(['notified' => $notified])->save());
    }
}
