<?php

namespace App\Http\Middleware;

use App\Models\ApiClient;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Solo tokens de una integración activa (no sesiones del panel) y, si la ruta
 * lo pide, con el permiso indicado: api.client:contacts:read
 */
class AuthenticateApiClient
{
    public function handle(Request $request, Closure $next, ?string $ability = null): Response
    {
        $client = $request->user();
        $token = $client instanceof ApiClient ? $client->currentAccessToken() : null;

        if (! $token || ! $client->is_active) {
            return response()->json(['message' => 'Token inválido, vencido o de una integración desactivada.'], 401);
        }
        if ($ability && ! $token->can($ability)) {
            return response()->json(['message' => "Este token no tiene el permiso «{$ability}».", 'required_ability' => $ability], 403);
        }

        if (! $client->last_used_at || $client->last_used_at->lt(now()->subMinute())) {
            $client->forceFill(['last_used_at' => now()])->saveQuietly();
        }

        return $next($request);
    }
}
