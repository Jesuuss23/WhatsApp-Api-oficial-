<?php

namespace App\Http\Controllers;

use App\Models\AiAlert;
use App\Models\Order;
use App\Models\Conversation;
use Illuminate\Http\Request;
use Inertia\Inertia;
use App\Models\PaymentMethod;

class AiAlertController extends Controller
{
    /**
     * Listar todas las alertas de IA no resueltas o históricas
     */
    public function index()
    {
        $alerts = AiAlert::with(['conversation.contact', 'order.paymentMethod'])
            ->orderBy('is_resolved', 'asc')
            ->orderBy('created_at', 'desc')
            ->get()
            ->each(fn ($alert) => $alert->order?->append('payment_proof_url'));

        return Inertia::render('AiAlerts/Index', [
            'alerts' => $alerts,
            'paymentMethods' => PaymentMethod::all(),
        ]);
    }

    /**
     * Resolver/Aprobar Pago desde el Centro de Alertas y enviar a Delivery
     */
    public function approvePayment(AiAlert $alert)
    {
        if ($alert->order && $alert->order->status !== 'rechazado') {
            app(\App\Services\Payments\PaymentService::class)->approveManual($alert->order, auth()->user());
        }

        $alert->update([
            'is_resolved'          => true,
            'resolved_by_user_id' => auth()->id(),
        ]);

        \App\Support\Audit::log('payment.approved', $alert->order ?? $alert);

        return back()->with('success', 'Pago aprobado y orden enviada a la cola de Delivery.');
    }

    /**
     * Rechazar Pago (Comprobante falso o erróneo)
     */
    public function rejectPayment(AiAlert $alert)
    {
        if ($alert->order) {
            app(\App\Services\Payments\PaymentService::class)->rejectManual($alert->order, auth()->user());
        }

        $alert->update([
            'is_resolved'          => true,
            'resolved_by_user_id' => auth()->id(),
        ]);

        \App\Support\Audit::log('payment.rejected', $alert->order ?? $alert);

        return back()->with('success', 'Comprobante rechazado.');
    }

    /**
     * Marcar alerta como resuelta
     */
    public function resolveAlert(AiAlert $alert)
    {
        $alert->update([
            'is_resolved'          => true,
            'resolved_by_user_id' => auth()->id(),
        ]);

        return back()->with('success', 'Alerta marcada como resuelta.');
    }
}