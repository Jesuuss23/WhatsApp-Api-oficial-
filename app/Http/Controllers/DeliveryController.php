<?php

namespace App\Http\Controllers;

use App\Models\Order;
use App\Models\InternalConversation;
use App\Models\User;
use Illuminate\Http\Request;
use Inertia\Inertia;

class DeliveryController extends Controller
{
    public function index(Request $request)
    {
        $user = auth()->user();

        // Si es repartidor, mostrar solo sus pedidos
        if ($user->rol?->nombre === 'Repartidor') {
            $orders = Order::with(['seller', 'paymentMethod', 'internalConversation.messages.sender'])
                ->where('repartidor_id', $user->id)
                ->whereIn('status', ['aprobado_delivery', 'en_ruta'])
                ->orderBy('created_at', 'desc')
                ->get();

            return Inertia::render('Delivery/Dashboard', [
                'orders'        => $orders,
                'repartidores'  => [],
                'selectedRepartidorId' => null,
            ]);
        }

        // Asesor o Admin: mostrar lista de repartidores
        $repartidores = User::whereHas('rol', fn($q) => $q->where('nombre', 'Repartidor'))
            ->withCount(['orders' => function ($query) {
                $query->whereIn('status', ['aprobado_delivery', 'en_ruta'])
                    ->whereDate('created_at', today());
            }])
            ->get()
            ->map(fn($rep) => [
                'id'            => $rep->id,
                'name'          => $rep->name,
                'pending_count' => $rep->orders_count,
            ]);

        $orders = collect();
        $selectedRepartidorId = $request->query('repartidor_id');

        if ($selectedRepartidorId) {
            $orders = Order::with(['seller', 'paymentMethod', 'internalConversation'])
                ->where('repartidor_id', $selectedRepartidorId)
                ->whereIn('status', ['aprobado_delivery', 'en_ruta'])
                ->orderBy('created_at', 'desc')
                ->get();
        }

        return Inertia::render('Delivery/Dashboard', [
            'orders'                => $orders,
            'repartidores'          => $repartidores,
            'selectedRepartidorId'  => (int) $selectedRepartidorId,
        ]);
    }
    public function completeOrder(Request $request, Order $order)
    {
        // Un repartidor solo puede cerrar sus propios pedidos.
        $user = $request->user();
        abort_if($user->rol?->nombre === 'Repartidor' && $order->repartidor_id !== $user->id, 403);
        abort_unless(in_array($order->status, ['aprobado_delivery', 'en_ruta'], true), 422, 'Este pedido no está en reparto.');

        $request->validate([
            'evidence' => 'required|image|max:5120',
            'cash_received' => 'sometimes|boolean',
        ]);

        // Guardar evidencia
        $path = $request->file('evidence')->store('delivery_evidences', 'public');
        $order->update([
            'status'                  => 'entregado',
            'delivery_evidence_photo' => '/storage/' . $path,
            'delivered_at'            => now(),
        ]);

        // El aviso al cliente y la encuesta salen solos al pasar a «entregado»
        // (Configuración de Avisos automáticos), con plantilla si la ventana de 24 h está cerrada.

        return back()->with('success', 'Entrega confirmada.');
    }
}