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
            'context'           => 'nullable|string',
            'payment_proof'     => 'nullable|image|max:2048', // comprobante de pago
        ]);

        // Guardar comprobante si se adjuntó
        if ($request->hasFile('payment_proof')) {
            $path = $request->file('payment_proof')->store('payment_proofs', 'public');
            $validated['payment_proof_photo'] = $path;
        }

        // Crear o actualizar la orden
        $order = Order::updateOrCreate(
            [
                'conversation_id' => $validated['conversation_id'],
                'status'          => 'pago_revision',
            ],
            array_merge($validated, [
                'user_id' => auth()->id(), // Atribución al asesor que guarda/aprueba
                'status'  => 'aprobado_delivery',
                'context' => $validated['context'] ?? null,
            ])
        );

        // Crear alerta en el centro de alertas
        AiAlert::create([
            'conversation_id' => $validated['conversation_id'],
            'order_id'        => $order->id,
            'type'            => 'pago_revision',
            'severity'        => 'alta',
            'key_message'     => 'Pedido confirmado por ' . (auth()->user()->name ?? 'Asesor'),
            'ai_context'      => $order->context ?? 'Pedido registrado desde el chat.',
            'is_resolved'     => false,
        ]);

        // Enviar mensaje al cliente por WhatsApp
        $contact = \App\Models\Contact::find($validated['contact_id']);
        if ($contact) {
            $whatsapp = new WhatsAppService();
            
            // Determinar el mensaje según el método de pago
            $paymentMethod = PaymentMethod::find($order->payment_method_id);
            $isEfectivo = $paymentMethod && $paymentMethod->type === 'efectivo';
            
            if ($isEfectivo) {
                $mensaje = "📝 Tu pedido ha sido registrado. El pago se realizará en efectivo al momento de la entrega. " .
                        "Recibirás tu pedido antes del " . now()->addWeek()->format('d/m/Y') . ". " .
                        "Resumen: " . $order->order_details . ". Total: S/ " . $order->total;
            } elseif ($order->payment_proof_photo) {
                $mensaje = "✅ ¡Gracias por tu compra! Tu pedido ha sido confirmado. " .
                        "Recibirás tu entrega antes del " . now()->addWeek()->format('d/m/Y') . ". " .
                        "Resumen: " . $order->order_details . ". Total: S/ " . $order->total;
            } else {
                $mensaje = "📝 Tu pedido ha sido registrado. Por favor envía tu comprobante de pago para confirmarlo. " .
                        "Resumen: " . $order->order_details . ". Total: S/ " . $order->total;
            }

            try {
                // Verificar ventana de 24 horas
                $lastMessage = $order->conversation->messages()->latest()->first();
                $canSendFree = $lastMessage && $lastMessage->created_at->diffInHours(now()) < 24;

                if ($canSendFree) {
                    $whatsapp->sendText($contact->whatsapp_id, $mensaje);
                } else {
                    // Usar template de pedido registrado
                    $whatsapp->sendTemplate($contact->whatsapp_id, 'pedido_registrado', 'es', [
                        $order->client_name,
                        $order->order_details,
                        number_format($order->total, 2),
                        $isEfectivo ? 'en efectivo al recibir su pedido' : 'con el comprobante enviado'
                    ]);
                }
            } catch (\Exception $e) {
                \Log::error("Error al enviar mensaje de pedido: " . $e->getMessage());
            }
            // Guardar mensaje en el chat
            $conversation = Conversation::find($validated['conversation_id']);
            $metaMessageId = $result['messages'][0]['id'] ?? null;

            $message = Message::create([
                'conversation_id' => $order->conversation_id,
                'contact_id'      => $order->contact_id,
                'user_id'         => auth()->id(),
                'meta_message_id' => $metaMessageId,
                'direccion'       => 'outgoing',
                'tipo'            => 'text',
                'estado'          => 'sent',
                'texto_cuerpo'    => $mensaje,
            ]);

            // Emitir evento en tiempo real
            $messageData = [
                'id'               => $message->id,
                'conversation_id'  => $message->conversation_id,
                'texto_cuerpo'     => $message->texto_cuerpo,
                'tipo'             => $message->tipo,
                'direccion'        => $message->direccion,
                'created_at'       => $message->created_at,
                'attachment'       => null,
                'location'         => null,
                'reply_to'         => null,
                'urls'             => [],
            ];
            \App\Events\MessageSent::dispatch($messageData);

            // Actualizar lista de chats
            $contact = $conversation->contact;
            \App\Events\ConversationUpdated::dispatch([
                'id'                        => $conversation->id,
                'contact_name'              => $contact->nombre_whatsapp ?? $contact->whatsapp_id,
                'whatsapp_id'               => $contact->whatsapp_id,
                'estado'                    => $conversation->estado,
                'asignado_a'                => $conversation->user ? $conversation->user->nombre : null,
                'ultimo_agente'             => auth()->user()->nombre,
                'ultimo_mensaje_agente_hace'=> 'ahora',
                'last_message'              => 'Tú: ' . ($mensaje ?? 'Pedido'),
                'last_time'                 => now()->diffForHumans(),
                'unread_count'              => $contact->contador_sin_leer,
                'ultimo_lector_id'          => auth()->id(),
                'tags'                      => $contact->tags->map(fn($t) => [
                    'id'        => $t->id,
                    'nombre'    => $t->nombre,
                    'color_hex' => $t->color_hex,
                ]),
            ]);
        }

        return back()->with('success', 'Pedido confirmado y enviado a la cola de Delivery correctamente.');
    }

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