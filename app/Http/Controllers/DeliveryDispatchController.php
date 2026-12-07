<?php

namespace App\Http\Controllers;

use App\Models\DeliveryRun;
use App\Models\DeliverySetting;
use App\Models\Order;
use App\Models\InternalConversation;
use App\Models\InternalMessage;
use App\Models\User;
use App\Services\Delivery\DeliveryRoute;
use App\Services\Delivery\DeliverySchedulePlanner;
use App\Support\Audit;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

class DeliveryDispatchController extends Controller
{
    private const TIMEZONE = 'America/Lima';

    public function __construct(private DeliveryRoute $routes) {}

    public function index(Request $request, DeliverySchedulePlanner $planner)
    {
        $today = now(self::TIMEZONE)->toDateString();
        $data = $request->validate(['date' => ['nullable', 'date_format:Y-m-d']]);
        $date = $data['date'] ?? $today;
        $day = $planner->forDate($date);

        $runs = DeliveryRun::query()
            ->with([
                'courier:id,name,nombre',
                'orders' => fn ($query) => $query->with('seller:id,name,nombre')->orderBy('route_position')->orderBy('id'),
            ])
            ->whereDate('delivery_date', $date)
            ->orderBy('departure_time')
            ->orderBy('id')
            ->get();

        $deliverySettings = DeliverySetting::current();
        $departures = collect($day['runs'])->map(function (array $departure) use ($runs, $date) {
            $run = $departure['schedule_id']
                ? $runs->first(fn (DeliveryRun $item) => (int) $item->schedule_id === (int) $departure['schedule_id'])
                : $runs->first(fn (DeliveryRun $item) => (int) $item->schedule_exception_id === (int) $departure['schedule_exception_id']);
            if ($run) {
                // A daily run is a snapshot; later calendar edits must not change its dispatch details.
                $departure['name'] = $run->name;
                $departure['departure_time'] = substr((string) $run->departure_time, 0, 5);
                $departure['cutoff_time'] = substr((string) $run->cutoff_time, 0, 5);
                $departure['cutoff_days_before'] = (int) $run->cutoff_days_before;
                $departure['max_stops'] = $run->max_stops;
            }
            $cutoffAt = $this->cutoffAt($date, $departure['cutoff_time'], (int) $departure['cutoff_days_before']);

            return $departure + [
                'run_id' => $run?->id,
                'run_status' => $run?->status,
                'cutoff_at' => $cutoffAt->toIso8601String(),
                'can_create' => ! $run && now(self::TIMEZONE)->lessThanOrEqualTo($cutoffAt),
            ];
        })->values();

        $couriers = User::query()
            ->whereHas('rol', fn ($query) => $query->where('nombre', 'Repartidor'))
            ->orderBy('nombre')
            ->orderBy('name')
            ->get(['id', 'name', 'nombre'])
            ->map(fn (User $user) => [
                'id' => $user->id,
                'name' => $user->nombre ?: $user->name,
            ])
            ->values();

        $availableOrders = Order::query()
            ->with('seller:id,name,nombre')
            ->where('status', 'aprobado_delivery')
            ->whereNull('delivery_run_id')
            ->orderBy('created_at')
            ->orderBy('id')
            ->limit(200)
            ->get()
            ->map(fn (Order $order) => [
                'id' => $order->id,
                'client_name' => $order->client_name,
                'phone' => $order->phone,
                'district' => $order->district,
                'address' => $order->address,
                'details' => $order->order_details,
                'total' => (float) $order->total,
                'created_at' => $order->created_at?->toIso8601String(),
                'seller' => $order->seller?->nombre ?: $order->seller?->name,
                'location' => $this->location($order),
            ])
            ->values();

        $failedOrders = Order::query()
            ->with(['deliveryRun:id,name,delivery_date', 'repartidor:id,name,nombre'])
            ->where('status', 'no_entregado')
            ->orderByDesc('failed_at')
            ->limit(100)
            ->get()
            ->map(fn (Order $order) => [
                'id' => $order->id,
                'client_name' => $order->client_name,
                'phone' => $order->phone,
                'district' => $order->district,
                'address' => $order->address,
                'total' => (float) $order->total,
                'attempts' => $order->delivery_attempts,
                'failed_at' => $order->failed_at?->toIso8601String(),
                'reason' => Order::FAILURE_REASONS[$order->failure_reason] ?? $order->failure_reason,
                'note' => $order->failure_note,
                'run' => $order->deliveryRun ? $order->deliveryRun->name.' · '.$order->deliveryRun->delivery_date->format('d/m') : null,
                'courier' => $order->repartidor ? ($order->repartidor->nombre ?: $order->repartidor->name) : null,
            ])
            ->values();

        return Inertia::render('Delivery/Dispatch', [
            'failedOrders' => $failedOrders,
            'date' => $date,
            'today' => $today,
            'closure' => $day['closed'] ? $day['note'] : null,
            'isClosed' => $day['closed'],
            'departures' => $departures,
            'runs' => $runs->map(fn (DeliveryRun $run) => $this->presentRun($run))->values(),
            'trackingRuns' => $runs->where('status', DeliveryRun::IN_ROUTE)->map(fn (DeliveryRun $run) => $this->presentTrackingRun($run, $deliverySettings))->values(),
            'couriers' => $couriers,
            'availableOrders' => $availableOrders,
            'depot' => $deliverySettings->hasDepot() ? ['lat' => $deliverySettings->depot_lat, 'lng' => $deliverySettings->depot_lng] : null,
        ]);
    }

