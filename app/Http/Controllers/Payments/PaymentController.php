<?php

namespace App\Http\Controllers\Payments;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentLink;
use App\Services\Payments\CulqiException;
use App\Services\Payments\PaymentService;
use App\Support\Audit;
use Illuminate\Http\Request;
use Inertia\Inertia;

/**
 * Panel de pagos: lista, validación de comprobantes, conciliación y reembolsos.
 */
class PaymentController extends Controller
{
    public function index(Request $request)
    {
        $status = $request->query('status', 'all');

        $payments = Payment::with(['order:id,client_name,conversation_id,total,status', 'paymentMethod:id,title', 'reviewer:id,nombre'])
            ->when($status !== 'all', fn ($q) => $q->where('status', $status))
            ->latest('id')
            ->paginate(25)
            ->withQueryString()
            ->through(fn (Payment $p) => [
                'id' => $p->id,
                'created_at' => $p->created_at->timezone('America/Lima')->format('d/m/Y H:i'),
                'order_id' => $p->order_id,
                'conversation_id' => $p->order?->conversation_id,
                'client' => $p->order?->client_name,
                'provider' => $p->provider,
                'method' => $p->method,
                'method_title' => $p->paymentMethod?->title,
                'status' => $p->status,
                'amount' => $p->amount,
                'refunded_amount' => $p->refunded_amount,
                'external_id' => $p->external_id,
                'mode' => $p->mode,
                'proof_url' => $p->proof_path ? asset('storage/'.$p->proof_path) : null,
                'failure_message' => $p->failure_message,
                'reviewer' => $p->reviewer?->nombre,
                'refundable' => $p->isChargeRefundable(),
            ]);

        $pendingLinks = PaymentLink::with('order:id,client_name')
            ->where('status', 'active')->where('expires_at', '>', now())
            ->latest('id')->take(20)->get()
            ->map(fn ($l) => [
                'id' => $l->id,
                'order_id' => $l->order_id,
                'client' => $l->order?->client_name,
                'amount' => $l->amount,
                'expires_at' => $l->expires_at->timezone('America/Lima')->format('d/m H:i'),
                'url' => $l->url(),
                'has_culqi_order' => (bool) $l->culqi_order_id,
            ]);

        return Inertia::render('Payments/Index', [
            'payments' => $payments,
            'pendingLinks' => $pendingLinks,
            'status' => $status,
            'totals' => [
                'paid_today' => round((float) Payment::where('status', 'paid')->whereDate('paid_at', today())->sum('amount'), 2),
                'review' => Payment::where('status', 'review')->count(),
            ],
        ]);
    }

    public function approve(Payment $payment, PaymentService $service, Request $request)
    {
        abort_unless($payment->provider === 'manual' && $payment->status === 'review', 422, 'Este pago no está por validar.');

        if ($payment->order->status === 'rechazado') {
            return back()->with('error', 'El pedido ya fue rechazado.');
        }

        $service->approveManual($payment->order, $request->user());
        $payment->order->aiAlerts()->where('type', 'pago_revision')->where('is_resolved', false)
            ->update(['is_resolved' => true, 'resolved_by_user_id' => $request->user()->id]);
        Audit::log('payment.approved', $payment->order);

        return back()->with('success', 'Pago aprobado: el pedido pasó a delivery y se avisó al cliente.');
    }

    public function reject(Payment $payment, PaymentService $service, Request $request)
    {
        abort_unless($payment->provider === 'manual' && $payment->status === 'review', 422, 'Este pago no está por validar.');
        $reason = $request->validate(['reason' => ['nullable', 'string', 'max:250']])['reason'] ?? null;

        $service->rejectManual($payment->order, $request->user(), $reason);
        $payment->order->aiAlerts()->where('type', 'pago_revision')->where('is_resolved', false)
            ->update(['is_resolved' => true, 'resolved_by_user_id' => $request->user()->id]);
        Audit::log('payment.rejected', $payment->order, ['reason' => $reason]);

        return back()->with('success', 'Comprobante rechazado.');
    }

    /** Vuelve a consultar en Culqi los links con orden pendiente. */
    public function reconcile(PaymentService $service)
    {
        $confirmed = 0;
        $errors = 0;

        PaymentLink::where('status', 'active')->whereNotNull('culqi_order_id')
            ->where('created_at', '>', now()->subDays(7))
            ->get()
            ->each(function ($link) use ($service, &$confirmed, &$errors) {
                try {
                    if ($service->syncCulqiOrder($link)) {
                        $confirmed++;
                    }
                } catch (CulqiException) {
                    $errors++;
                }
            });

        return back()->with($errors ? 'error' : 'success', "Conciliación lista: {$confirmed} pago(s) confirmados".($errors ? ", {$errors} consulta(s) fallaron." : '.'));
    }

    public function refund(Payment $payment, PaymentService $service, Request $request)
    {
        $amount = $request->validate(['amount' => ['nullable', 'numeric', 'min:0.01']])['amount'] ?? null;

        try {
            $service->refund($payment, $amount !== null ? (float) $amount : null);
        } catch (CulqiException $e) {
            return back()->with('error', $e->getMessage());
        }

        Audit::log('payment.refunded', $payment, ['amount' => $amount ?? $payment->amount]);

        return back()->with('success', 'Reembolso solicitado a Culqi.');
    }

    /** Link de pago para que el asesor lo comparta. */
    public function createLink(Order $order, PaymentService $service, Request $request)
    {
        if (! \App\Models\CulqiSetting::current()->isReady()) {
            return response()->json(['message' => 'Los pagos en línea no están activos. Configura la Pasarela Culqi.'], 422);
        }

        try {
            $link = $service->linkFor($order, $request->user());
        } catch (CulqiException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['url' => $link->url(), 'amount' => $link->amount, 'expires_at' => $link->expires_at->toIso8601String()]);
    }
}
