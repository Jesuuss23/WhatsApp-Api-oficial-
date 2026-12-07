<?php

namespace App\Services\Delivery;

use App\Models\DeliverySetting;
use App\Models\DeliveryRun;
use App\Models\Message;
use App\Models\Order;
use App\Services\Ai\AiToolbox;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Ubica cada entrega y sugiere el orden de la ruta del repartidor.
 *
 * Ubicación, de la más precisa a la menos:
 *  1. «whatsapp»: la ubicación que el cliente compartió en el chat.
 *  2. «enlace»: coordenadas dentro de la dirección (enlace de Google Maps o «-12.1, -77.0»).
 *  3. «distrito»: el centro aproximado del distrito (Lima Metropolitana y Callao).
 * Sin ninguna, la entrega va al final de la ruta.
 *
 * Orden: vecino más cercano desde el punto de partida y luego mejora 2-opt, con
 * distancia en línea recta. Es una sugerencia: el repartidor puede mover paradas.
 */
class DeliveryRoute
{
    private const TIMEZONE = 'America/Lima';

    public const ACTIVE = ['aprobado_delivery', 'en_ruta'];

    /** Paradas por enlace de Google Maps (destino + 9 puntos intermedios). */
    public const MAPS_CHUNK = 10;

    /** Centro aproximado de cada distrito [lat, lng]. */
    public const DISTRICTS = [
        'lima' => [-12.0464, -77.0428], 'cercado de lima' => [-12.0464, -77.0428], 'cercado' => [-12.0464, -77.0428],
        'ate' => [-12.0256, -76.9180], 'ate vitarte' => [-12.0256, -76.9180], 'vitarte' => [-12.0256, -76.9180],
        'barranco' => [-12.1490, -77.0213],
        'brena' => [-12.0597, -77.0505],
        'carabayllo' => [-11.8900, -77.0300],
        'chaclacayo' => [-11.9750, -76.7720],
        'chorrillos' => [-12.1690, -77.0150],
        'cieneguilla' => [-12.1100, -76.8150],
        'comas' => [-11.9330, -77.0590],
        'el agustino' => [-12.0420, -76.9970], 'agustino' => [-12.0420, -76.9970],
        'independencia' => [-11.9920, -77.0540],
        'jesus maria' => [-12.0770, -77.0480],
        'la molina' => [-12.0860, -76.9350],
        'la victoria' => [-12.0650, -77.0300],
        'lince' => [-12.0850, -77.0350],
        'los olivos' => [-11.9700, -77.0730],
        'lurigancho' => [-11.9350, -76.6970], 'chosica' => [-11.9350, -76.6970], 'lurigancho chosica' => [-11.9350, -76.6970],
        'lurin' => [-12.2740, -76.8700],
        'magdalena del mar' => [-12.0910, -77.0700], 'magdalena' => [-12.0910, -77.0700],
        'miraflores' => [-12.1210, -77.0300],
        'pachacamac' => [-12.2300, -76.8600],
        'pucusana' => [-12.4810, -76.7980],
        'pueblo libre' => [-12.0740, -77.0630],
        'puente piedra' => [-11.8650, -77.0750],
        'punta hermosa' => [-12.3350, -76.8250],
        'punta negra' => [-12.3650, -76.7950],
        'rimac' => [-12.0290, -77.0300],
        'san bartolo' => [-12.3880, -76.7800],
        'san borja' => [-12.1080, -76.9990],
        'san isidro' => [-12.0970, -77.0360],
        'san juan de lurigancho' => [-11.9800, -77.0000], 'sjl' => [-11.9800, -77.0000],
        'san juan de miraflores' => [-12.1560, -76.9700], 'sjm' => [-12.1560, -76.9700],
        'san luis' => [-12.0760, -76.9950],
        'san martin de porres' => [-12.0000, -77.0600], 'smp' => [-12.0000, -77.0600],
        'san miguel' => [-12.0770, -77.0900],
        'santa anita' => [-12.0450, -76.9700],
        'santa maria del mar' => [-12.4040, -76.7750],
        'santa rosa' => [-11.8000, -77.1700],
        'santiago de surco' => [-12.1450, -76.9900], 'surco' => [-12.1450, -76.9900],
        'surquillo' => [-12.1130, -77.0200],
        'villa el salvador' => [-12.2130, -76.9370], 'ves' => [-12.2130, -76.9370],
        'villa maria del triunfo' => [-12.1600, -76.9300], 'vmt' => [-12.1600, -76.9300],
        'callao' => [-12.0560, -77.1180],
        'bellavista' => [-12.0620, -77.1050],
        'carmen de la legua' => [-12.0430, -77.0930], 'carmen de la legua reynoso' => [-12.0430, -77.0930],
        'la perla' => [-12.0680, -77.1150],
        'la punta' => [-12.0720, -77.1630],
        'ventanilla' => [-11.8750, -77.1300],
        'mi peru' => [-11.8550, -77.1250],
    ];

