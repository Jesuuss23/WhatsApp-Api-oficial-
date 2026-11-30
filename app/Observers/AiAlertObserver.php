<?php

namespace App\Observers;

use App\Models\AiAlert;
use App\Services\Alerts\AlertService;
use Illuminate\Contracts\Events\ShouldHandleEventsAfterCommit;
use Illuminate\Support\Str;

/**
 * Cada alerta de atención (IA, pagos) también avisa al equipo al instante.
 */
class AiAlertObserver implements ShouldHandleEventsAfterCommit
{
    public const MAP = [
        'pago_revision' => 'payment_review',
        'pago_confirmado' => 'payment_confirmed',
        'derivacion_humana' => 'ai_handoff',
        'limite_intercambios' => 'ai_handoff',
        'riesgo_reclamo' => 'customer_upset',
        'error_ia' => 'ai_error',
        'oportunidad_venta' => 'sales_opportunity',
    ];

    public function __construct(protected AlertService $alerts) {}

    public function created(AiAlert $alert): void
    {
        $type = self::MAP[$alert->type] ?? null;
        if (! $type) {
            return;
        }

        // Un pago con monto distinto o duplicado es más grave que un comprobante por validar.
        if ($type === 'payment_review' && $alert->severity === 'critica') {
            $type = 'payment_failed';
        }

        $contact = $alert->conversation?->contact;
        $client = $contact?->nombre_personalizado ?: $contact?->nombre_whatsapp ?: $contact?->whatsapp_id;
        $title = config("alerts.types.{$type}.label").($alert->order_id ? " · Pedido #{$alert->order_id}" : '').($client ? " · {$client}" : '');

        $this->alerts->send($type, $title, Str::limit((string) ($alert->ai_context ?: $alert->key_message), 300), [
            'url' => $alert->conversation_id ? route('chat.show', $alert->conversation_id, false) : route('ai-alerts.index', [], false),
            'severity' => in_array($type, ['payment_failed'], true) ? 'critica' : null,
            'data' => ['ai_alert_id' => $alert->id, 'order_id' => $alert->order_id, 'conversation_id' => $alert->conversation_id],
        ]);
    }
}
