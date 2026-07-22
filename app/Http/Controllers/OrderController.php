<?php

namespace App\Http\Controllers;

use App\Models\Order;
use App\Models\Conversation;
use Illuminate\Http\Request;

class OrderController extends Controller
{
    /**
     * Guardar o actualizar una Ficha de Pedido desde el Chat
     */
    public function storeOrUpdate(Request $request)
    {
        $validated = $request->validate([
            'conversation_id'   => 'required|exists:conversations,id',
            'contact_id'        => 'required|exists:contacts,id',
            'client_name'       => 'required|string|max:255',
            'phone'             => 'required|string|max:50',
            'address'           => 'required|string',
            'district'          => 'required|string|max:255',
            'reference'         => 'nullable|string|max:255',
            'order_details'     => 'required|string',
            'subtotal'          => 'required|numeric|min:0',
            'delivery_cost'     => 'required|numeric|min:0',
            'total'             => 'required|numeric|min:0',
            'payment_method_id' => 'nullable|exists:payment_methods,id',
            'seller_type'       => 'required|in:ia,humano',
        ]);

        // Si la orden ya existe para esta conversación en estado revisión/pendiente, la actualizamos
        $order = Order::updateOrCreate(
            [
                'conversation_id' => $validated['conversation_id'],
                'status'          => 'pago_revision',
            ],
            array_merge($validated, [
                'user_id' => auth()->id(), // Atribución al asesor que guarda/aprueba
                'status'  => 'aprobado_delivery', // Al guardar el asesor, pasa directo a cola de repartidores
            ])
        );

        return back()->with('success', 'Pedido confirmado y enviado a la cola de Delivery correctamente.');
    }
}