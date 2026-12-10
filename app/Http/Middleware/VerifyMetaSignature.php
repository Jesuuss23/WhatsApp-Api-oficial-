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
        $secrets = \App\Services\WhatsApp\WhatsAppConfig::appSecrets();
        $signature = (string) $request->header('X-Hub-Signature-256', '');

        if (! $secrets) {
            Log::critical('Webhook de WhatsApp rechazado: falta el App Secret (Conexión WhatsApp o WHATSAPP_APP_SECRET).');

            return response()->json(['error' => 'Webhook no configurado'], 503);
        }

        // Cada línea puede venir de una app de Meta distinta: vale la firma de cualquiera.
        $valid = $signature !== '' && collect($secrets)->contains(
            fn ($secret) => hash_equals('sha256='.hash_hmac('sha256', $request->getContent(), $secret), $signature)
        );

        if (! $valid) {
            Log::warning('Webhook de WhatsApp con firma inválida', ['ip' => $request->ip()]);
            \App\Services\WhatsApp\WebhookDiagnostics::rejected($request->json()->all());

            return response()->json(['error' => 'Invalid signature'], 403);
        }

        return $next($request);
    }
}
