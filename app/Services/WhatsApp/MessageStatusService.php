<?php

namespace App\Services\WhatsApp;

use App\Enums\MessageStatus;
use App\Events\MessageStatusUpdated;
use App\Models\Message;
use Illuminate\Support\Carbon;

/**
 * Aplica los estados que Meta informa por webhook a los mensajes salientes.
 */
class MessageStatusService
{
    public function apply(array $status): ?Message
    {
        $metaId = $status['id'] ?? null;
        $next = MessageStatus::tryFrom($status['status'] ?? '');

        if (! $metaId || ! $next) {
            return null;
        }

        // En un grupo llega un estado por cada participante: el mensaje muestra el
        // más avanzado, y que falle para una sola persona no lo marca como fallido.
        $participant = $status['recipient_participant_id'] ?? $status['participant_recipient_id'] ?? null;
        if (($status['recipient_type'] ?? null) === 'group' && $participant && $next === MessageStatus::Failed) {
            return null;
        }

        $message = Message::where('meta_message_id', $metaId)->first();

        if (! $message) {
            return null;
        }

        $current = MessageStatus::tryFrom((string) $message->estado) ?? MessageStatus::Pending;

        if (! $current->canTransitionTo($next)) {
            return $message;
        }

        $at = isset($status['timestamp']) ? Carbon::createFromTimestamp((int) $status['timestamp']) : now();

        $changes = ['estado' => $next->value];

        match ($next) {
            MessageStatus::Sent => $changes['sent_at'] = $message->sent_at ?? $at,
            MessageStatus::Delivered => $changes += ['delivered_at' => $at, 'error_code' => null, 'error_message' => null],
            MessageStatus::Read => $changes += ['read_at' => $at, 'delivered_at' => $message->delivered_at ?? $at, 'error_code' => null, 'error_message' => null],
            MessageStatus::Failed => $changes += $this->failure($status, $at),
            default => null,
        };

        // Un cambio de estado no debe reordenar la bandeja (no toca updated_at de la conversación).
        Message::withoutTouching(fn () => $message->update($changes));

        MessageStatusUpdated::dispatch($message);

        return $message;
    }

    protected function failure(array $status, Carbon $at): array
    {
        $error = $status['errors'][0] ?? [];
        $code = isset($error['code']) ? (string) $error['code'] : null;
        $details = $error['error_data']['details'] ?? $error['message'] ?? $error['title'] ?? null;

        return [
            'failed_at' => $at,
            'error_code' => $code,
            'error_message' => mb_substr(WhatsAppApiException::humanize($code, $details), 0, 500),
        ];
    }
}
