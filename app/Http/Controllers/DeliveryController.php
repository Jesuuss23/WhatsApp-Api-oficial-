<?php

namespace App\Http\Controllers;

use App\Models\Order;
use App\Models\InternalConversation;
use Illuminate\Http\Request;
use Inertia\Inertia;

class DeliveryController extends Controller
{
public function index()
{
    $user = auth()->user();

    if ($user->rol?->nombre === 'Repartidor') {
        $orders = Order::with(['seller', 'paymentMethod', 'internalConversation.messages.sender'])
            ->where('repartidor_id', $user->id)
            ->whereIn('status', ['aprobado_delivery', 'en_ruta'])
            ->orderBy('created_at', 'desc')
            ->get();
    } else {
        // Asesor o Admin: ver todos los pedidos en curso o entregados recientemente
        $orders = Order::with(['seller', 'repartidor', 'paymentMethod', 'internalConversation'])
            ->orderBy('created_at', 'desc')
            ->limit(100)
            ->get();
    }

    $conversations = InternalConversation::whereHas('users', fn($q) => $q->where('user_id', auth()->id()))
        ->with(['users', 'messages.sender'])
        ->get();

    return Inertia::render('Delivery/Dashboard', [
        'orders'        => $orders,
        'conversations' => $conversations,
    ]);
}
    public function completeOrder(Request $request, Order $order)
    {
        $request->validate([
            'evidence' => 'required|image|max:5120', // máximo 5 MB
        ]);

        if ($request->hasFile('evidence')) {
            $path = $request->file('evidence')->store('delivery_evidences', 'public');
            $order->update([
                'status'                  => 'entregado',
                'delivery_evidence_photo' => $path,
                'delivered_at'            => now(),
            ]);
        }

        return back()->with('success', 'Entrega confirmada con éxito.');
    }
}