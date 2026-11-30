<?php

namespace App\Services\Payments;

use App\Models\AiAlert;
use App\Models\AiSetting;
use App\Models\CulqiSetting;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentLink;
use App\Models\User;
use App\Services\Ai\BotMessenger;
use App\Services\Alerts\AlertService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Links de pago, cobros con Culqi y confirmación de pagos.
 *
 * Regla de oro: un pedido solo se marca pagado con un cargo u orden que la
 * API de Culqi confirma, y nunca dos veces por el mismo cargo.
 */
class PaymentService
{
    public const PAYABLE_STATUSES = ['pendiente_pago', 'pago_revision'];

    public function __construct(private BotMessenger $messenger) {}

    // ------------------------------------------------------------------
    // Links
    // ------------------------------------------------------------------

    public function linkFor(Order $order, ?User $user = null): PaymentLink
    {
        if (! in_array($order->status, self::PAYABLE_STATUSES, true)) {
            throw new CulqiException('Este pedido ya no está pendiente de pago.');
        }
        if ($order->total <= 0) {
            throw new CulqiException('El pedido no tiene monto a pagar.');
        }

        $existing = $order->paymentLinks()->where('status', 'active')->latest('id')->first();
        if ($existing && $existing->isPayable() && abs($existing->amount - $order->total) < 0.005) {
            return $existing;
        }

        // El monto cambió o el link venció: se invalida y se crea otro.
        $order->paymentLinks()->where('status', 'active')->update(['status' => 'cancelled']);

        return PaymentLink::create([
            'order_id' => $order->id,
            'token' => PaymentLink::generateToken(),
            'amount' => $order->total,
            'currency' => 'PEN',
            'status' => 'active',
            'expires_at' => now()->addHours(max(1, CulqiSetting::current()->link_expiration_hours)),
            'created_by' => $user?->id,
        ]);
    }

    /**
     * Guarda el correo y, si hay métodos distintos a tarjeta, crea la orden en Culqi.
     *
     * @return array{order_id: ?string}
     */
    public function prepare(PaymentLink $link, string $email): array
    {
        $this->assertPayable($link);
        $settings = CulqiSetting::current();
        $link->update(['email' => $email]);

        if (! $settings->needsCulqiOrder()) {
            return ['order_id' => null];
        }

        if ($link->culqi_order_id) {
            return ['order_id' => $link->culqi_order_id];
        }

        $order = $link->order;
        [$first, $last] = self::splitName($order->client_name);

        $culqiOrder = CulqiClient::make()->createOrder(
            $link->amountInCents(),
            $link->currency,
            "Pedido #{$order->id}",
            "pedido-{$order->id}-{$link->id}",
            [
                'first_name' => $first,
                'last_name' => $last,
                'email' => $email,
                'phone_number' => self::phone($order->phone),
            ],
            $link->expires_at->getTimestamp(),
            ['order_id' => (string) $order->id, 'payment_link_id' => (string) $link->id],
        );

        $link->update(['culqi_order_id' => $culqiOrder['id'] ?? null]);

        return ['order_id' => $link->culqi_order_id];
    }

    // ------------------------------------------------------------------
    // Cobros
    // ------------------------------------------------------------------

    /**
     * Cobra con el token del Checkout. Lanza CulqiException si Culqi lo rechaza.
     */
    public function chargeToken(PaymentLink $link, string $tokenId, string $email): Payment
    {
        $lock = Cache::lock("payment-link-{$link->id}", 60);
        if (! $lock->get()) {
            throw new CulqiException('Ya hay un pago en proceso para este link. Espera unos segundos.');
        }

        try {
            $link->refresh();
            $this->assertPayable($link);

            $settings = CulqiSetting::current();
            $charge = CulqiClient::make()->createCharge(
                $link->amountInCents(),
                $link->currency,
                $email,
                $tokenId,
                ['order_id' => (string) $link->order_id, 'payment_link_id' => (string) $link->id],
                "Pedido #{$link->order_id}",
            );

            if (! CulqiClient::chargeSucceeded($charge)) {
                Payment::firstOrCreate(
                    ['external_id' => $charge['id'] ?? null],
                    [
                        'order_id' => $link->order_id,
                        'payment_link_id' => $link->id,
                        'provider' => 'culqi',
                        'method' => self::methodFromSource($tokenId),
                        'status' => 'failed',
                        'amount' => $link->amount,
                        'mode' => $settings->mode,
                        'failure_message' => mb_substr((string) ($charge['outcome']['user_message'] ?? $charge['user_message'] ?? 'Pago no aprobado'), 0, 250),
                        'raw' => self::trimRaw($charge),
                    ]
                );

                app(AlertService::class)->send(
                    'payment_failed',
                    "Pago rechazado · Pedido #{$link->order_id}",
                    'Culqi no aprobó el pago de S/ '.number_format($link->amount, 2).': '.($charge['outcome']['merchant_message'] ?? $charge['merchant_message'] ?? 'sin detalle'),
                    [
                        'url' => route('payments.index', ['status' => 'failed'], false),
                        'severity' => 'media',
                        'data' => ['order_id' => $link->order_id],
                        'throttle_key' => 'order-'.$link->order_id,
                        'throttle_minutes' => 10,
                    ],
                );

                throw new CulqiException('El pago no fue aprobado.', 402, $charge['outcome'] ?? $charge);
            }

            return $this->markPaid($link, $charge['id'], self::methodFromSource($tokenId), (int) ($charge['amount'] ?? 0), $charge);
        } finally {
            $lock->release();
        }
    }

