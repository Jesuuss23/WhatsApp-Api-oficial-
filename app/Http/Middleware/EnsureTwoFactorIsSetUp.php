<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Quien tiene un rol que exige segundo factor y aún no lo configuró solo
 * puede ver la pantalla de activación (y cerrar sesión).
 */
class EnsureTwoFactorIsSetUp
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user && $user->requiresTwoFactor() && ! $user->hasTwoFactor()
            && ! $request->routeIs('two-factor.setup', 'two-factor.confirm', 'logout')) {
            return $request->expectsJson() && ! $request->header('X-Inertia')
                ? response()->json(['message' => 'Configura el segundo factor para continuar.'], 403)
                : redirect()->route('two-factor.setup');
        }

        return $next($request);
    }
}
