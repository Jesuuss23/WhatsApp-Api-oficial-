<?php

namespace App\Http\Controllers\Orders;

use App\Http\Controllers\Catalog\CatalogSourceController;
use App\Http\Controllers\Controller;
use App\Models\OrderSyncDelivery;
use App\Models\OrderSyncSetting;
use App\Models\StockReservation;
use App\Services\Orders\OrderFulfillment;
use App\Services\Orders\OrderSync;
use App\Support\Audit;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

/** Configuración → Sistema de pedidos: webhook de ida, aviso de vuelta y reserva de stock. */
class OrderSyncController extends Controller
{
    public function edit(Request $request)
    {
        $settings = OrderSyncSetting::current();
        $fmt = fn ($date) => $date?->timezone('America/Lima')->format('d/m/Y H:i');
        $filter = in_array($request->query('status'), ['pending', 'sent', 'failed'], true) ? $request->query('status') : null;

        $deliveries = OrderSyncDelivery::with('order:id,client_name,external_ref')
            ->when($filter, fn ($q, $s) => $q->where('status', $s))
            ->latest()
            ->latest('id')
            ->paginate(20)
            ->withQueryString()
            ->through(fn (OrderSyncDelivery $d) => [
                'id' => $d->id,
                'order_id' => $d->order_id,
                'client' => $d->order?->client_name,
                'external_ref' => $d->order?->external_ref,
                'event' => $d->event,
                'status' => $d->status,
                'attempts' => $d->attempts,
                'last_status' => $d->last_status,
                'last_error' => $d->last_error,
                'response' => $d->response_excerpt,
                'duration_ms' => $d->duration_ms,
                'next_attempt_at' => $fmt($d->next_attempt_at),
                'sent_at' => $fmt($d->sent_at),
                'created_at' => $fmt($d->created_at),
            ]);

        $since = now()->subDay();

        return Inertia::render('Settings/OrderSync', [
            'settings' => [
                'is_active' => $settings->is_active,
                'url' => $settings->url,
                'auth_type' => $settings->auth_type,
                'auth_header' => $settings->auth_header,
                'has_auth_secret' => filled($settings->auth_secret),
                'events' => $settings->enabledEvents(),
                'reserve_minutes' => $settings->reserve_minutes,
                'last_success_at' => $fmt($settings->last_success_at),
                'last_failure_at' => $fmt($settings->last_failure_at),
                'last_error' => $settings->last_error,
                'consecutive_failures' => $settings->consecutive_failures,
            ],
            'eventOptions' => collect(OrderSyncSetting::EVENTS)->map(fn ($label, $value) => compact('value', 'label'))->values(),
            'fulfillmentStatuses' => OrderFulfillment::STATUSES,
            'inboundUrl' => route('webhooks.orders'),
            'stats' => [
                'sent' => OrderSyncDelivery::where('status', 'sent')->where('sent_at', '>=', $since)->count(),
                'pending' => OrderSyncDelivery::where('status', 'pending')->count(),
                'failed' => OrderSyncDelivery::where('status', 'failed')->where('updated_at', '>=', now()->subDays(7))->count(),
                'avg_ms' => (int) OrderSyncDelivery::where('status', 'sent')->where('sent_at', '>=', $since)->avg('duration_ms'),
                'reserved' => StockReservation::active()->distinct('order_id')->count('order_id'),
            ],
            'deliveries' => $deliveries,
            'filter' => $filter,
            'maxAttempts' => OrderSync::maxAttempts(),
        ]);
    }

    public function update(Request $request)
    {
        $settings = OrderSyncSetting::current();
        $data = $request->validate([
            'is_active' => ['required', 'boolean'],
            'url' => ['nullable', 'required_if:is_active,true', 'string', 'max:2048'],
            'auth_type' => ['required', Rule::in(['none', 'bearer', 'header'])],
            'auth_header' => ['nullable', 'required_if:auth_type,header', 'string', 'max:100', 'regex:/^[A-Za-z0-9-]+$/'],
            'auth_secret' => ['nullable', 'string', 'max:2000'],
            'events' => ['array'],
            'events.*' => [Rule::in(array_keys(OrderSyncSetting::EVENTS))],
            'reserve_minutes' => ['required', 'integer', 'min:0', 'max:1440'],
        ], [
            'url.required_if' => 'Indica la URL que recibe los pedidos.',
            'auth_header.regex' => 'El nombre de la cabecera solo admite letras, números y guiones.',
        ]);

        if (filled($data['url'] ?? null)) {
            CatalogSourceController::checkUrl($data['url'], 'url');
        }
        if ($data['is_active'] && empty($data['events'])) {
            throw ValidationException::withMessages(['events' => 'Elige al menos un evento para enviar.']);
        }

        if ($data['auth_type'] === 'none') {
            $data['auth_header'] = null;
            $data['auth_secret'] = null;
        } elseif (blank($data['auth_secret'] ?? null)) {
            unset($data['auth_secret']);
            if (! $settings->auth_secret) {
                throw ValidationException::withMessages(['auth_secret' => 'Falta el token o la clave.']);
            }
        }
        $data['events'] = array_values($data['events'] ?? []);

        $settings->update($data);
        Audit::log('order_sync.updated', $settings, ['is_active' => $settings->is_active, 'events' => $settings->events]);

        return back()->with('success', 'Conexión con tu sistema de pedidos guardada.');
    }

    public function test(OrderSync $sync)
    {
        $settings = OrderSyncSetting::current();
        if (blank($settings->url)) {
            return response()->json(['ok' => false, 'message' => 'Primero guarda la URL.'], 422);
        }

        $result = $sync->test($settings);

        return response()->json([
            'ok' => $result['ok'],
            'message' => $result['ok'] ? "Respondió {$result['status']} en {$result['ms']} ms." : $result['error'],
            'response' => $result['body'],
        ], $result['ok'] ? 200 : 422);
    }

    public function retry(OrderSyncDelivery $delivery, OrderSync $sync)
    {
        abort_if($delivery->status === 'sent', 422, 'Este envío ya llegó.');
        $sync->retry($delivery);
        Audit::log('order_sync.retried', $delivery, ['order_id' => $delivery->order_id]);

        return back()->with('success', 'Reenvío en curso.');
    }

    /** Reintenta todos los que fallaron. */
    public function retryFailed(OrderSync $sync)
    {
        $failed = OrderSyncDelivery::where('status', 'failed')->limit(200)->get();
        $failed->each(fn ($d) => $sync->retry($d));
        Audit::log('order_sync.retried_all', null, ['count' => $failed->count()]);

        return back()->with('success', "Reenviando {$failed->count()} pedidos.");
    }

    public function rotateSecret()
    {
        $settings = OrderSyncSetting::current();
        $settings->forceFill(['signing_secret' => Str::random(40)])->save();
        Audit::log('order_sync.secret_rotated', $settings);

        return back()->with('success', 'Se generó un secreto nuevo. Actualízalo en tu otro sistema.');
    }

    public function revealSecret()
    {
        $settings = OrderSyncSetting::current();
        Audit::log('order_sync.secret_revealed', $settings);

        return response()->json(['secret' => $settings->signing_secret]);
    }
}