    /**
     * Consulta en Culqi la orden del link y, si está pagada, confirma el pago.
     */
    public function syncCulqiOrder(PaymentLink $link): ?Payment
    {
        if (! $link->culqi_order_id) {
            return null;
        }

        $order = CulqiClient::make()->getOrder($link->culqi_order_id);

        if (! CulqiClient::orderPaid($order)) {
            return null;
        }

        return $this->markPaid($link, $order['id'], 'orden_culqi', (int) ($order['amount'] ?? 0), $order);
    }

    /**
     * Confirma un pago verificado con Culqi. Idempotente por external_id.
     */
    public function markPaid(PaymentLink $link, string $externalId, string $method, int $amountCents, array $raw = []): Payment
    {
        $notify = false;

        $payment = DB::transaction(function () use ($link, $externalId, $method, $amountCents, $raw, &$notify) {
            $link = PaymentLink::whereKey($link->id)->lockForUpdate()->first();

            if ($existing = Payment::where('external_id', $externalId)->first()) {
                return $existing;
            }

            $order = Order::whereKey($link->order_id)->lockForUpdate()->first();
            $amountMatches = $amountCents === $link->amountInCents();
            $duplicate = $link->status === 'paid';

            $payment = Payment::create([
                'order_id' => $order->id,
                'payment_link_id' => $link->id,
                'payment_method_id' => $order->payment_method_id,
                'provider' => 'culqi',
                'method' => $method,
                'status' => ($amountMatches && ! $duplicate) ? 'paid' : 'review',
                'amount' => round($amountCents / 100, 2),
                'currency' => $link->currency,
                'external_id' => $externalId,
                'mode' => CulqiSetting::current()->mode,
                'raw' => self::trimRaw($raw),
                'paid_at' => now(),
            ]);

            if ($duplicate || ! $amountMatches) {
                AiAlert::create([
                    'conversation_id' => $order->conversation_id,
                    'order_id' => $order->id,
                    'type' => 'pago_revision',
                    'severity' => 'critica',
                    'key_message' => "Pago Culqi {$externalId}",
                    'ai_context' => $duplicate
                        ? 'Culqi confirmó un segundo pago para un link ya pagado. Revisa y reembolsa si corresponde.'
                        : 'El monto pagado (S/ '.number_format($amountCents / 100, 2).') no coincide con el del link (S/ '.number_format($link->amount, 2).').',
                    'is_resolved' => false,
                ]);

                return $payment;
            }

            $link->update(['status' => 'paid', 'paid_at' => now()]);
            $order->update([
                'status' => in_array($order->status, self::PAYABLE_STATUSES, true) ? 'aprobado_delivery' : $order->status,
                'paid_at' => now(),
            ]);

            // Las alertas de comprobante pendientes de ese pedido ya no aplican.
            AiAlert::where('order_id', $order->id)->where('type', 'pago_revision')->where('is_resolved', false)
                ->update(['is_resolved' => true]);

            AiAlert::create([
                'conversation_id' => $order->conversation_id,
                'order_id' => $order->id,
                'type' => 'pago_confirmado',
                'severity' => 'media',
                'key_message' => 'Pago con Culqi confirmado',
                'ai_context' => "Pago de S/ ".number_format($payment->amount, 2)." confirmado por Culqi ({$externalId}). El pedido pasó a delivery.",
                'is_resolved' => false,
            ]);

            $notify = true;

            return $payment;
        });

        if ($notify) {
            $this->notifyCustomer($payment);
        }

        return $payment;
    }

    // ------------------------------------------------------------------
    // Pagos manuales (comprobante de Yape, Plin o transferencia)
    // ------------------------------------------------------------------

