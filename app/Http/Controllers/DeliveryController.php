<?php

namespace App\Http\Controllers;

use App\Models\DeliverySetting;
use App\Models\Order;
use App\Models\User;
use App\Services\Delivery\CashBook;
use App\Services\Delivery\DeliveryRoute;
use App\Support\Audit;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

/**
 * Repartos: ruta sugerida del repartidor, entregas (también sin señal) y caja del día.
 */
class DeliveryController extends Controller
{
    public function __construct(private DeliveryRoute $routes, private CashBook $cash) {}

    public function index(Request $request)
    {
        $user = $request->user();
        $isCourier = $user->rol?->nombre === 'Repartidor';
        $today = now('America/Lima')->toDateString();

        $repartidores = $isCourier ? collect() : self::couriers()->map(fn (User $rep) => [
            'id' => $rep->id,
            'name' => $rep->nombre ?: $rep->name,
            'pending_count' => $rep->active_count,
        ]);

        $courierId = $isCourier ? $user->id : ($request->integer('repartidor_id') ?: null);
        $orders = $courierId ? $this->route($courierId) : collect();
        $depot = DeliverySetting::current();
        $start = $depot->hasDepot() ? [$depot->depot_lat, $depot->depot_lng] : null;

        return Inertia::render('Delivery/Dashboard', [
            'orders' => $orders->map(fn (Order $o) => self::present($o))->values(),
            'repartidores' => $repartidores,
            'selectedRepartidorId' => $isCourier ? null : $courierId,
            'routePlan' => [
                'links' => DeliveryRoute::mapsLinks($orders),
                'km' => DeliveryRoute::routeKm($orders, $start),
                'depot' => $depot->depot_address,
                'approximate' => $orders->where('location_source', 'distrito')->count(),
                'unknown' => $orders->whereNull('delivery_lat')->count(),
            ],
            'day' => $courierId ? collect($this->cash->summary($courierId, $today))->except('orders') : null,
            'canSettle' => $user->can('delivery.settle'),
        ]);
    }

    /** Pedidos activos del repartidor en el orden de la ruta (se calcula si falta). */
    private function route(int $courierId)
    {
        $orders = Order::with(['seller:id,name,nombre', 'paymentMethod:id,type,title'])
            ->where('repartidor_id', $courierId)->whereIn('status', DeliveryRoute::ACTIVE)->get();

        if ($orders->contains(fn ($o) => $o->route_position === null)) {
            $this->routes->optimize($courierId);
            $orders = $orders->fresh(['seller:id,name,nombre', 'paymentMethod:id,type,title']);
        }

        return $orders->sortBy([['route_position', 'asc'], ['id', 'asc']])->values();
    }

    public static function present(Order $o): array
    {
        return [
            'id' => $o->id,
            'client_name' => $o->client_name,
            'phone' => $o->phone,
            'address' => $o->address,
            'district' => $o->district,
            'reference' => $o->reference,
            'order_details' => $o->order_details,
            'total' => $o->total,
            'status' => $o->status,
            'route_position' => $o->route_position,
            'payment' => [
                'title' => $o->paymentMethod?->title,
                'on_delivery' => $o->paysOnDelivery(),
            ],
            'seller' => $o->seller ? ($o->seller->nombre ?: $o->seller->name) : null,
            'internal_conversation_id' => $o->internal_conversation_id,
            'location' => $o->delivery_lat !== null ? ['lat' => $o->delivery_lat, 'lng' => $o->delivery_lng, 'source' => $o->location_source] : null,
            'maps_url' => 'https://www.google.com/maps/search/?api=1&query='.rawurlencode(DeliveryRoute::stop($o)),
        ];
    }

    private static function couriers()
    {
        return User::whereHas('rol', fn ($q) => $q->where('nombre', 'Repartidor'))
            ->withCount(['orders as active_count' => fn ($q) => $q->whereIn('status', DeliveryRoute::ACTIVE)])
            ->orderBy('name')->get();
    }

    private function courierFor(Request $request): int
    {
        $user = $request->user();
        if ($user->rol?->nombre === 'Repartidor') {
            return $user->id;
        }
        $id = $request->integer('repartidor_id');
        abort_unless($id && User::whereKey($id)->exists(), 422, 'Elige un repartidor.');

        return $id;
    }