    /** Ubicaciones actuales y llegadas recientes para el tablero de despacho. */
    public function live(Request $request)
    {
        $data = $request->validate(['date' => ['nullable', 'date_format:Y-m-d']]);
        $date = $data['date'] ?? now(self::TIMEZONE)->toDateString();
        $runs = DeliveryRun::query()
            ->with([
                'courier:id,name,nombre',
                'orders:id,delivery_run_id,client_name,district,status,arrived_at,delivered_at,arrival_lat,arrival_lng,delivery_lat,delivery_lng,location_source,route_position,delivery_window_start,delivery_window_end',
            ])
            ->whereDate('delivery_date', $date)
            ->where('status', DeliveryRun::IN_ROUTE)
            ->orderBy('departure_time')
            ->get();

        $deliverySettings = DeliverySetting::current();
        return response()->json([
            'runs' => $runs->map(fn (DeliveryRun $run) => $this->presentTrackingRun($run, $deliverySettings))->values(),
            'checked_at' => now(self::TIMEZONE)->toIso8601String(),
        ]);
    }

    public function storeRun(Request $request, DeliverySchedulePlanner $planner)
    {
        $data = $request->validate([
            'date' => ['required', 'date_format:Y-m-d'],
            'source_type' => ['required', 'in:schedule,exception'],
            'source_id' => ['required', 'integer', 'min:1'],
        ]);

        $today = now(self::TIMEZONE)->toDateString();
        if ($data['date'] < $today) {
            throw ValidationException::withMessages(['date' => 'No se puede crear una salida para una fecha pasada.']);
        }

        $departure = collect($planner->forDate($data['date'])['runs'])->first(
            fn (array $item) => $item['source_type'] === $data['source_type'] && (int) $item['source_id'] === (int) $data['source_id']
        );
        if (! $departure) {
            throw ValidationException::withMessages(['source_id' => 'La salida ya no está disponible en el calendario. Actualiza el tablero.']);
        }

        $cutoffAt = $this->cutoffAt($data['date'], $departure['cutoff_time'], (int) $departure['cutoff_days_before']);
        if (now(self::TIMEZONE)->greaterThan($cutoffAt)) {
            throw ValidationException::withMessages(['date' => 'La hora límite de pedidos para esta salida ya pasó.']);
        }

        $identity = ['delivery_date' => $data['date']];
        if ($departure['schedule_id']) {
            $identity['schedule_id'] = $departure['schedule_id'];
        } else {
            $identity['schedule_exception_id'] = $departure['schedule_exception_id'];
        }

        $run = DeliveryRun::firstOrCreate($identity, [
            'schedule_id' => $departure['schedule_id'],
            'schedule_exception_id' => $departure['schedule_exception_id'],
            'name' => $departure['name'],
            'departure_time' => $departure['departure_time'],
            'cutoff_time' => $departure['cutoff_time'],
            'cutoff_days_before' => $departure['cutoff_days_before'],
            'max_stops' => $departure['max_stops'],
            'status' => DeliveryRun::PLANNED,
        ]);
        Audit::log('delivery.run_created', $run, $run->only([
            'delivery_date', 'name', 'departure_time', 'cutoff_time', 'max_stops', 'status',
        ]));

        return redirect()->route('delivery.dispatch', ['date' => $data['date']])->with('success', 'Salida agregada al despacho.');
    }

