<?php

namespace App\Http\Controllers;

use App\Models\Order;
use App\Models\Conversation;
use App\Models\AiAlert;
use App\Services\WhatsAppService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use App\Models\Message;
use App\Events\MessageSent;
use App\Events\ConversationUpdated;    
use App\Models\InternalConversation;
use App\Models\InternalMessage;
use App\Models\PaymentMethod;
class OrderController extends Controller
{
    /**
     * Actualizar solo la información de pago de una orden (desde el centro de alertas)
     */
    public function updatePayment(Request $request, Order $order)
    {
        $validated = $request->validate([
            'payment_method_id' => 'required|exists:payment_methods,id',
            'payment_proof'     => 'nullable|image|max:2048',
        ]);

        if ($request->hasFile('payment_proof')) {
            if ($order->payment_proof_photo) {
                Storage::disk('public')->delete($order->payment_proof_photo);
            }
            $path = $request->file('payment_proof')->store('payment_proofs', 'public');
            $validated['payment_proof_photo'] = $path;
        }

        $order->update($validated);

        return back()->with('success', 'Información de pago actualizada.');
    }


    public function assignDelivery(Request $request, Order $order)
    {
        $request->validate(['repartidor_id' => 'required|exists:users,id']);

        $order->update([
            'repartidor_id' => $request->repartidor_id,
            'status'        => 'en_ruta',
        ]);

        // Buscar conversación existente uno a uno entre asesor y repartidor
        $conversation = InternalConversation::where('is_group', false)
            ->whereHas('users', fn($q) => $q->where('user_id', auth()->id()))
            ->whereHas('users', fn($q) => $q->where('user_id', $request->repartidor_id))
            ->first();

        if (!$conversation) {
            $conversation = InternalConversation::create(['is_group' => false]);
            $conversation->users()->sync([auth()->id(), $request->repartidor_id]);
        }

        $order->update(['internal_conversation_id' => $conversation->id]);

        // Mensaje automático en el chat existente (o recién creado)
        InternalMessage::create([
            'internal_conversation_id' => $conversation->id,
            'sender_id'                => auth()->id(),
            'body'                     => "🚚 Pedido #{$order->id} asignado. Detalles: {$order->order_details}. Dirección: {$order->address}. Total: S/ {$order->total}",
        ]);

        // Marcar alerta como resuelta (si la hay)
        $alert = AiAlert::where('order_id', $order->id)->first();
        if ($alert) {
            $alert->update(['is_resolved' => true, 'resolved_by_user_id' => auth()->id()]);
        }

         return back()->with('success', 'Repartidor asignado correctamente.');
    }
}