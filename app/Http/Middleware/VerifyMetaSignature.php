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
        $secret = (string) \App\Services\WhatsApp\WhatsAppConfig::resolve()->appSecret;
        $signature = (string) $request->header('X-Hub-Signature-256', '');

        if ($secret === '') {
            Log::critical('Webhook de WhatsApp rechazado: falta el App Secret (Conexión WhatsApp o WHATSAPP_APP_SECRET).');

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