    public function assignCourier(Request $request, DeliveryRun $run)
    {
        $data = $request->validate(['repartidor_id' => ['present', 'nullable', 'integer', 'exists:users,id']]);
        $courierId = $data['repartidor_id'] ? (int) $data['repartidor_id'] : null;
        if ($courierId && ! User::whereKey($courierId)->whereHas('rol', fn ($query) => $query->where('nombre', 'Repartidor'))->exists()) {
            throw ValidationException::withMessages(['repartidor_id' => 'Elige un usuario con rol de repartidor.']);
        }

        $assignment = DB::transaction(function () use ($run, $courierId) {
            $lockedRun = DeliveryRun::whereKey($run->id)->lockForUpdate()->firstOrFail();
            if ($lockedRun->status !== DeliveryRun::PLANNED) {
                throw ValidationException::withMessages(['repartidor_id' => 'El repartidor solo puede cambiarse antes de iniciar la salida.']);
            }
            if ($lockedRun->delivery_date->format('Y-m-d') < now(self::TIMEZONE)->toDateString()) {
                throw ValidationException::withMessages(['repartidor_id' => 'No se puede asignar un repartidor a una salida pasada.']);
            }

            $previousCourierId = $lockedRun->repartidor_id;
            $lockedRun->update(['repartidor_id' => $courierId]);

            return ['run' => $lockedRun->fresh(), 'previous_id' => $previousCourierId];
        });
        $run = $assignment['run'];
        $previousCourierId = $assignment['previous_id'];
        Audit::log('delivery.run_courier_assigned', $run, [
            'previous_repartidor_id' => $previousCourierId,
            'repartidor_id' => $courierId,
        ]);

        if ($courierId && $courierId !== $previousCourierId) {
            \App\Support\PushEvents::runAssigned($run);
            $this->sendInternalMessage(
                (int) $request->user()->id,
                $courierId,
                "🚚 Se te asignó la salida {$run->name} del {$run->delivery_date->format('d/m/Y')}, con salida a las ".substr((string) $run->departure_time, 0, 5).'.'
            );
        }

        return back()->with('success', 'Repartidor asignado a la salida.');
    }