    /** Busca y guarda la ubicación de la entrega si aún no la tiene. */
    public function locate(Order $order, bool $save = true): ?array
    {
        if ($order->delivery_lat !== null && $order->delivery_lng !== null) {
            return [$order->delivery_lat, $order->delivery_lng, $order->location_source];
        }

        $found = $this->fromWhatsApp($order) ?? self::fromText((string) $order->address) ?? self::fromDistrict((string) $order->district);
        if ($found && $save) {
            Order::withoutEvents(fn () => $order->forceFill([
                'delivery_lat' => $found[0], 'delivery_lng' => $found[1], 'location_source' => $found[2],
            ])->saveQuietly());
        }

        return $found;
    }

    /**
     * Dónde poner el pin al registrar un pedido: ubicación enviada por WhatsApp,
     * enlace o coordenadas en la dirección, o el centro del distrito.
     */
    public function suggest(?int $conversationId, string $address, string $district): ?array
    {
        $probe = new Order(['conversation_id' => $conversationId]);

        return $this->fromWhatsApp($probe) ?? self::fromText($address) ?? self::fromDistrict($district);
    }

    private function fromWhatsApp(Order $order): ?array
    {
        if (! $order->conversation_id) {
            return null;
        }

        $message = Message::with('location')
            ->where('conversation_id', $order->conversation_id)
            ->where('direccion', 'incoming')
            ->where('created_at', '>=', ($order->created_at ?? now())->copy()->subDays(7))
            ->whereHas('location')
            ->latest('id')
            ->first();

        if (! $message?->location) {
            return null;
        }

        $lat = (float) $message->location->latitud;
        $lng = (float) $message->location->longitud;

        return self::valid($lat, $lng) ? [$lat, $lng, 'whatsapp'] : null;
    }