    /** Vuelve a calcular el orden sugerido. */
    public function optimize(Request $request)
    {
        $courierId = $this->courierFor($request);
        $this->routes->optimize($courierId);

        return back()->with('success', 'Ruta ordenada por cercanía.');
    }

    /** Sube o baja una parada (el repartidor conoce atajos que el cálculo no ve). */
    public function move(Request $request, Order $order)
    {
        $this->authorizeOrder($request, $order);
        $direction = $request->validate(['direction' => ['required', 'in:up,down']])['direction'];
        abort_unless(in_array($order->status, DeliveryRoute::ACTIVE, true), 422, 'Este pedido no está en reparto.');

        DB::transaction(function () use ($order, $direction) {
            $list = Order::where('repartidor_id', $order->repartidor_id)->whereIn('status', DeliveryRoute::ACTIVE)
                ->orderBy('route_position')->orderBy('id')->lockForUpdate()->get()->values();
            $i = $list->search(fn ($o) => $o->id === $order->id);
            $j = $direction === 'up' ? $i - 1 : $i + 1;
            if ($i === false || ! isset($list[$j])) {
                return;
            }
            [$list[$i], $list[$j]] = [$list[$j], $list[$i]];
            Order::withoutEvents(fn () => $list->each(fn ($o, $k) => $o->forceFill(['route_position' => $k + 1])->saveQuietly()));
        });

        return back();
    }

    /**
     * Registra una entrega. Si se hizo sin señal, llega después con la hora real
     * (`delivered_at`) y un identificador (`offline_ref`) para no registrarla dos veces.
     */
    public function completeOrder(Request $request, Order $order)
    {
        $this->authorizeOrder($request, $order);

        $data = $request->validate([
            'evidence' => ['required', 'image', 'max:8192'],
            'cash_received' => ['sometimes', 'boolean'],
            'cash_amount' => ['nullable', 'numeric', 'min:0', 'max:100000'],
            'delivered_at' => ['nullable', 'date'],
            'offline_ref' => ['nullable', 'string', 'max:64', 'regex:/^[A-Za-z0-9-]+$/'],
            'note' => ['nullable', 'string', 'max:255'],
        ]);

        // Reenvío de una entrega que ya se registró (la señal se cortó al responder).
        if (filled($data['offline_ref'] ?? null) && $order->offline_ref === $data['offline_ref']) {
            return $this->completed($request, $order, true);
        }
        if ($order->status === 'entregado') {
            return $this->failed($request, 'Este pedido ya figura como entregado.');
        }
        if (! in_array($order->status, DeliveryRoute::ACTIVE, true)) {
            return $this->failed($request, 'Este pedido ya no está en reparto (pudo cancelarse o reasignarse).');
        }

        $onDelivery = $order->loadMissing('paymentMethod')->paysOnDelivery();
        $amount = null;
        if ($onDelivery) {
            if (! $request->boolean('cash_received') && ! isset($data['cash_amount'])) {
                return $this->failed($request, 'Confirma cuánto cobraste en efectivo.', 'cash_amount');
            }
            $amount = isset($data['cash_amount']) ? round((float) $data['cash_amount'], 2) : $order->total;
        }

        // La hora real de la entrega: la que marcó el teléfono, si es de las últimas 72 horas.
        $deliveredAt = now();
        if (filled($data['delivered_at'] ?? null)) {
            $at = Carbon::parse($data['delivered_at']);
            if ($at->lessThanOrEqualTo(now()) && $at->greaterThan(now()->subHours(72))) {
                $deliveredAt = $at;
            }
        }

        $path = \App\Support\MediaStore::putUpload($request->file('evidence'), \App\Support\MediaStore::APP, 'delivery-evidence');

        $done = DB::transaction(function () use ($order, $path, $deliveredAt, $amount, $data) {
            $fresh = Order::whereKey($order->id)->lockForUpdate()->first();
            if (! in_array($fresh->status, DeliveryRoute::ACTIVE, true)) {
                return false;
            }
            $fresh->update([
                'status' => 'entregado',
                'delivery_evidence_photo' => $path,
                'delivered_at' => $deliveredAt,
                'cash_collected' => $amount,
                'delivery_note' => $data['note'] ?? null,
                'offline_ref' => $data['offline_ref'] ?? null,
                'delivery_synced_at' => filled($data['offline_ref'] ?? null) ? now() : null,
            ]);

            return true;
        });

        if (! $done) {
            \App\Support\MediaStore::release($path);

            return $this->failed($request, 'Este pedido ya figura como entregado.');
        }

        // El aviso al cliente y la encuesta salen solos al pasar a «entregado».
        return $this->completed($request, $order->fresh(), false);
    }