    public function assignOrder(Request $request, DeliveryRun $run, Order $order)
    {
        $data = $request->validate([
            'delivery_window_start' => ['nullable', 'date_format:H:i', 'required_with:delivery_window_end'],
            'delivery_window_end' => ['nullable', 'date_format:H:i', 'required_with:delivery_window_start'],
        ]);

        if ($run->status !== DeliveryRun::PLANNED) {
            throw ValidationException::withMessages(['run' => 'Solo se pueden agregar pedidos antes de iniciar la salida.']);
        }
        if ($order->status !== 'aprobado_delivery' || $order->delivery_run_id) {
            throw ValidationException::withMessages(['order' => 'Este pedido ya no está disponible para programar.']);
        }
        if (($data['delivery_window_start'] ?? null) && $data['delivery_window_end'] <= $data['delivery_window_start']) {
            throw ValidationException::withMessages(['delivery_window_end' => 'La hora final debe ser posterior a la inicial.']);
        }

        $cutoffAt = $this->cutoffAt(
            $run->delivery_date->format('Y-m-d'),
            substr((string) $run->cutoff_time, 0, 5),
            (int) $run->cutoff_days_before
        );
        if (now(self::TIMEZONE)->greaterThan($cutoffAt)) {
            throw ValidationException::withMessages(['run' => 'La hora límite para agregar pedidos a esta salida ya pasó.']);
        }

        DB::transaction(function () use ($run, $order, $data) {
            $lockedRun = DeliveryRun::whereKey($run->id)->lockForUpdate()->firstOrFail();
            $lockedOrder = Order::whereKey($order->id)->lockForUpdate()->firstOrFail();

            if ($lockedRun->status !== DeliveryRun::PLANNED || $lockedOrder->status !== 'aprobado_delivery' || $lockedOrder->delivery_run_id) {
                throw ValidationException::withMessages(['order' => 'La salida o el pedido cambió. Actualiza el tablero e inténtalo de nuevo.']);
            }
            $lockedCutoffAt = $this->cutoffAt(
                $lockedRun->delivery_date->format('Y-m-d'),
                substr((string) $lockedRun->cutoff_time, 0, 5),
                (int) $lockedRun->cutoff_days_before
            );
            if (now(self::TIMEZONE)->greaterThan($lockedCutoffAt)) {
                throw ValidationException::withMessages(['run' => 'La hora límite para agregar pedidos a esta salida ya pasó.']);
            }
            $count = $lockedRun->orders()->count();
            if ($lockedRun->max_stops && $count >= $lockedRun->max_stops) {
                throw ValidationException::withMessages(['order' => 'Esta salida ya alcanzó su máximo de pedidos.']);
            }

            $lockedOrder->update([
                'delivery_run_id' => $lockedRun->id,
                'delivery_window_start' => $data['delivery_window_start'] ?? null,
                'delivery_window_end' => $data['delivery_window_end'] ?? null,
                'route_position' => null,
            ]);
        });

        Audit::log('delivery.run_order_added', $order->fresh(), [
            'delivery_run_id' => $run->id,
            'delivery_window_start' => $data['delivery_window_start'] ?? null,
            'delivery_window_end' => $data['delivery_window_end'] ?? null,
        ]);
        if ($run->repartidor_id) {
            $this->sendInternalMessage(
                (int) $request->user()->id,
                (int) $run->repartidor_id,
                "📦 Se agregó el pedido #{$order->id} a la salida {$run->name} del {$run->delivery_date->format('d/m/Y')}."
            );
        }

        return back()->with('success', "Pedido #{$order->id} programado.");
    }

    public function removeOrder(Request $request, DeliveryRun $run, Order $order)
    {
        DB::transaction(function () use ($run, $order) {
            $lockedRun = DeliveryRun::whereKey($run->id)->lockForUpdate()->firstOrFail();
            $lockedOrder = Order::whereKey($order->id)->lockForUpdate()->firstOrFail();
            if ($lockedRun->status !== DeliveryRun::PLANNED || (int) $lockedOrder->delivery_run_id !== (int) $lockedRun->id) {
                throw ValidationException::withMessages(['order' => 'El pedido no se puede retirar de esta salida.']);
            }

            $lockedOrder->update([
                'delivery_run_id' => null,
                'delivery_window_start' => null,
                'delivery_window_end' => null,
                'route_position' => null,
            ]);
        });
        Audit::log('delivery.run_order_removed', $order->fresh(), ['delivery_run_id' => $run->id]);

        return back()->with('success', "Pedido #{$order->id} retirado de la salida.");
    }

