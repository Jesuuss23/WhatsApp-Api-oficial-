<?php

namespace App\Http\Controllers;

use App\Models\Order;
use App\Models\OrderMessage;
use Illuminate\Http\Request;
use Inertia\Inertia;

class DeliveryController extends Controller
{
    /**
     * Vista principal del panel del repartidor (solo muestra sus pedidos asignados)
     */
    public function index()
    {
        $orders = Order::with(['seller', 'paymentMethod', 'internalMessages.sender'])
            ->where('repartidor_id', auth()->id())
            ->whereIn('status', ['aprobado_delivery', 'en_ruta'])
            ->orderBy('created_at', 'desc')
            ->get();

        return Inertia::render('Delivery/Dashboard', [
            'orders' => $orders
        ]);
    }

    /**
     * Enviar mensaje en el Chat Interno (Asesor <-> Repartidor)
     */
    public function sendMessage(Request $request, Order $order)
    {
        $validated = $request->validate([
            'message' => 'required|string|max:1000',
        ]);

        $message = OrderMessage::create([
            'order_id'  => $order->id,
            'sender_id' => auth()->id(),
            'message'   => $validated['message'],
        ]);

        return back()->with('success', 'Mensaje enviado.');
    }

    /**
     * Marcar pedido como entregado y subir foto evidencia
     */
    public function completeOrder(Request $request, Order $order)
    {
        $request->validate([
            'evidence' => 'required|image|max:5120', // Máximo 5MB
        ]);

        $path = null;
        if ($request->hasFile('evidence')) {
            $path = $request->file('evidence')->store('delivery_evidences', 'public');
        }

        $order->update([
            'status'                  => 'entregado',
            'delivery_evidence_photo' => $path ? '/storage/' . $path : null,
            'delivered_at'            => now(),
        ]);

        return back()->with('success', '¡Entrega confirmada con éxito!');
    }
}