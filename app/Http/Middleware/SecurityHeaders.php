<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Cabeceras de seguridad para todas las respuestas web.
 */
class SecurityHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('X-Frame-Options', 'DENY');
        $response->headers->set('Referrer-Policy', 'strict-origin-when-cross-origin');
        // La página de pago carga el Checkout de Culqi (scripts, iframes y ventanas 3DS).
        $isPayPage = $request->routeIs('pay.*');

        $response->headers->set('Permissions-Policy', $isPayPage ? 'geolocation=(), usb=()' : 'geolocation=(), payment=(), usb=()');
        $response->headers->set('Cross-Origin-Opener-Policy', $isPayPage ? 'same-origin-allow-popups' : 'same-origin');

        if ($request->isSecure()) {
            $response->headers->set('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
        }

        // CSP solo en producción: en desarrollo Vite inyecta scripts desde otro puerto.
        if (app()->isProduction()) {
            $response->headers->set('Content-Security-Policy', implode('; ', [
                "default-src 'self'",
                "script-src 'self' 'unsafe-inline'".($isPayPage ? ' https://*.culqi.com' : ''),
                "frame-src 'self'".($isPayPage ? ' https://*.culqi.com' : ''),
                "style-src 'self' 'unsafe-inline' https://fonts.bunny.net".($isPayPage ? ' https://*.culqi.com' : ''),
                "font-src 'self' data: https://fonts.bunny.net",
                "img-src 'self' data: blob: https:",
                "media-src 'self' blob: https:",
                "connect-src 'self' wss: https:",
                "frame-ancestors 'none'",
                "base-uri 'self'",
                "form-action 'self'".($isPayPage ? ' https://*.culqi.com' : ''),
            ]));
        }

        return $response;
    }
}
