<?php

namespace App\Services\Delivery;

use App\Models\DeliverySetting;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Orden de paradas por calles con Google Routes API (computeRoutes con
 * optimizeWaypointOrder). Es opcional: sin clave, sin base de reparto, con más
 * de 25 paradas, al llegar al tope mensual o si Google falla, se usa el cálculo
 * por distancia de siempre.
 */
class GoogleRoutes
{
    public const MAX_INTERMEDIATES = 25;

    private const URL = 'https://routes.googleapis.com/directions/v2:computeRoutes';

    public function available(DeliverySetting $settings): bool
    {
        return filled($settings->google_routes_key)
            && $settings->hasDepot()
            && $settings->googleRoutesUsedThisMonth() < (int) $settings->google_routes_monthly_limit;
    }

    /**
     * @param  array<int, array{0: float, 1: float}>  $points  id → [lat, lng]
     * @param  list<int>  $fallback  orden calculado por distancia (su última parada queda como destino)
     * @return ?list<int> ids en el orden de Google, o null para usar el de siempre
     */
    public function order(DeliverySetting $settings, array $points, array $fallback): ?array
    {
        if (count($points) < 3 || count($points) - 1 > self::MAX_INTERMEDIATES || ! $this->available($settings)) {
            return null;
        }

        $destination = end($fallback);
        $middle = array_values(array_filter($fallback, fn ($id) => $id !== $destination));
        $waypoint = fn (array $p) => ['location' => ['latLng' => ['latitude' => $p[0], 'longitude' => $p[1]]]];

        if (! $this->reserve($settings)) {
            return null;
        }

        try {
            $response = Http::timeout(15)
                ->withHeaders([
                    'X-Goog-Api-Key' => $settings->google_routes_key,
                    'X-Goog-FieldMask' => 'routes.optimizedIntermediateWaypointIndex,routes.distanceMeters,routes.duration',
                ])
                ->post(self::URL, [
                    'origin' => $waypoint([$settings->depot_lat, $settings->depot_lng]),
                    'destination' => $waypoint($points[$destination]),
                    'intermediates' => array_map(fn ($id) => $waypoint($points[$id]), $middle),
                    'travelMode' => 'DRIVE',
                    'routingPreference' => 'TRAFFIC_AWARE',
                    'optimizeWaypointOrder' => true,
                    'languageCode' => 'es-419',
                    'regionCode' => 'PE',
                ]);
        } catch (Throwable $e) {
            $this->fail($settings, 'No se pudo conectar con Google: '.$e->getMessage());

            return null;
        }

        if ($response->failed()) {
            $this->fail($settings, 'Google respondió '.$response->status().': '.($response->json('error.message') ?? 'error desconocido'));

            return null;
        }

        $indexes = $response->json('routes.0.optimizedIntermediateWaypointIndex');
        if (! is_array($indexes) || count($indexes) !== count($middle) || array_diff(range(0, count($middle) - 1), $indexes)) {
            $this->fail($settings, 'Google no devolvió un orden de paradas válido.');

            return null;
        }

        $settings->forceFill(['google_routes_last_error' => null])->saveQuietly();

        return [...array_map(fn ($i) => $middle[$i], $indexes), $destination];
    }

    /** Cuenta la consulta antes de hacerla, para no pasar el tope aunque haya varias a la vez. */
    private function reserve(DeliverySetting $settings): bool
    {
        $month = now('America/Lima')->format('Y-m');

        return DB::transaction(function () use ($settings, $month) {
            $row = DeliverySetting::whereKey($settings->id)->lockForUpdate()->first();
            $used = $row->google_routes_month === $month ? (int) $row->google_routes_used : 0;
            if ($used >= (int) $row->google_routes_monthly_limit) {
                return false;
            }
            $row->forceFill(['google_routes_used' => $used + 1, 'google_routes_month' => $month, 'google_routes_last_used_at' => now()])->saveQuietly();
            $settings->setRawAttributes($row->getAttributes(), true);

            return true;
        });
    }

    private function fail(DeliverySetting $settings, string $message): void
    {
        report(new \RuntimeException('Rutas de Google: '.$message));
        $settings->forceFill(['google_routes_last_error' => mb_substr($message, 0, 500)])->saveQuietly();
    }
}
