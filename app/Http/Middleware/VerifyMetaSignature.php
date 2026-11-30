<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * Verifica que el webhook venga realmente de Meta comprobando la firma
 * HMAC-SHA256 (cabecera X-Hub-Signature-256) con el App Secret.
 */
class VerifyMetaSignature
{
    public function handle(Request $request, Closure $next): Response
    {
        $secret = (string) config('services.whatsapp.app_secret');
        $signature = (string) $request->header('X-Hub-Signature-256', '');

        if ($secret === '') {
            Log::critical('Webhook de WhatsApp rechazado: WHATSAPP_APP_SECRET no está configurado.');

            return response()->json(['error' => 'Webhook no configurado'], 503);
        }

        $expected = 'sha256='.hash_hmac('sha256', $request->getContent(), $secret);

        if ($signature === '' || ! hash_equals($expected, $signature)) {
            Log::warning('Webhook de WhatsApp con firma inválida', ['ip' => $request->ip()]);

            return response()->json(['error' => 'Invalid signature'], 403);
        }

        return $next($request);
    }
}