    public function approveManual(Order $order, User $user): ?Payment
    {
        // Contra entrega o ya pagado en línea: solo se aprueba el pedido, no hay cobro que registrar.
        $isCash = in_array($order->paymentMethod?->type, \App\Services\Ai\AiToolbox::CASH_TYPES, true);
        if ($isCash || $order->paid_at) {
            $order->update(['status' => 'aprobado_delivery', 'user_id' => $user->id]);

            return null;
        }

        $payment = DB::transaction(function () use ($order, $user) {
            $payment = Payment::updateOrCreate(
                ['order_id' => $order->id, 'provider' => 'manual', 'status' => 'review'],
                [
                    'payment_method_id' => $order->payment_method_id,
                    'method' => $order->paymentMethod?->type,
                    'amount' => $order->total,
                    'proof_path' => $order->payment_proof_photo,
                ]
            );
            $payment->update(['status' => 'paid', 'reviewed_by' => $user->id, 'reviewed_at' => now(), 'paid_at' => now()]);

            $order->update(['status' => 'aprobado_delivery', 'user_id' => $user->id, 'paid_at' => now()]);
            $order->paymentLinks()->where('status', 'active')->update(['status' => 'cancelled']);

            return $payment;
        });

        $this->notifyCustomer($payment);

        return $payment;
    }

    public function rejectManual(Order $order, User $user, ?string $reason = null): void
    {
        DB::transaction(function () use ($order, $user, $reason) {
            $payment = Payment::firstOrNew(['order_id' => $order->id, 'provider' => 'manual', 'status' => 'review']);
            $payment->fill([
                'payment_method_id' => $order->payment_method_id,
                'method' => $order->paymentMethod?->type,
                'amount' => $order->total,
                'proof_path' => $order->payment_proof_photo,
                'status' => 'rejected',
                'failure_message' => $reason,
                'reviewed_by' => $user->id,
                'reviewed_at' => now(),
            ])->save();

            $order->update(['status' => 'rechazado']);
        });
    }

    /** Registra el comprobante recibido como pago por validar. */
    public function registerProof(Order $order, string $proofPath): Payment
    {
        return Payment::updateOrCreate(
            ['order_id' => $order->id, 'provider' => 'manual', 'status' => 'review'],
            [
                'payment_method_id' => $order->payment_method_id,
                'method' => $order->paymentMethod?->type,
                'amount' => $order->total,
                'proof_path' => $proofPath,
            ]
        );
    }

    // ------------------------------------------------------------------
    // Reembolsos
    // ------------------------------------------------------------------

    public function refund(Payment $payment, ?float $amount = null): Payment
    {
        if (! $payment->isChargeRefundable()) {
            throw new CulqiException('Este pago no se puede reembolsar desde el sistema.');
        }

        $remaining = round($payment->amount - $payment->refunded_amount, 2);
        $amount = round($amount ?? $remaining, 2);
        if ($amount <= 0 || $amount > $remaining) {
            throw new CulqiException('Monto de reembolso inválido. Máximo S/ '.number_format($remaining, 2).'.');
        }

        CulqiClient::make()->refund($payment->external_id, (int) round($amount * 100));

        $refunded = round($payment->refunded_amount + $amount, 2);
        $payment->update([
            'refunded_amount' => $refunded,
            'status' => $refunded >= $payment->amount ? 'refunded' : 'partially_refunded',
        ]);

        return $payment;
    }

    // ------------------------------------------------------------------

    private function notifyCustomer(Payment $payment): void
    {
        $order = $payment->order()->with('conversation.contact')->first();
        if (! $order?->conversation) {
            return;
        }

        $text = strtr(AiSetting::current()->systemMessage('payment_received'), [
            '{monto}' => number_format($payment->amount, 2),
            '{pedido}' => (string) $order->id,
        ]);

        if ($text !== '') {
            try {
                $this->messenger->text($order->conversation, $text, 'system');
            } catch (\Throwable $e) {
                report($e);
            }
        }
    }

    private function assertPayable(PaymentLink $link): void
    {
        if ($link->status === 'paid') {
            throw new CulqiException('Este link ya fue pagado.');
        }
        if (! $link->isPayable()) {
            throw new CulqiException('Este link de pago venció. Pide uno nuevo por WhatsApp.');
        }
        if (! in_array($link->order->status, self::PAYABLE_STATUSES, true)) {
            throw new CulqiException('Este pedido ya no está pendiente de pago.');
        }
    }

    public static function methodFromSource(string $sourceId): string
    {
        return str_starts_with($sourceId, 'ype_') ? 'yape' : 'tarjeta';
    }

    private static function splitName(string $name): array
    {
        $parts = preg_split('/\s+/', trim($name)) ?: [];
        $first = array_shift($parts) ?: 'Cliente';

        return [Str::limit($first, 50, ''), Str::limit(implode(' ', $parts) ?: $first, 50, '')];
    }

    private static function phone(?string $phone): string
    {
        $digits = preg_replace('/\D/', '', (string) $phone);
        if (strlen($digits) === 9) {
            $digits = '51'.$digits;
        }

        return '+'.($digits ?: '51900000000');
    }

    /** Guarda solo lo útil de la respuesta de Culqi (sin datos de tarjeta). */
    private static function trimRaw(array $raw): array
    {
        return array_intersect_key($raw, array_flip([
            'id', 'object', 'amount', 'currency_code', 'currency', 'state', 'outcome', 'response_code',
            'reference_code', 'creation_date', 'paid_at', 'payment_code', 'order_number', 'metadata',
        ]));
    }
}