    public function startRun(Request $request, DeliveryRun $run)
    {
        $user = $request->user();
        if ($user->rol?->nombre === 'Repartidor') {
            abort_unless((int) $run->repartidor_id === (int) $user->id, 403);
        } else {
            abort_unless($user->can('delivery.settle'), 403);
        }

        $loaded = $request->validate([
            'loaded_order_ids' => ['sometimes', 'array', 'min:1'],
            'loaded_order_ids.*' => ['integer'],
        ])['loaded_order_ids'] ?? null;

        $started = DB::transaction(function () use ($run, $loaded, $user) {
            $lockedRun = DeliveryRun::whereKey($run->id)->lockForUpdate()->firstOrFail();
            $today = now(self::TIMEZONE)->toDateString();
            if ($lockedRun->delivery_date->format('Y-m-d') !== $today) {
                throw ValidationException::withMessages(['run' => 'Solo se puede iniciar una salida programada para hoy.']);
            }
            if ($lockedRun->status !== DeliveryRun::PLANNED) {
                throw ValidationException::withMessages(['run' => 'Esta salida ya fue iniciada o cerrada.']);
            }
            if (! $lockedRun->repartidor_id) {
                throw ValidationException::withMessages(['repartidor_id' => 'Asigna un repartidor antes de iniciar la salida.']);
            }

            User::whereKey($lockedRun->repartidor_id)->lockForUpdate()->firstOrFail();
            $otherActiveRun = DeliveryRun::query()
                ->where('repartidor_id', $lockedRun->repartidor_id)
                ->whereDate('delivery_date', $today)
                ->where('status', DeliveryRun::IN_ROUTE)
                ->where('id', '<>', $lockedRun->id)
                ->exists();
            if ($otherActiveRun) {
                throw ValidationException::withMessages(['repartidor_id' => 'El repartidor ya tiene otra salida en curso. Termínala antes de iniciar esta.']);
            }

            $departureAt = Carbon::parse($today.' '.substr((string) $lockedRun->departure_time, 0, 5), self::TIMEZONE);
            if (now(self::TIMEZONE)->lessThan($departureAt)) {
                throw ValidationException::withMessages(['run' => 'La hora programada de salida todavía no llega.']);
            }

            $orders = $lockedRun->orders()->lockForUpdate()->get();
            // Carga: lo que no subió al vehículo vuelve a pedidos por programar.
            if ($loaded !== null) {
                $loadedIds = array_map('intval', $loaded);
                $left = $orders->reject(fn (Order $order) => in_array($order->id, $loadedIds, true));
                $orders = $orders->filter(fn (Order $order) => in_array($order->id, $loadedIds, true))->values();
                if ($orders->isEmpty()) {
                    throw ValidationException::withMessages(['run' => 'Marca al menos un pedido cargado para iniciar la salida.']);
                }
                foreach ($left as $order) {
                    $order->update(['delivery_run_id' => null, 'delivery_window_start' => null, 'delivery_window_end' => null, 'route_position' => null]);
                }
            }
            if ($orders->isEmpty()) {
                throw ValidationException::withMessages(['run' => 'Agrega al menos un pedido antes de iniciar la salida.']);
            }
            if ($lockedRun->max_stops && $orders->count() > $lockedRun->max_stops) {
                throw ValidationException::withMessages(['run' => 'La salida excede su máximo de pedidos.']);
            }
            if ($orders->contains(fn (Order $order) => $order->status !== 'aprobado_delivery')) {
                throw ValidationException::withMessages(['run' => 'Hay pedidos que dejaron de estar aprobados. Revísalos antes de iniciar.']);
            }

            $lockedRun->update([
                'status' => DeliveryRun::IN_ROUTE,
                'started_at' => now(),
            ]);
            foreach ($orders as $order) {
                $order->update([
                    'repartidor_id' => $lockedRun->repartidor_id,
                    'status' => 'en_ruta',
                    'route_position' => null,
                    'loaded_at' => now(),
                    'loaded_by' => $user->id,
                ]);
            }

            return $lockedRun->fresh(['orders']);
        });

        app(DeliveryRoute::class)->optimize((int) $started->repartidor_id);
        Audit::log('delivery.run_started', $started, [
            'repartidor_id' => $started->repartidor_id,
            'orders' => $started->orders->pluck('id')->values()->all(),
        ]);
        $this->sendInternalMessage(
            (int) $user->id,
            (int) $started->repartidor_id,
            "🛵 La salida {$started->name} del {$started->delivery_date->format('d/m/Y')} inició su recorrido."
        );

        return redirect()->route('delivery.index')->with('success', 'Salida iniciada. Los pedidos ya aparecen en la ruta del repartidor.');
    }

