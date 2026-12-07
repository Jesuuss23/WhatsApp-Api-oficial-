<?php

namespace App\Http\Controllers;

use App\Models\DeliverySetting;
use App\Models\DeliverySchedule;
use App\Models\DeliveryScheduleException;
use App\Models\DeliveryRun;
use App\Services\Alerts\AlertService;
use App\Services\Messaging\CustomerNotifier;
use App\Models\Order;
use App\Models\User;
use App\Services\Delivery\CashBook;
use App\Services\Delivery\DeliveryRoute;
use App\Services\Delivery\DeliveryRuns;
use App\Services\Delivery\DeliverySchedulePlanner;
use App\Support\Audit;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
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
        $activeRun = $courierId
            ? DeliveryRun::query()->where('repartidor_id', $courierId)->where('status', DeliveryRun::IN_ROUTE)->latest('started_at')->first()
            : null;
        $depot = DeliverySetting::current();
        $start = $depot->hasDepot() ? [$depot->depot_lat, $depot->depot_lng] : null;
        $estimates = $activeRun
            ? $this->routes->estimateRun($activeRun, $orders->where('delivery_run_id', $activeRun->id), $depot)
            : [];

        return Inertia::render('Delivery/Dashboard', [
            'orders' => $orders->map(function (Order $o) use ($estimates) {
                $presented = self::present($o);
                $estimate = $estimates[$o->id] ?? null;
                $presented['estimated_at'] = $estimate['estimated_at'] ?? null;
                $presented['eta_window_risk'] = $estimate['window_risk'] ?? false;
                $presented['eta_overdue'] = $estimate['overdue'] ?? false;
                $presented['eta_location_approximate'] = $estimate['location_approximate'] ?? false;

                return $presented;
            })->values(),
            'activeRun' => $activeRun ? [
                'id' => $activeRun->id,
                'name' => $activeRun->name,
                'started_at' => $activeRun->started_at?->toIso8601String(),
                'last_location_at' => $activeRun->last_location_at?->toIso8601String(),
            ] : null,
            'repartidores' => $repartidores,
            'failureReasons' => collect(Order::FAILURE_REASONS)->except('no_visitado')->map(fn ($label, $value) => ['value' => $value, 'label' => $label])->values(),
            'selectedRepartidorId' => $isCourier ? null : $courierId,
            'routePlan' => [
                'links' => DeliveryRoute::mapsLinks($orders),
                'km' => DeliveryRoute::routeKm($orders, $start),
                'depot' => $depot->depot_address,
                'depot_point' => $depot->hasDepot() ? ['lat' => $depot->depot_lat, 'lng' => $depot->depot_lng] : null,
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
        $orders = Order::with(['seller:id,name,nombre', 'paymentMethod:id,type,title', 'deliveryRun'])
            ->where('repartidor_id', $courierId)
            ->whereIn('status', DeliveryRoute::ACTIVE)
            ->where(fn ($query) => $query->whereNull('delivery_run_id')
                ->orWhereHas('deliveryRun', fn ($run) => $run->where('status', DeliveryRun::IN_ROUTE)))
            ->get();

        if ($orders->contains(fn ($o) => $o->route_position === null)) {
            $this->routes->optimize($courierId);
            $orders = $orders->fresh(['seller:id,name,nombre', 'paymentMethod:id,type,title', 'deliveryRun']);
        }

        return $orders->sortBy([['route_position', 'asc'], ['id', 'asc']])->values();
    }

    public static function present(Order $o): array
    {
        return [
            'id' => $o->id,
            'status' => $o->status,
            'client_name' => $o->client_name,
            'phone' => $o->phone,
            'address' => $o->address,
            'district' => $o->district,
            'reference' => $o->reference,
            'order_details' => $o->order_details,
            'total' => $o->total,
            'status' => $o->status,
            'route_position' => $o->route_position,
            'arrived_at' => $o->arrived_at?->toIso8601String(),
            'arrival_location' => $o->arrival_lat !== null && $o->arrival_lng !== null
                ? ['lat' => $o->arrival_lat, 'lng' => $o->arrival_lng, 'accuracy' => $o->arrival_accuracy]
                : null,
            'delivery_window_start' => $o->delivery_window_start ? substr((string) $o->delivery_window_start, 0, 5) : null,
            'delivery_window_end' => $o->delivery_window_end ? substr((string) $o->delivery_window_end, 0, 5) : null,
            'delivery_run' => $o->deliveryRun ? [
                'name' => $o->deliveryRun->name,
                'departure_time' => substr((string) $o->deliveryRun->departure_time, 0, 5),
            ] : null,
            'payment' => [
                'title' => $o->paymentMethod?->title,
                'on_delivery' => $o->paysOnDelivery(),
            ],
            'seller' => $o->seller ? ($o->seller->nombre ?: $o->seller->name) : null,
            'internal_conversation_id' => $o->internal_conversation_id,
            'location' => OrderLocationController::present($o),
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
        abort_if($order->delivery_run_id && $order->deliveryRun?->status !== DeliveryRun::IN_ROUTE, 422, 'Esta salida todavía no está en ruta.');

        DB::transaction(function () use ($order, $direction) {
            $list = Order::where('repartidor_id', $order->repartidor_id)
                ->whereIn('status', DeliveryRoute::ACTIVE)
                ->where(fn ($query) => $query->whereNull('delivery_run_id')
                    ->orWhereHas('deliveryRun', fn ($run) => $run->where('status', DeliveryRun::IN_ROUTE)))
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
        if ($order->delivery_run_id && $order->deliveryRun?->status !== DeliveryRun::IN_ROUTE) {
            return $this->failed($request, 'La salida asignada todavía no está en ruta.');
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

            app(DeliveryRuns::class)->closeIfFinished($fresh->delivery_run_id, $deliveredAt);

            return true;
        });

        if (! $done) {
            \App\Support\MediaStore::release($path);

            return $this->failed($request, 'Este pedido ya figura como entregado.');
        }

        // El aviso al cliente y la encuesta salen solos al pasar a «entregado».
        return $this->completed($request, $order->fresh(), false);
    }

    /**
     * «No entregado»: el repartidor no pudo entregar y deja el motivo. Igual que
     * las entregas, puede llegar después (sin señal) con su hora y un identificador.
     */
    public function failOrder(Request $request, Order $order)
    {
        $this->authorizeOrder($request, $order);

        $data = $request->validate([
            'reason' => ['required', Rule::in(array_keys(Order::FAILURE_REASONS))],
            'note' => ['nullable', 'string', 'max:255', Rule::requiredIf($request->input('reason') === 'otro')],
            'failed_at' => ['nullable', 'date'],
            'offline_ref' => ['nullable', 'string', 'max:64', 'regex:/^[A-Za-z0-9-]+$/'],
        ]);

        $ref = $data['offline_ref'] ?? null;
        if (filled($ref) && $order->failure_ref === $ref) {
            return $this->failedRecorded($request, $order, true);
        }
        if ($order->status !== 'en_ruta') {
            return $this->failed($request, $order->status === 'entregado'
                ? 'Este pedido ya figura como entregado.'
                : 'Este pedido no está en ruta (pudo cancelarse o reasignarse).');
        }
        if ($order->delivery_run_id && $order->deliveryRun?->status !== DeliveryRun::IN_ROUTE) {
            return $this->failed($request, 'La salida asignada no está en ruta.');
        }

        $failedAt = now();
        if (filled($data['failed_at'] ?? null)) {
            $at = Carbon::parse($data['failed_at']);
            if ($at->lessThanOrEqualTo(now()) && $at->greaterThan(now()->subHours(72))) {
                $failedAt = $at;
            }
        }

        $done = DB::transaction(function () use ($order, $data, $failedAt, $ref) {
            $fresh = Order::whereKey($order->id)->lockForUpdate()->first();
            if ($fresh->status !== 'en_ruta') {
                return false;
            }
            $fresh->update([
                'status' => 'no_entregado',
                'delivery_attempts' => $fresh->delivery_attempts + 1,
                'failed_at' => $failedAt,
                'failure_reason' => $data['reason'],
                'failure_note' => $data['note'] ?? null,
                'failure_ref' => $ref,
                'route_position' => null,
            ]);
            app(DeliveryRuns::class)->closeIfFinished($fresh->delivery_run_id, $failedAt);

            return true;
        });

        if (! $done) {
            return $this->failed($request, 'Este pedido ya no está en ruta.');
        }

        $fresh = $order->fresh(['deliveryRun']);
        Audit::log('delivery.order_failed', $fresh, [
            'delivery_run_id' => $fresh->delivery_run_id,
            'reason' => $fresh->failure_reason,
            'note' => $fresh->failure_note,
            'attempt' => $fresh->delivery_attempts,
        ]);
        $this->alertFailure($fresh);

        return $this->failedRecorded($request, $fresh, false);
    }

    /**
     * Terminar la salida aunque queden paradas: las que no se visitaron pasan a
     * «No entregado» para que despacho las reprograme.
     */
    public function finishRun(Request $request, DeliveryRun $run)
    {
        $user = $request->user();
        if ($user->rol?->nombre === 'Repartidor') {
            abort_unless((int) $run->repartidor_id === (int) $user->id, 403);
        } else {
            abort_unless($user->can('delivery.settle'), 403);
        }

        $pending = DB::transaction(function () use ($run) {
            $locked = DeliveryRun::whereKey($run->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== DeliveryRun::IN_ROUTE) {
                throw ValidationException::withMessages(['run' => 'La salida no está en ruta.']);
            }
            $orders = Order::where('delivery_run_id', $locked->id)->whereIn('status', DeliveryRoute::ACTIVE)->lockForUpdate()->get();
            foreach ($orders as $order) {
                $order->update([
                    'status' => 'no_entregado',
                    'delivery_attempts' => $order->delivery_attempts + 1,
                    'failed_at' => now(),
                    'failure_reason' => 'no_visitado',
                    'failure_note' => null,
                    'route_position' => null,
                ]);
            }
            app(DeliveryRuns::class)->closeIfFinished($locked->id);

            return $orders;
        });

        Audit::log('delivery.run_finished', $run->fresh(), ['not_visited' => $pending->pluck('id')->values()->all()]);
        $pending->each(fn (Order $order) => $this->alertFailure($order->fresh()));

        $message = $pending->isEmpty()
            ? 'Salida terminada.'
            : 'Salida terminada. '.$pending->count().' pedido(s) quedaron como «No entregado» para reprogramar.';
        if ($request->expectsJson()) {
            return response()->json(['ok' => true, 'not_visited' => $pending->pluck('id')->values()]);
        }

        return back()->with('success', $message);
    }

    private function failedRecorded(Request $request, Order $order, bool $repeated)
    {
        if ($request->expectsJson()) {
            return response()->json([
                'ok' => true,
                'order_id' => $order->id,
                'repeated' => $repeated,
                'failed_at' => $order->failed_at?->toIso8601String(),
            ]);
        }

        return back()->with('success', 'Registrado como «No entregado».');
    }

    private function alertFailure(Order $order): void
    {
        $date = $order->deliveryRun?->delivery_date?->format('Y-m-d');
        rescue(fn () => app(AlertService::class)->send(
            'delivery_failed',
            "No entregado · pedido #{$order->id}",
            trim(($order->client_name ?: 'Cliente').' · '.(Order::FAILURE_REASONS[$order->failure_reason] ?? 'Sin motivo').($order->failure_note ? " · {$order->failure_note}" : '')),
            [
                'url' => $date ? route('delivery.dispatch', ['date' => $date], false) : route('delivery.dispatch', [], false),
                'data' => ['order_id' => $order->id, 'delivery_run_id' => $order->delivery_run_id],
            ],
        ), report: true);
    }

    /** El repartidor confirma que llegó a la dirección, aunque aún no termine la entrega. */
    public function arriveOrder(Request $request, Order $order)
    {
        $user = $request->user();
        abort_unless($user->rol?->nombre === 'Repartidor' && (int) $order->repartidor_id === (int) $user->id, 403);

        $data = $request->validate([
            'arrived_at' => ['nullable', 'date'],
            'arrival_lat' => ['nullable', 'required_with:arrival_lng', 'numeric', 'between:-90,90'],
            'arrival_lng' => ['nullable', 'required_with:arrival_lat', 'numeric', 'between:-180,180'],
            'arrival_accuracy' => ['nullable', 'numeric', 'min:0', 'max:5000'],
        ]);

        $arrivedAt = filled($data['arrived_at'] ?? null) ? Carbon::parse($data['arrived_at']) : now();
        if ($arrivedAt->greaterThan(now()->addMinutes(5)) || $arrivedAt->lessThan(now()->subHours(72))) {
            throw ValidationException::withMessages(['arrived_at' => 'La hora de llegada está fuera del rango permitido.']);
        }

        $recorded = DB::transaction(function () use ($order, $user, $data, $arrivedAt) {
            $fresh = Order::whereKey($order->id)->lockForUpdate()->firstOrFail();
            if ((int) $fresh->repartidor_id !== (int) $user->id) {
                abort(403);
            }
            if ($fresh->arrived_at) {
                return false;
            }
            if (! in_array($fresh->status, ['en_ruta', 'entregado'], true)) {
                throw ValidationException::withMessages(['order' => 'El pedido aún no está en ruta.']);
            }

            if ($fresh->delivery_run_id) {
                $run = DeliveryRun::whereKey($fresh->delivery_run_id)->lockForUpdate()->firstOrFail();
                $runIsOpen = $run->status === DeliveryRun::IN_ROUTE;
                $offlineDelivered = $fresh->status === 'entregado'
                    && $run->status === DeliveryRun::COMPLETED
                    && $fresh->delivered_at
                    && $arrivedAt->lessThanOrEqualTo($fresh->delivered_at);
                if ((int) $run->repartidor_id !== (int) $user->id || (! $runIsOpen && ! $offlineDelivered)) {
                    throw ValidationException::withMessages(['order' => 'La salida ya no está disponible para registrar la llegada.']);
                }
                if ($run->started_at && $arrivedAt->lessThan($run->started_at)) {
                    throw ValidationException::withMessages(['arrived_at' => 'La llegada no puede ser anterior al inicio de la salida.']);
                }
            }

            if ($fresh->status === 'entregado' && $fresh->delivered_at && $arrivedAt->greaterThan($fresh->delivered_at)) {
                throw ValidationException::withMessages(['arrived_at' => 'La llegada no puede ser posterior a la entrega.']);
            }

            $fresh->update([
                'arrived_at' => $arrivedAt,
                'arrival_lat' => $data['arrival_lat'] ?? null,
                'arrival_lng' => $data['arrival_lng'] ?? null,
                'arrival_accuracy' => $data['arrival_accuracy'] ?? null,
            ]);

            return true;
        });

        $fresh = $order->fresh(['deliveryRun']);
        if ($recorded) {
            Audit::log('delivery.order_arrived', $fresh, [
                'delivery_run_id' => $fresh->delivery_run_id,
                'repartidor_id' => $fresh->repartidor_id,
                'arrived_at' => $fresh->arrived_at?->toIso8601String(),
            ]);

            if ($fresh->status !== 'entregado') {
                rescue(fn () => app(CustomerNotifier::class)->orderArrived($fresh), report: true);
            }
            $date = $fresh->deliveryRun?->delivery_date?->format('Y-m-d');
            rescue(fn () => app(AlertService::class)->send(
                'delivery_arrived',
                "Llegada registrada · pedido #{$fresh->id}",
                trim(($fresh->client_name ?: 'Cliente').($fresh->district ? " · {$fresh->district}" : '').($fresh->address ? " · {$fresh->address}" : ''), ' ·'),
                [
                    'url' => $date ? route('delivery.dispatch', ['date' => $date], false) : route('delivery.index', [], false),
                    'data' => ['order_id' => $fresh->id, 'delivery_run_id' => $fresh->delivery_run_id],
                ],
            ), report: true);
        }

        if ($request->expectsJson()) {
            return response()->json([
                'ok' => true,
                'order_id' => $fresh->id,
                'repeated' => ! $recorded,
                'arrived_at' => $fresh->arrived_at?->toIso8601String(),
            ]);
        }

        return back()->with('success', 'Llegada registrada.');
    }

    /** Guarda la última ubicación de la salida solo mientras está en ruta. */
    public function shareLocation(Request $request, DeliveryRun $run)
    {
        $this->authorizeCourierRun($request, $run);
        abort_unless($run->status === DeliveryRun::IN_ROUTE, 422, 'La salida no está en ruta.');

        $data = $request->validate([
            'latitude' => ['required', 'numeric', 'between:-90,90'],
            'longitude' => ['required', 'numeric', 'between:-180,180'],
            'accuracy' => ['nullable', 'numeric', 'min:0', 'max:5000'],
        ]);

        $run->update([
            'last_lat' => $data['latitude'],
            'last_lng' => $data['longitude'],
            'last_accuracy' => $data['accuracy'] ?? null,
            'last_location_at' => now(),
        ]);

        return response()->json(['ok' => true, 'last_location_at' => $run->last_location_at?->toIso8601String()]);
    }

    /** El repartidor deja de compartir su ubicación. */
    public function stopLocationSharing(Request $request, DeliveryRun $run)
    {
        $this->authorizeCourierRun($request, $run);
        $run->update([
            'last_lat' => null,
            'last_lng' => null,
            'last_accuracy' => null,
            'last_location_at' => null,
        ]);

        return response()->json(['ok' => true]);
    }

    private function authorizeCourierRun(Request $request, DeliveryRun $run): void
    {
        $user = $request->user();
        abort_unless($user->rol?->nombre === 'Repartidor' && (int) $run->repartidor_id === (int) $user->id, 403);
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
        $data = $request->validate([
            'depot_address' => ['sometimes', 'nullable', 'string', 'max:255'],
            'average_speed_kmh' => ['sometimes', 'required', 'numeric', 'between:5,80'],
            'distance_margin_percent' => ['sometimes', 'required', 'integer', 'between:0,100'],
            'stop_service_minutes' => ['sometimes', 'required', 'integer', 'between:0,120'],
            'google_routes_key' => ['sometimes', 'nullable', 'string', 'max:200'],
            'google_routes_monthly_limit' => ['sometimes', 'required', 'integer', 'between:0,100000'],
        ]);
        // La clave de Google (con facturación) solo la cambia el superadministrador.
        if ((array_key_exists('google_routes_key', $data) || array_key_exists('google_routes_monthly_limit', $data)) && ! $request->user()->isSuperAdmin()) {
            abort(403, 'Solo el superadministrador configura las rutas de Google.');
        }
        $settings = DeliverySetting::current();
        $changes = [];

        if (array_key_exists('depot_address', $data)) {
            $text = trim((string) ($data['depot_address'] ?? ''));
            if ($text === '') {
                $changes['depot_address'] = null;
                $changes['depot_lat'] = null;
                $changes['depot_lng'] = null;
            } else {
                $coords = DeliveryRoute::fromText($text);
                if (! $coords) {
                    throw ValidationException::withMessages(['depot_address' => 'Pega un enlace de Google Maps que tenga coordenadas (con «@-12.0…,-77.0…») o escríbelas así: -12.0464, -77.0428.']);
                }
                $changes['depot_address'] = $text;
                $changes['depot_lat'] = $coords[0];
                $changes['depot_lng'] = $coords[1];
            }
        }

        if (array_key_exists('google_routes_key', $data)) {
            // Vacío = se quita la clave; «••••» (sin cambios) se ignora.
            $key = trim((string) ($data['google_routes_key'] ?? ''));
            if (! str_starts_with($key, '••')) {
                $changes['google_routes_key'] = $key === '' ? null : $key;
                $changes['google_routes_last_error'] = null;
            }
        }
        foreach (['average_speed_kmh', 'distance_margin_percent', 'stop_service_minutes', 'google_routes_monthly_limit'] as $field) {
            if (array_key_exists($field, $data)) {
                $changes[$field] = $data[$field];
            }
        }

        if ($changes) {
            $settings->update($changes);
        }
        Audit::log('delivery.settings_updated', $settings, ['updated_fields' => array_keys($changes)]);

        return back()->with('success', 'Parámetros de ubicación y estimación guardados.');
    }

    // ---------------------------------------------------------------------
    // Calendario semanal de salidas y excepciones por fecha
    // ---------------------------------------------------------------------

    public function schedules()
    {
        $today = now('America/Lima')->toDateString();
        $routeSettings = DeliverySetting::current();
        $schedules = DeliverySchedule::query()->orderBy('weekday')->orderBy('departure_time')->get();
        $exceptions = DeliveryScheduleException::query()
            ->with('schedule')
            ->whereDate('exception_date', '>=', $today)
            ->orderBy('exception_date')
            ->orderBy('departure_time')
            ->orderBy('id')
            ->get();

        return Inertia::render('Delivery/Schedules', [
            'googleRoutes' => [
                'configured' => filled($routeSettings->google_routes_key),
                'can_manage' => request()->user()->isSuperAdmin(),
                'monthly_limit' => (int) $routeSettings->google_routes_monthly_limit,
                'used' => $routeSettings->googleRoutesUsedThisMonth(),
                'last_used_at' => $routeSettings->google_routes_last_used_at?->toIso8601String(),
                'last_error' => $routeSettings->google_routes_last_error,
                'has_depot' => $routeSettings->hasDepot(),
            ],
            'today' => $today,
            'weekdays' => [
                ['value' => 1, 'label' => 'Lunes'],
                ['value' => 2, 'label' => 'Martes'],
                ['value' => 3, 'label' => 'Miércoles'],
                ['value' => 4, 'label' => 'Jueves'],
                ['value' => 5, 'label' => 'Viernes'],
                ['value' => 6, 'label' => 'Sábado'],
                ['value' => 7, 'label' => 'Domingo'],
            ],
            'schedules' => $schedules->map(fn (DeliverySchedule $schedule) => [
                'id' => $schedule->id,
                'name' => $schedule->name,
                'weekday' => (int) $schedule->weekday,
                'departure_time' => substr((string) $schedule->departure_time, 0, 5),
                'cutoff_time' => substr((string) $schedule->cutoff_time, 0, 5),
                'cutoff_days_before' => (int) $schedule->cutoff_days_before,
                'max_stops' => $schedule->max_stops,
                'is_active' => (bool) $schedule->is_active,
            ])->values(),
            'exceptions' => $exceptions->map(fn (DeliveryScheduleException $exception) => [
                'id' => $exception->id,
                'exception_date' => $exception->exception_date->format('Y-m-d'),
                'kind' => $exception->kind,
                'schedule_id' => $exception->schedule_id,
                'schedule_name' => $exception->schedule?->name,
                'name' => $exception->name,
                'departure_time' => $exception->departure_time ? substr((string) $exception->departure_time, 0, 5) : null,
                'cutoff_time' => $exception->cutoff_time ? substr((string) $exception->cutoff_time, 0, 5) : null,
                'cutoff_days_before' => $exception->cutoff_days_before,
                'max_stops' => $exception->max_stops,
                'note' => $exception->note,
            ])->values(),
            'preview' => $this->schedulePreview(),
            'routeEstimates' => [
                'average_speed_kmh' => (float) $routeSettings->average_speed_kmh,
                'distance_margin_percent' => (int) $routeSettings->distance_margin_percent,
                'stop_service_minutes' => (int) $routeSettings->stop_service_minutes,
            ],
        ]);
    }

    public function storeSchedule(Request $request)
    {
        $data = $this->validatedSchedule($request);
        $schedule = DeliverySchedule::create($data);
        Audit::log('delivery.schedule_created', $schedule, $schedule->only([
            'name', 'weekday', 'departure_time', 'cutoff_time', 'cutoff_days_before', 'max_stops', 'is_active',
        ]));

        return back()->with('success', 'Salida semanal guardada.');
    }

    public function updateSchedule(Request $request, DeliverySchedule $schedule)
    {
        $data = $this->validatedSchedule($request);
        $schedule->update($data);
        Audit::log('delivery.schedule_updated', $schedule, Audit::diff($schedule));

        return back()->with('success', 'Salida semanal actualizada.');
    }

    public function destroySchedule(DeliverySchedule $schedule)
    {
        $summary = $schedule->only(['name', 'weekday', 'departure_time']);
        $schedule->delete();
        Audit::log('delivery.schedule_deleted', $schedule, $summary);

        return back()->with('success', 'Salida semanal eliminada.');
    }

    public function storeScheduleException(Request $request)
    {
        $today = now('America/Lima')->toDateString();
        $data = $request->validate([
            'exception_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:'.$today],
            'kind' => ['required', 'in:closed,cancel,override,extra'],
            'schedule_id' => ['nullable', 'required_if:kind,cancel,override', 'integer', 'exists:delivery_schedules,id'],
            'name' => ['nullable', 'required_if:kind,extra', 'string', 'max:80'],
            'departure_time' => ['nullable', 'required_if:kind,override,extra', 'date_format:H:i'],
            'cutoff_time' => ['nullable', 'required_if:kind,override,extra', 'date_format:H:i'],
            'cutoff_days_before' => ['nullable', 'required_if:kind,override,extra', 'integer', 'in:0,1'],
            'max_stops' => ['nullable', 'integer', 'min:1', 'max:250'],
            'note' => ['nullable', 'string', 'max:255'],
        ]);

        if (in_array($data['kind'], ['override', 'extra'], true)) {
            $this->assertCutoffBeforeDeparture([
                'cutoff_days_before' => $data['cutoff_days_before'],
                'cutoff_time' => $data['cutoff_time'],
                'departure_time' => $data['departure_time'],
            ]);
        }

        $date = Carbon::parse($data['exception_date'], 'America/Lima');
        if (in_array($data['kind'], ['cancel', 'override'], true)) {
            $schedule = DeliverySchedule::findOrFail($data['schedule_id']);
            if ((int) $schedule->weekday !== $date->isoWeekday()) {
                throw ValidationException::withMessages([
                    'schedule_id' => 'Elige una salida semanal que corresponda al día de la excepción.',
                ]);
            }
            $alreadyChanged = DeliveryScheduleException::query()
                ->whereDate('exception_date', $data['exception_date'])
                ->where('schedule_id', $schedule->id)
                ->whereIn('kind', ['cancel', 'override'])
                ->exists();
            if ($alreadyChanged) {
                throw ValidationException::withMessages([
                    'schedule_id' => 'Esa salida ya tiene una excepción para esta fecha.',
                ]);
            }
        }

        if ($data['kind'] === 'closed' && DeliveryScheduleException::query()
            ->whereDate('exception_date', $data['exception_date'])
            ->where('kind', 'closed')
            ->exists()) {
            throw ValidationException::withMessages(['kind' => 'Ese día ya figura como cerrado.']);
        }

        if (in_array($data['kind'], ['override', 'extra'], true)) {
            $this->assertCutoffBeforeDeparture($data);
        }

        $payload = [
            'exception_date' => $data['exception_date'],
            'kind' => $data['kind'],
            'note' => filled($data['note'] ?? null) ? trim($data['note']) : null,
        ];
        if (in_array($data['kind'], ['cancel', 'override'], true)) {
            $payload['schedule_id'] = $data['schedule_id'];
        }
        if ($data['kind'] === 'override') {
            $payload += [
                'departure_time' => $data['departure_time'],
                'cutoff_time' => $data['cutoff_time'],
                'cutoff_days_before' => (int) $data['cutoff_days_before'],
                'max_stops' => $data['max_stops'] ?? null,
            ];
        }
        if ($data['kind'] === 'extra') {
            $payload += [
                'name' => trim($data['name']),
                'departure_time' => $data['departure_time'],
                'cutoff_time' => $data['cutoff_time'],
                'cutoff_days_before' => (int) $data['cutoff_days_before'],
                'max_stops' => $data['max_stops'] ?? null,
            ];
        }

        $exception = DeliveryScheduleException::create($payload);
        Audit::log('delivery.schedule_exception_created', $exception, $payload);

        return back()->with('success', 'Excepción de calendario guardada.');
    }

    public function destroyScheduleException(DeliveryScheduleException $exception)
    {
        $summary = $exception->only(['exception_date', 'kind', 'schedule_id', 'name', 'note']);
        $exception->delete();
        Audit::log('delivery.schedule_exception_deleted', $exception, $summary);

        return back()->with('success', 'Excepción eliminada.');
    }

    private function validatedSchedule(Request $request): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:80'],
            'weekday' => ['required', 'integer', 'between:1,7'],
            'departure_time' => ['required', 'date_format:H:i'],
            'cutoff_time' => ['required', 'date_format:H:i'],
            'cutoff_days_before' => ['required', 'integer', 'in:0,1'],
            'max_stops' => ['nullable', 'integer', 'min:1', 'max:250'],
            'is_active' => ['required', 'boolean'],
        ]);
        $this->assertCutoffBeforeDeparture($data);

        return $data;
    }

    private function assertCutoffBeforeDeparture(array $data): void
    {
        if ((int) $data['cutoff_days_before'] === 0 && $data['cutoff_time'] >= $data['departure_time']) {
            throw ValidationException::withMessages([
                'cutoff_time' => 'La hora límite debe ser anterior a la salida. Si recibes pedidos el día anterior, elige esa opción.',
            ]);
        }
    }

    private function schedulePreview(): array
    {
        return app(DeliverySchedulePlanner::class)->preview(14);
    }

}
