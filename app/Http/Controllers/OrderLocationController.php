<?php

namespace App\Http\Controllers;

use App\Models\DeliverySetting;
use App\Models\Order;
use App\Services\Delivery\DeliveryRoute;
use Illuminate\Http\Request;

/**
 * Pin de la entrega en el mapa (OpenStreetMap): dónde proponerlo y guardarlo
 * como «pin confirmado».
 */
class OrderLocationController extends Controller
{
    public function __construct(private DeliveryRoute $routes) {}

    /** Punto de partida del mapa al registrar o corregir un pedido. */
    public function suggest(Request $request)
    {
        $this->authorizeLocation($request);
        $data = $request->validate([
            'conversation_id' => ['nullable', 'integer'],
            'address' => ['nullable', 'string', 'max:500'],
            'district' => ['nullable', 'string', 'max:120'],
        ]);

        $found = $this->routes->suggest($data['conversation_id'] ?? null, (string) ($data['address'] ?? ''), (string) ($data['district'] ?? ''));
        if ($found) {
            return response()->json(['lat' => $found[0], 'lng' => $found[1], 'source' => $found[2], 'label' => Order::LOCATION_SOURCES[$found[2]] ?? $found[2]]);
        }

        // Sin pistas: la base de reparto o el centro de Lima.
        $settings = DeliverySetting::current();

        return response()->json($settings->hasDepot()
            ? ['lat' => $settings->depot_lat, 'lng' => $settings->depot_lng, 'source' => null, 'label' => 'Base de reparto']
            : ['lat' => -12.0464, 'lng' => -77.0428, 'source' => null, 'label' => 'Lima']);
    }

    /** Guarda el pin que confirmó el asesor o despacho. */
    public function update(Request $request, Order $order)
    {
        $this->authorizeLocation($request);
        abort_if(in_array($order->status, ['entregado', 'cancelado', 'rechazado'], true), 422, 'Este pedido ya está cerrado.');

        $data = $request->validate([
            'lat' => ['required', 'numeric', 'between:-90,90'],
            'lng' => ['required', 'numeric', 'between:-180,180'],
        ]);
        if (! DeliveryRoute::valid((float) $data['lat'], (float) $data['lng'])) {
            return response()->json(['message' => 'El pin está fuera del Perú. Muévelo a la dirección de entrega.'], 422);
        }

        $order->forceFill([
            'delivery_lat' => round((float) $data['lat'], 7),
            'delivery_lng' => round((float) $data['lng'], 7),
            'location_source' => 'pin',
        ])->save();

        return response()->json(['location' => self::present($order)]);
    }

    public static function present(Order $order): ?array
    {
        if ($order->delivery_lat === null || $order->delivery_lng === null) {
            return null;
        }

        return [
            'lat' => (float) $order->delivery_lat,
            'lng' => (float) $order->delivery_lng,
            'source' => $order->location_source,
            'label' => Order::LOCATION_SOURCES[$order->location_source] ?? $order->location_source,
            'approximate' => ! in_array($order->location_source, Order::PRECISE_SOURCES, true),
        ];
    }

    private function authorizeLocation(Request $request): void
    {
        $user = $request->user();
        abort_unless($user && ($user->can('orders') || $user->can('delivery.settle')), 403);
    }
}