    /** Un pedido «No entregado» vuelve a la lista de pedidos por programar. */
    public function rescheduleOrder(Request $request, Order $order)
    {
        $data = $request->validate(['note' => ['nullable', 'string', 'max:255']]);

        $previousRun = DB::transaction(function () use ($order) {
            $locked = Order::whereKey($order->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== 'no_entregado') {
                throw ValidationException::withMessages(['order' => 'Solo se reprograman pedidos «No entregado».']);
            }
            $previous = $locked->delivery_run_id;
            $locked->update([
                'status' => 'aprobado_delivery',
                'delivery_run_id' => null,
                'repartidor_id' => null,
                'delivery_window_start' => null,
                'delivery_window_end' => null,
                'route_position' => null,
                'arrived_at' => null,
                'arrival_lat' => null,
                'arrival_lng' => null,
                'arrival_accuracy' => null,
                'loaded_at' => null,
                'loaded_by' => null,
                // En el nuevo intento el cliente vuelve a recibir «en camino», «llegó» y, si pasa, «no entregado».
                'notified' => array_diff_key((array) ($locked->notified ?? []), array_flip(['order_on_route', 'order_arrived', 'order_failed'])),
            ]);

            return $previous;
        });

        Audit::log('delivery.order_rescheduled', $order->fresh(), [
            'previous_run_id' => $previousRun,
            'failure_reason' => $order->failure_reason,
            'note' => $data['note'] ?? null,
        ]);

        return back()->with('success', "Pedido #{$order->id} listo para programar en otra salida.");
    }

    /** Un pedido «No entregado» que ya no se va a entregar (devuelto a base). */
    public function cancelFailedOrder(Request $request, Order $order)
    {
        $data = $request->validate(['note' => ['required', 'string', 'max:255']]);

        DB::transaction(function () use ($order) {
            $locked = Order::whereKey($order->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== 'no_entregado') {
                throw ValidationException::withMessages(['order' => 'Solo se cancelan aquí pedidos «No entregado».']);
            }
            $locked->update(['status' => 'cancelado', 'route_position' => null]);
        });

        Audit::log('delivery.order_cancelled_after_failure', $order->fresh(), [
            'failure_reason' => $order->failure_reason,
            'note' => $data['note'],
        ]);

        return back()->with('success', "Pedido #{$order->id} cancelado.");
    }

    private function presentRun(DeliveryRun $run): array
    {
        $orders = $run->orders->sortBy([
            ['route_position', 'asc'],
            ['id', 'asc'],
        ])->values();
        $courierBusy = $this->hasAnotherActiveRun($run);

        return [
            'id' => $run->id,
            'date' => $run->delivery_date->format('Y-m-d'),
            'name' => $run->name,
            'departure_time' => substr((string) $run->departure_time, 0, 5),
            'cutoff_time' => substr((string) $run->cutoff_time, 0, 5),
            'cutoff_days_before' => $run->cutoff_days_before,
            'max_stops' => $run->max_stops,
            'status' => $run->status,
            'repartidor_id' => $run->repartidor_id,
            'courier' => $run->courier ? ($run->courier->nombre ?: $run->courier->name) : null,
            'started_at' => $run->started_at?->toIso8601String(),
            'completed_at' => $run->completed_at?->toIso8601String(),
            'order_count' => $orders->count(),
            'courier_busy' => $courierBusy,
            'accepts_orders' => $run->status === DeliveryRun::PLANNED
                && now(self::TIMEZONE)->lessThanOrEqualTo($this->cutoffAt(
                    $run->delivery_date->format('Y-m-d'),
                    substr((string) $run->cutoff_time, 0, 5),
                    (int) $run->cutoff_days_before
                )),
            'can_start' => ! $courierBusy && $this->canStart($run, $orders->count()),
            'orders' => $orders->map(fn (Order $order) => [
                'id' => $order->id,
                'client_name' => $order->client_name,
                'phone' => $order->phone,
                'district' => $order->district,
                'address' => $order->address,
                'details' => $order->order_details,
                'total' => (float) $order->total,
                'status' => $order->status,
                'arrived_at' => $order->arrived_at?->toIso8601String(),
                'failure_reason' => $order->failure_reason ? (Order::FAILURE_REASONS[$order->failure_reason] ?? $order->failure_reason) : null,
                'window_start' => $order->delivery_window_start ? substr((string) $order->delivery_window_start, 0, 5) : null,
                'window_end' => $order->delivery_window_end ? substr((string) $order->delivery_window_end, 0, 5) : null,
                'seller' => $order->seller?->nombre ?: $order->seller?->name,
                'location' => $this->location($order),
            ])->values(),
        ];
    }

