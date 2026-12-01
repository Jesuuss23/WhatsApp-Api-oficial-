<?php

namespace App\Services\Messaging;

use App\Models\CampaignRecipient;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\Order;
use App\Services\Ai\AiToolbox;
use App\Services\Ai\BotMessenger;
use App\Services\Alerts\AlertService;

/**
 * Respuestas del cliente que el sistema atiende solo, antes que flujos e IA:
 * BAJA / ALTA de campañas y la nota de la encuesta.
 */
class CustomerReplies
{
    public const OPT_OUT = ['baja', 'stop', 'darme de baja', 'dar de baja', 'no quiero promociones', 'no mas promociones', 'cancelar suscripcion'];

    public const OPT_IN = ['alta', 'darme de alta', 'quiero promociones'];

    public function __construct(private BotMessenger $messenger, private AlertService $alerts) {}

    /**
     * @return bool true si el mensaje ya quedó atendido (la IA y los flujos no lo responden)
     */
    public function handle(Message $message, Conversation $conversation): bool
    {
        if ($message->direccion !== 'incoming') {
            return false;
        }

        $contact = $conversation->contact;
        $text = AiToolbox::normalize((string) $message->texto_cuerpo);
        $text = trim(preg_replace('/[^\p{L}\p{N} ]+/u', '', $text));

        $this->trackCampaignReply($contact->id, $text);

        if (in_array($text, self::OPT_OUT, true)) {
            $contact->forceFill(['marketing_opt_out_at' => now(), 'opt_out_source' => 'whatsapp'])->save();
            $this->messenger->text($conversation, 'Listo, ya no te enviaremos promociones. Seguirás recibiendo los avisos de tus pedidos. Si quieres volver, escribe ALTA.', 'notice');

            return true;
        }

        if (in_array($text, self::OPT_IN, true) && $contact->marketing_opt_out_at) {
            $contact->forceFill(['marketing_opt_out_at' => null, 'opt_out_source' => null])->save();
            $this->messenger->text($conversation, '¡Bienvenido de vuelta! Te avisaremos de nuestras promociones. Para dejar de recibirlas escribe BAJA.', 'notice');

            return true;
        }

        return $this->rating($message, $conversation, $text);
    }

    /** Respuesta a una campaña reciente: cuenta como "respondió" (y "baja" si pidió salir). */
    private function trackCampaignReply(int $contactId, string $text): void
    {
        $recent = CampaignRecipient::where('contact_id', $contactId)
            ->whereNotNull('sent_at')->where('sent_at', '>=', now()->subHours(72));

        (clone $recent)->whereNull('replied_at')->update(['replied_at' => now()]);

        if (in_array($text, self::OPT_OUT, true)) {
            (clone $recent)->whereNull('unsubscribed_at')->update(['unsubscribed_at' => now()]);
        }
    }

    private function rating(Message $message, Conversation $conversation, string $text): bool
    {
        $orderId = null;
        $score = null;

        if (preg_match('/^survey:(\d+):([1-5])$/', (string) $message->interactive_reply_id, $m)) {
            [$orderId, $score] = [(int) $m[1], (int) $m[2]];
        } elseif (preg_match('/^([1-5])( estrellas?)?$/u', $text, $m)) {
            $score = (int) $m[1];
        } else {
            return false;
        }

        $order = Order::where('contact_id', $conversation->contact_id)
            ->whereNotNull('survey_sent_at')->whereNull('rated_at')
            ->where('survey_sent_at', '>=', now()->subHours(48))
            ->when($orderId, fn ($q) => $q->whereKey($orderId))
            ->latest('survey_sent_at')->first();

        if (! $order) {
            return false;
        }

        Order::withoutEvents(fn () => $order->forceFill(['rating' => $score, 'rated_at' => now()])->save());

        if ($score <= 2) {
            $this->messenger->text($conversation, 'Gracias por contarnos. Lamentamos que no haya salido bien: un asesor te escribirá en breve para solucionarlo.', 'notice');
            $this->alerts->send('survey_low', "Calificación baja: {$score} de 5 · pedido #{$order->id}", trim(($order->client_name ?: 'Cliente').' calificó su entrega con '.$score.'.'), [
                'url' => route('chat.show', $conversation->id, false),
                'data' => ['order_id' => $order->id, 'conversation_id' => $conversation->id],
            ]);
        } else {
            $this->messenger->text($conversation, $score === 5 ? '¡Gracias! Nos alegra que te haya encantado 💚' : '¡Gracias por tu calificación! La usamos para mejorar.', 'notice');
        }

        return true;
    }
}
