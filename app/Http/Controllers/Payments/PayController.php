<?php

namespace App\Http\Controllers\Payments;

use App\Http\Controllers\Controller;
use App\Models\CulqiSetting;
use App\Models\PaymentLink;
use App\Services\Payments\CulqiException;
use App\Services\Payments\PaymentService;
use Illuminate\Http\Request;
use Inertia\Inertia;

/**
 * Página pública /pagar/{token}: resumen del pedido y Checkout de Culqi.
 */
class PayController extends Controller
{
    public function show(string $token)
    {
        $link = $this->find($token);
        $order = $link->order;
        $settings = CulqiSetting::current();

        $state = match (true) {
            $link->status === 'paid' => 'paid',
            $link->status === 'cancelled' => 'cancelled',
            $link->isExpired() => 'expired',
            ! in_array($order->status, PaymentService::PAYABLE_STATUSES, true) => 'closed',
            ! $settings->isReady() => 'unavailable',
            default => 'payable',
        };

        return Inertia::render('Pay/Show', [
            'state' => $state,
            'token' => $link->token,
            'business' => \App\Models\AiSetting::current()->business_name ?: config('app.name'),
            'order' => [
                'id' => $order->id,
                'client_name' => $order->client_name,
                'items' => collect($order->items ?? [])->map(fn ($i) => [
                    'nombre' => $i['nombre'] ?? '',
                    'cantidad' => $i['cantidad'] ?? 0,
                    'unidad' => $i['unidad'] ?? 'unidad',
                    'total' => (float) ($i['total_linea'] ?? 0),
                ])->values(),
                'details' => $order->items ? null : $order->order_details,
                'subtotal' => (float) $order->subtotal,
                'delivery' => (float) $order->delivery_cost,
                'total' => $link->amount,
            ],
            'expires_at' => $link->expires_at->timezone('America/Lima')->format('d/m/Y H:i'),
            'paid_at' => $link->paid_at?->timezone('America/Lima')->format('d/m/Y H:i'),
            'email' => $link->email,
            'checkout' => $state === 'payable' ? [
                'public_key' => $settings->publicKey(),
                'amount' => $link->amountInCents(),
                'currency' => $link->currency,
                'methods' => $settings->checkoutMethods(),
                'test_mode' => $settings->mode === 'test',
            ] : null,
        ]);
    }

    public function prepare(Request $request, string $token, PaymentService $payments)
    {
        $validated = $request->validate(['email' => ['required', 'email:rfc', 'max:150']]);
        $link = $this->find($token);

        try {
            return response()->json($payments->prepare($link, $validated['email']));
        } catch (CulqiException $e) {
            report($e);

            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function charge(Request $request, string $token, PaymentService $payments)
    {
        $validated = $request->validate([
            'token_id' => ['required', 'string', 'max:100', 'regex:/^(tkn|ype)_[A-Za-z0-9_]+$/'],
            'email' => ['required', 'email:rfc', 'max:150'],
        ]);
        $link = $this->find($token);

        try {
            $payments->chargeToken($link, $validated['token_id'], $validated['email']);
        } catch (CulqiException $e) {
            return response()->json(['message' => $e->userMessage() ?: $e->getMessage()], 422);
        }

        return response()->json(['paid' => true]);
    }

    /** El navegador consulta tras pagar con Yape, billetera o PagoEfectivo. */
    public function check(string $token, PaymentService $payments)
    {
        $link = $this->find($token);

        if ($link->status !== 'paid' && $link->culqi_order_id) {
            try {
                $payments->syncCulqiOrder($link);
            } catch (CulqiException $e) {
                report($e);
            }
        }

        return response()->json(['paid' => $link->fresh()->status === 'paid']);
    }

    private function find(string $token): PaymentLink
    {
        abort_unless(preg_match('/^[A-Za-z0-9]{48}$/', $token), 404);

        return PaymentLink::with('order')->where('token', $token)->firstOrFail();
    }
}