    private function presentTrackingRun(DeliveryRun $run, DeliverySetting $settings): array
    {
        $orders = $run->orders->sortBy([['route_position', 'asc'], ['id', 'asc']])->values();
        $estimates = $this->routes->estimateRun($run, $orders, $settings);
        $last = $run->last_location_at;
        $hasLocation = $run->last_lat !== null && $run->last_lng !== null;

        return [
            'id' => $run->id,
            'name' => $run->name,
            'courier' => $run->courier ? ($run->courier->nombre ?: $run->courier->name) : null,
            'last_lat' => $hasLocation ? (float) $run->last_lat : null,
            'last_lng' => $hasLocation ? (float) $run->last_lng : null,
            'last_accuracy' => $run->last_accuracy !== null ? (float) $run->last_accuracy : null,
            'last_location_at' => $last?->toIso8601String(),
            'stale' => ! $last || $last->lessThan(now()->subMinutes(2)),
            'maps_url' => $hasLocation
                ? 'https://www.google.com/maps/search/?api=1&query='.rawurlencode($run->last_lat.','.$run->last_lng)
                : null,
            'orders' => $orders->map(fn (Order $order) => [
                'id' => $order->id,
                'client_name' => $order->client_name,
                'district' => $order->district,
                'status' => $order->status,
                'arrived_at' => $order->arrived_at?->toIso8601String(),
                'delivered_at' => $order->delivered_at?->toIso8601String(),
                'estimated_at' => $estimates[$order->id]['estimated_at'] ?? null,
                'window_start' => $estimates[$order->id]['window_start'] ?? null,
                'window_end' => $estimates[$order->id]['window_end'] ?? null,
                'window_risk' => $estimates[$order->id]['window_risk'] ?? false,
                'eta_overdue' => $estimates[$order->id]['overdue'] ?? false,
                'location_approximate' => $estimates[$order->id]['location_approximate'] ?? false,
                'location' => \App\Http\Controllers\OrderLocationController::present($order),
            ])->values(),
        ];
    }

    /** Ubicación de la entrega; si aún no tiene, se busca (WhatsApp, enlace o distrito) y se guarda. */
    private function location(Order $order): ?array
    {
        if ($order->delivery_lat === null) {
            $this->routes->locate($order);
        }

        return \App\Http\Controllers\OrderLocationController::present($order);
    }

    private function canStart(DeliveryRun $run, int $orderCount): bool
    {
        if ($run->status !== DeliveryRun::PLANNED || ! $run->repartidor_id || ! $orderCount) {
            return false;
        }

        $today = now(self::TIMEZONE);
        if ($run->delivery_date->format('Y-m-d') !== $today->toDateString()) {
            return false;
        }

        $departureAt = Carbon::parse($today->toDateString().' '.substr((string) $run->departure_time, 0, 5), self::TIMEZONE);

        return $today->greaterThanOrEqualTo($departureAt);
    }

    private function hasAnotherActiveRun(DeliveryRun $run): bool
    {
        if (! $run->repartidor_id || $run->status !== DeliveryRun::PLANNED) {
            return false;
        }

        return DeliveryRun::query()
            ->where('repartidor_id', $run->repartidor_id)
            ->whereDate('delivery_date', $run->delivery_date->format('Y-m-d'))
            ->where('status', DeliveryRun::IN_ROUTE)
            ->where('id', '<>', $run->id)
            ->exists();
    }

    private function cutoffAt(string $date, string $time, int $daysBefore): Carbon
    {
        return Carbon::parse($date, self::TIMEZONE)
            ->subDays($daysBefore)
            ->setTimeFromTimeString(substr($time, 0, 5));
    }

    private function sendInternalMessage(int $senderId, int $recipientId, string $body): void
    {
        if ($senderId === $recipientId) {
            return;
        }

        $conversation = InternalConversation::query()
            ->where('is_group', false)
            ->whereHas('users', fn ($query) => $query->where('user_id', $senderId))
            ->whereHas('users', fn ($query) => $query->where('user_id', $recipientId))
            ->first();

        if (! $conversation) {
            $conversation = InternalConversation::create(['is_group' => false]);
            $conversation->users()->sync([$senderId, $recipientId]);
        }

        InternalMessage::create([
            'internal_conversation_id' => $conversation->id,
            'sender_id' => $senderId,
            'body' => $body,
        ]);
    }
}