    private function completed(Request $request, Order $order, bool $repeated)
    {
        if ($request->expectsJson()) {
            return response()->json([
                'ok' => true,
                'order_id' => $order->id,
                'repeated' => $repeated,
                'delivered_at' => $order->delivered_at?->toIso8601String(),
            ]);
        }

        return back()->with('success', 'Entrega confirmada.');
    }

    private function failed(Request $request, string $message, string $field = 'order')
    {
        throw ValidationException::withMessages([$field => $message]);
    }

    private function authorizeOrder(Request $request, Order $order): void
    {
        $user = $request->user();
        abort_if($user->rol?->nombre === 'Repartidor' && $order->repartidor_id !== $user->id, 403);
    }

    // ---------------------------------------------------------------------
    // Caja del día
    // ---------------------------------------------------------------------

    public function settlement(Request $request)
    {
        $date = $request->query('date');
        $date = $date && preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) ? $date : now('America/Lima')->toDateString();

        $rows = self::couriers()->map(fn (User $rep) => ['name' => $rep->nombre ?: $rep->name] + $this->cash->summary($rep->id, $date))
            ->filter(fn ($r) => $r['delivered'] > 0 || $r['settlement'])
            ->values();

        $depot = DeliverySetting::current();

        return Inertia::render('Delivery/Settlement', [
            'date' => $date,
            'today' => now('America/Lima')->toDateString(),
            'rows' => $rows,
            'totals' => [
                'delivered' => $rows->sum('delivered'),
                'expected' => round($rows->sum('expected'), 2),
                'collected' => round($rows->sum('collected'), 2),
                'handed_over' => round($rows->sum(fn ($r) => $r['settlement']['handed_over'] ?? 0), 2),
                'open' => $rows->whereNull('settlement')->count(),
            ],
            'depot' => ['address' => $depot->depot_address, 'lat' => $depot->depot_lat, 'lng' => $depot->depot_lng],
        ]);
    }

    public function close(Request $request)
    {
        $data = $request->validate([
            'repartidor_id' => ['required', 'exists:users,id'],
            'date' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.now('America/Lima')->toDateString()],
            'handed_over' => ['required', 'numeric', 'min:0', 'max:1000000'],
            'note' => ['nullable', 'string', 'max:500'],
        ], ['handed_over.required' => 'Escribe cuánto efectivo entregó.']);

        $settlement = $this->cash->close(User::findOrFail($data['repartidor_id']), $data['date'], (float) $data['handed_over'], $data['note'] ?? null, $request->user());

        $msg = abs($settlement->difference) < 0.01
            ? 'Caja cerrada: cuadra.'
            : 'Caja cerrada: '.($settlement->difference > 0 ? 'sobran' : 'faltan').' S/ '.number_format(abs($settlement->difference), 2).'.';

        return back()->with(abs($settlement->difference) < 0.01 ? 'success' : 'error', $msg);
    }

    /** Punto de partida de las rutas: un enlace de Google Maps o «-12.05, -77.04». */
    public function updateSettings(Request $request)
    {
        $data = $request->validate(['depot_address' => ['nullable', 'string', 'max:255']]);
        $settings = DeliverySetting::current();
        $text = trim((string) ($data['depot_address'] ?? ''));

        if ($text === '') {
            $settings->update(['depot_address' => null, 'depot_lat' => null, 'depot_lng' => null]);
        } else {
            $coords = DeliveryRoute::fromText($text);
            if (! $coords) {
                throw ValidationException::withMessages(['depot_address' => 'Pega un enlace de Google Maps que tenga coordenadas (con «@-12.0…,-77.0…») o escríbelas así: -12.0464, -77.0428.']);
            }
            $settings->update(['depot_address' => $text, 'depot_lat' => $coords[0], 'depot_lng' => $coords[1]]);
        }

        Audit::log('delivery.settings_updated', $settings, ['depot' => $settings->depot_address]);

        return back()->with('success', 'Punto de partida guardado. Las rutas nuevas salen desde ahí.');
    }
}
