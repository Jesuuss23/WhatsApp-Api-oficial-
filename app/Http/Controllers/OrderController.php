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
    /** Lista de pedidos con filtros por estado, fecha y búsqueda. */
    public function index(Request $request)
    {
        $statuses = config('flows.order_statuses') + ['rechazado' => 'Rechazado'];
        $filters = [
            'status' => $request->query('status'),
            'search' => trim((string) $request->query('search', '')),
            'period' => $request->query('period', 'all'),
            'seller' => $request->query('seller'),
        ];

        $query = Order::with(['seller:id,nombre', 'repartidor:id,nombre', 'paymentMethod:id,title'])
            ->withCount([
                'syncDeliveries as sync_sent' => fn ($q) => $q->where('status', 'sent'),
                'syncDeliveries as sync_failed' => fn ($q) => $q->where('status', 'failed'),
                'syncDeliveries as sync_pending' => fn ($q) => $q->where('status', 'pending'),
            ])
            ->when($filters['status'], fn ($q, $s) => $q->where('status', $s))
            ->when($filters['seller'], fn ($q, $s) => $q->where('seller_type', $s))
            ->when($filters['search'], function ($q, $search) {
                $like = '%'.str_replace(['%', '_'], ['\\%', '\\_'], $search).'%';
                $q->where(fn ($w) => $w->where('client_name', 'like', $like)
                    ->orWhere('phone', 'like', $like)
                    ->orWhere('district', 'like', $like)
                    ->orWhere('id', ltrim($search, '#')));
            })
            ->when($filters['period'] === 'today', fn ($q) => $q->whereDate('created_at', today()))
            ->when($filters['period'] === 'week', fn ($q) => $q->where('created_at', '>=', now()->startOfWeek()))
            ->when($filters['period'] === 'month', fn ($q) => $q->where('created_at', '>=', now()->startOfMonth()));

        $counts = Order::query()
            ->selectRaw('status, count(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');

        $orders = $query->latest()->paginate(25)->withQueryString()->through(fn (Order $o) => [
            'id' => $o->id,
            'conversation_id' => $o->conversation_id,
            'client_name' => $o->client_name,
            'phone' => $o->phone,
            'district' => $o->district,
            'address' => $o->address,
            'details' => $o->order_details,
            'total' => (float) $o->total,
            'status' => $o->status,
            'status_label' => $statuses[$o->status] ?? $o->status,
            'seller_type' => $o->seller_type,
            'seller' => $o->seller?->nombre,
            'repartidor' => $o->repartidor?->nombre,
            'payment_method' => $o->paymentMethod?->title,
            'paid_at' => $o->paid_at?->toIso8601String(),
            'created_at' => $o->created_at?->toIso8601String(),
            // Envío al otro sistema: lo peor primero.
            'sync' => match (true) {
                $o->sync_failed > 0 => 'failed',
                $o->sync_pending > 0 => 'pending',
                $o->sync_sent > 0 => 'sent',
                default => null,
            },
            'external_ref' => $o->external_ref,
            'fulfillment' => $o->fulfillment_status ? (\App\Services\Orders\OrderFulfillment::STATUSES[$o->fulfillment_status] ?? $o->fulfillment_status) : null,
        ]);

        return \Inertia\Inertia::render('Orders/Index', [
            'orders' => $orders,
            'filters' => $filters,
            'statuses' => collect($statuses)->map(fn ($label, $value) => [
                'value' => $value,
                'label' => $label,
                'count' => (int) ($counts[$value] ?? 0),
            ])->values(),
        ]);
    }

    /** Pedido registrado a mano por un asesor desde el chat. */
    public function store(Request $request)
    {
        $data = $request->validate([
            'conversation_id' => ['required', 'exists:conversations,id'],
            'contact_id' => ['required', 'exists:contacts,id'],
            'client_name' => ['required', 'string', 'max:150'],
            'phone' => ['required', 'string', 'max:30'],
            'address' => ['required', 'string', 'max:500'],
            'district' => ['required', 'string', 'max:120'],
            'reference' => ['nullable', 'string', 'max:255'],
            'order_details' => ['required', 'string', 'max:5000'],
            'subtotal' => ['required', 'numeric', 'min:0', 'max:999999'],
            'delivery_cost' => ['nullable', 'numeric', 'min:0', 'max:9999'],
            'payment_method_id' => ['nullable', 'exists:payment_methods,id'],
            'context' => ['nullable', 'string', 'max:2000'],
            'payment_proof' => ['nullable', 'image', 'max:4096'],
            // Pin confirmado en el mapa (opcional).
            'delivery_lat' => ['nullable', 'required_with:delivery_lng', 'numeric', 'between:-90,90'],
            'delivery_lng' => ['nullable', 'required_with:delivery_lat', 'numeric', 'between:-180,180'],
        ]);
        $pinned = isset($data['delivery_lat'], $data['delivery_lng'])
            && \App\Services\Delivery\DeliveryRoute::valid((float) $data['delivery_lat'], (float) $data['delivery_lng']);
        if (! $pinned) {
            unset($data['delivery_lat'], $data['delivery_lng']);
        }

        $method = isset($data['payment_method_id']) ? PaymentMethod::find($data['payment_method_id']) : null;
        $proof = $request->hasFile('payment_proof')
            ? \App\Support\MediaStore::putUpload($request->file('payment_proof'), \App\Support\MediaStore::APP, 'payment-proofs')
            : null;

        $order = Order::create([
            ...collect($data)->except('payment_proof')->all(),
            'delivery_cost' => (float) ($data['delivery_cost'] ?? 0),
            // El total lo calcula el servidor.
            'total' => round((float) $data['subtotal'] + (float) ($data['delivery_cost'] ?? 0), 2),
            'seller_type' => 'humano',
            'user_id' => $request->user()->id,
            'payment_proof_photo' => $proof,
            'status' => ($proof || $method?->type === 'efectivo') ? 'pago_revision' : 'pendiente_pago',
            'location_source' => $pinned ? 'pin' : null,
        ]);

        return back()->with('success', "Pedido #{$order->id} registrado.");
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

        $previous = $order->payment_proof_photo;
        if ($request->hasFile('payment_proof')) {
            $validated['payment_proof_photo'] = \App\Support\MediaStore::putUpload($request->file('payment_proof'), \App\Support\MediaStore::APP, 'payment-proofs');
        }

        $order->update($validated);
        if ($previous && $previous !== $order->payment_proof_photo) {
            \App\Support\MediaStore::release($previous);
        }

        return back()->with('success', 'Información de pago actualizada.');
    }


    public function assignDelivery(Request $request, Order $order)
    {
        $request->validate(['repartidor_id' => 'required|exists:users,id']);
        abort_if($order->delivery_run_id, 422, 'Este pedido ya está programado. Adminístralo desde el tablero de despacho.');

        $order->update([
            'repartidor_id' => $request->repartidor_id,
            'status'        => 'en_ruta',
            'route_position' => null,
        ]);

        // Ubica la entrega y reordena la ruta del repartidor con el pedido nuevo.
        $routes = app(\App\Services\Delivery\DeliveryRoute::class);
        $routes->locate($order);
        $routes->optimize((int) $request->repartidor_id);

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