    /** Coordenadas escritas en un texto o un enlace de Google Maps. */
    public static function fromText(string $text): ?array
    {
        $patterns = [
            '/@(-?\d{1,2}\.\d+),\s*(-?\d{1,3}\.\d+)/',
            '/[?&](?:q|query|ll|destination|center)=(-?\d{1,2}\.\d+)(?:,|%2C)\s*(-?\d{1,3}\.\d+)/i',
            '/!3d(-?\d{1,2}\.\d+)!4d(-?\d{1,3}\.\d+)/',
            '/(?<![\d.])(-\d{1,2}\.\d{3,})\s*,\s*(-\d{2,3}\.\d{3,})(?![\d.])/',
        ];
        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $text, $m)) {
                $lat = (float) $m[1];
                $lng = (float) $m[2];
                if (self::valid($lat, $lng)) {
                    return [$lat, $lng, 'enlace'];
                }
            }
        }

        return null;
    }

    public static function fromDistrict(string $district): ?array
    {
        $key = trim(preg_replace('/\s+/', ' ', AiToolbox::normalize($district)));
        $key = preg_replace('/^(distrito de|dist\.?)\s+/', '', $key);
        $coords = self::DISTRICTS[$key] ?? null;

        return $coords ? [$coords[0], $coords[1], 'distrito'] : null;
    }

    /** Dentro del Perú (aprox.): evita coordenadas invertidas o basura. */
    public static function valid(float $lat, float $lng): bool
    {
        return $lat < 0.5 && $lat > -18.5 && $lng < -68 && $lng > -81.5;
    }

    public static function distanceKm(array $a, array $b): float
    {
        $rad = M_PI / 180;
        $dLat = ($b[0] - $a[0]) * $rad;
        $dLng = ($b[1] - $a[1]) * $rad;
        $h = sin($dLat / 2) ** 2 + cos($a[0] * $rad) * cos($b[0] * $rad) * sin($dLng / 2) ** 2;

        return 6371 * 2 * asin(min(1, sqrt($h)));
    }

    /**
     * Ordena los pedidos activos del repartidor y guarda la posición de cada uno.
     *
     * @return Collection<int, Order> en el orden sugerido
     */
    public function optimize(int $repartidorId): Collection
    {
        $orders = Order::with('paymentMethod')
            ->where('repartidor_id', $repartidorId)
            ->whereIn('status', self::ACTIVE)
            ->where(fn ($query) => $query->whereNull('delivery_run_id')
                ->orWhereHas('deliveryRun', fn ($run) => $run->where('status', DeliveryRun::IN_ROUTE)))
            ->orderBy('id')
            ->get();
        $sorted = $this->sort($orders);

        Order::withoutEvents(function () use ($sorted) {
            foreach ($sorted->values() as $i => $order) {
                if ($order->route_position !== $i + 1) {
                    $order->forceFill(['route_position' => $i + 1])->saveQuietly();
                }
            }
        });

        return $sorted->values();
    }

    /** Orden sugerido (sin guardar). */
    public function sort(Collection $orders): Collection
    {
        $depot = DeliverySetting::current();
        $points = [];
        $unknown = [];
        foreach ($orders as $order) {
            $loc = $this->locate($order);
            $loc ? $points[$order->id] = [$loc[0], $loc[1]] : $unknown[] = $order;
        }

        $start = $depot->hasDepot() ? [$depot->depot_lat, $depot->depot_lng] : null;
        $route = self::twoOpt(self::nearestNeighbor($points, $start), $points, $start);
        // Con clave de Google, el orden se calcula por calles y tráfico.
        $route = app(GoogleRoutes::class)->order($depot, $points, $route) ?? $route;
        $byId = $orders->keyBy('id');

        return collect($route)->map(fn ($id) => $byId[$id])->concat($unknown)->values();
    }

    /**
     * @param  array<int, array{0: float, 1: float}>  $points
     * @return list<int>
     */
    public static function nearestNeighbor(array $points, ?array $start): array
    {
        if (! $points) {
            return [];
        }
        $left = $points;
        $route = [];
        // Sin punto de partida se empieza por la parada más alejada del centro del grupo,
        // así la ruta recorre de un extremo al otro.
        if (! $start) {
            $center = [array_sum(array_column($left, 0)) / count($left), array_sum(array_column($left, 1)) / count($left)];
            $first = collect($left)->sortByDesc(fn ($p) => self::distanceKm($center, $p))->keys()->first();
            $route[] = $first;
            $current = $left[$first];
            unset($left[$first]);
        } else {
            $current = $start;
        }

        while ($left) {
            $next = null;
            $best = INF;
            foreach ($left as $id => $p) {
                $d = self::distanceKm($current, $p);
                if ($d < $best - 1e-9) {
                    $best = $d;
                    $next = $id;
                }
            }
            $route[] = $next;
            $current = $left[$next];
            unset($left[$next]);
        }

        return $route;
    }

    /** Mejora 2-opt (ruta abierta: no vuelve al punto de partida). */
    public static function twoOpt(array $route, array $points, ?array $start): array
    {
        $n = count($route);
        if ($n < 3) {
            return $route;
        }
        $at = fn ($i) => $i < 0 ? $start : $points[$route[$i]];
        $improved = true;
        $guard = 0;
        while ($improved && $guard++ < 50) {
            $improved = false;
            for ($i = $start ? 0 : 1; $i < $n - 1; $i++) {
                for ($k = $i + 1; $k < $n; $k++) {
                    $a = $at($i - 1);
                    if ($a === null) {
                        continue;
                    }
                    $b = $points[$route[$i]];
                    $c = $points[$route[$k]];
                    $d = $k + 1 < $n ? $points[$route[$k + 1]] : null;
                    $before = self::distanceKm($a, $b) + ($d ? self::distanceKm($c, $d) : 0);
                    $after = self::distanceKm($a, $c) + ($d ? self::distanceKm($b, $d) : 0);
                    if ($after < $before - 1e-6) {
                        $route = array_merge(array_slice($route, 0, $i), array_reverse(array_slice($route, $i, $k - $i + 1)), array_slice($route, $k + 1));
                        $improved = true;
                    }
                }
            }
        }

        return $route;
    }

    /**
     * ETA orientativa por parada. Usa distancia geográfica con margen por calles;
     * no consulta el tráfico ni reemplaza la navegación del repartidor.
     *
     * @return array<int, array{estimated_at: string, window_start: ?string, window_end: ?string, window_risk: bool, overdue: bool, location_approximate: bool}|null>
     */
    public function estimateRun(DeliveryRun $run, Collection $orders, DeliverySetting $settings): array
    {
        $ordered = $orders->sortBy([['route_position', 'asc'], ['id', 'asc']])->values();
        $estimates = $ordered->mapWithKeys(fn (Order $order) => [$order->id => null])->all();
        $remaining = $ordered->filter(fn (Order $order) => ! $order->arrived_at && $order->status !== 'entregado')->values();

        if ($remaining->isEmpty()) {
            return $estimates;
        }

        $origin = null;
        $cursor = null;
        if ($run->last_lat !== null && $run->last_lng !== null && $run->last_location_at) {
            $origin = [(float) $run->last_lat, (float) $run->last_lng];
            $cursor = $run->last_location_at->copy();
        } else {
            $lastArrived = $ordered->filter(fn (Order $order) => $order->arrived_at)
                ->sortByDesc(fn (Order $order) => $order->arrived_at)
                ->first();
            if ($lastArrived) {
                if ($lastArrived->arrival_lat !== null && $lastArrived->arrival_lng !== null) {
                    $origin = [(float) $lastArrived->arrival_lat, (float) $lastArrived->arrival_lng];
                } elseif ($lastArrived->delivery_lat !== null && $lastArrived->delivery_lng !== null) {
                    $origin = [(float) $lastArrived->delivery_lat, (float) $lastArrived->delivery_lng];
                }
                $cursor = $lastArrived->arrived_at?->copy();
            } elseif ($settings->hasDepot() && $run->started_at) {
                $origin = [(float) $settings->depot_lat, (float) $settings->depot_lng];
                $cursor = $run->started_at->copy();
            }
        }

        if (! $origin || ! $cursor) {
            return $estimates;
        }

        $speed = max(1, (float) ($settings->average_speed_kmh ?: 20));
        $distanceFactor = 1 + max(0, (int) ($settings->distance_margin_percent ?? 35)) / 100;
        $stopMinutes = max(0, (int) ($settings->stop_service_minutes ?? 8));
        $now = now(self::TIMEZONE);

        foreach ($remaining as $order) {
            if ($order->delivery_lat === null || $order->delivery_lng === null) {
                // Sin coordenadas no se inventa un ETA para esta parada ni las siguientes.
                $origin = null;
                $cursor = null;
                continue;
            }
            if (! $origin || ! $cursor) {
                continue;
            }

            $destination = [(float) $order->delivery_lat, (float) $order->delivery_lng];
            $distanceKm = self::distanceKm($origin, $destination) * $distanceFactor;
            $cursor->addSeconds((int) round(($distanceKm / $speed) * 3600));

            $date = $run->delivery_date->format('Y-m-d');
            $windowStart = $order->delivery_window_start
                ? Carbon::parse($date.' '.substr((string) $order->delivery_window_start, 0, 5), self::TIMEZONE)
                : null;
            $windowEnd = $order->delivery_window_end
                ? Carbon::parse($date.' '.substr((string) $order->delivery_window_end, 0, 5), self::TIMEZONE)
                : null;
            if ($windowStart && $cursor->lessThan($windowStart)) {
                $cursor = $windowStart;
            }

            $eta = $cursor->copy();
            $estimates[$order->id] = [
                'estimated_at' => $eta->toIso8601String(),
                'window_start' => $windowStart?->format('H:i'),
                'window_end' => $windowEnd?->format('H:i'),
                'window_risk' => $windowEnd ? $eta->greaterThan($windowEnd) : false,
                'overdue' => $now->greaterThan($eta->copy()->addMinutes(10)),
                'location_approximate' => $order->location_source === 'distrito',
            ];

            $cursor->addMinutes($stopMinutes);
            $origin = $destination;
        }

        return $estimates;
    }

    public static function routeKm(Collection $orders, ?array $start): ?float
    {
        $pts = $orders->filter(fn ($o) => $o->delivery_lat !== null)->map(fn ($o) => [$o->delivery_lat, $o->delivery_lng])->values()->all();
        if (! $pts) {
            return null;
        }
        $km = 0.0;
        $prev = $start ?? $pts[0];
        foreach ($pts as $p) {
            $km += self::distanceKm($prev, $p);
            $prev = $p;
        }

        return round($km, 1);
    }

    /**
     * Enlaces de Google Maps con la ruta completa, en tramos de MAPS_CHUNK paradas.
     * Sin origen: Google Maps parte de la ubicación actual del teléfono.
     *
     * @return list<array{label: string, url: string}>
     */
    public static function mapsLinks(Collection $orders): array
    {
        $stops = $orders->map(fn (Order $o) => self::stop($o))->values();
        $links = [];
        foreach ($stops->chunk(self::MAPS_CHUNK) as $i => $chunk) {
            $chunk = $chunk->values();
            $params = ['api' => 1, 'travelmode' => 'driving', 'destination' => $chunk->last()];
            if ($chunk->count() > 1) {
                $params['waypoints'] = $chunk->slice(0, -1)->implode('|');
            }
            $from = $i * self::MAPS_CHUNK + 1;
            $to = $from + $chunk->count() - 1;
            $links[] = [
                'label' => $stops->count() <= self::MAPS_CHUNK ? 'Ruta completa' : "Paradas {$from} a {$to}",
                'url' => 'https://www.google.com/maps/dir/?'.http_build_query($params, '', '&', PHP_QUERY_RFC3986),
            ];
        }

        return $links;
    }

    /** Lo que se le pasa a Google Maps para una parada: coordenadas precisas o la dirección. */
    public static function stop(Order $order): string
    {
        if ($order->delivery_lat !== null && in_array($order->location_source, Order::PRECISE_SOURCES, true)) {
            return round($order->delivery_lat, 6).','.round($order->delivery_lng, 6);
        }
        $address = trim(preg_replace('/https?:\/\/\S+/', '', (string) $order->address));

        return trim(($address !== '' ? $address.', ' : '').$order->district.', Lima, Perú', ', ');
    }
}
