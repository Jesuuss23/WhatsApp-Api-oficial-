<?php

namespace App\Services\Catalog;

use App\Support\OutboundUrl;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Llama a un endpoint externo con su autenticación y devuelve el JSON.
 * Lanza RuntimeException con un mensaje legible para el panel.
 */
class RemoteJson
{
    public static function request(?string $authType, ?string $authHeader, ?string $secret, int $timeout): PendingRequest
    {
        $request = Http::timeout($timeout)->connectTimeout(min(10, $timeout))
            ->withOptions(['allow_redirects' => false])
            ->acceptJson()
            ->withUserAgent('Catalogo-WhatsApp/1.0');

        if ($authType === 'bearer' && filled($secret)) {
            $request = $request->withToken($secret);
        } elseif ($authType === 'header' && filled($authHeader) && filled($secret)) {
            $request = $request->withHeaders([$authHeader => $secret]);
        }

        return $request;
    }

    /** @return array{json: mixed, raw: string} */
    public static function get(PendingRequest $request, string $url, int $maxBytes): array
    {
        if ($problem = OutboundUrl::problem($url, (bool) config('catalog.allow_private_hosts'))) {
            throw new RuntimeException($problem);
        }

        try {
            $response = $request->withOptions(OutboundUrl::pin($url))->get($url);
        } catch (\Illuminate\Http\Client\ConnectionException $e) {
            $host = parse_url($url, PHP_URL_HOST) ?: 'el servidor';
            $why = str_contains(strtolower($e->getMessage()), 'timed out') ? 'tardó demasiado en responder' : 'no responde o rechazó la conexión';
            throw new RuntimeException("No se pudo conectar con {$host}: {$why}.");
        } catch (\Throwable $e) {
            throw new RuntimeException('Sin respuesta del servidor: '.str($e->getMessage())->limit(160));
        }

        if (! $response->successful()) {
            throw new RuntimeException("El servidor respondió {$response->status()}.");
        }

        $raw = $response->body();
        if (strlen($raw) > $maxBytes) {
            throw new RuntimeException('La respuesta es demasiado grande.');
        }

        $json = json_decode($raw, true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            throw new RuntimeException('La respuesta no es JSON válido.');
        }

        return ['json' => $json, 'raw' => $raw];
    }

    /** Lee un valor con notación de puntos ("data.items", "precio.valor"). */
    public static function pluck(mixed $data, ?string $path): mixed
    {
        if ($path === null || $path === '') {
            return $data;
        }

        return data_get($data, $path);
    }
}
