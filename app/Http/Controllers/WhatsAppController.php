<?php

namespace App\Http\Controllers;

use App\Services\WebhookService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class WhatsAppController extends Controller
{
    /**
     * Verificación del webhook que hace Meta al configurarlo (hub.challenge).
     */
    public function verifyWebhook(Request $request)
    {
        $verifyToken = (string) config('services.whatsapp.verify_token');

        $mode = (string) $request->query('hub_mode');
        $token = (string) $request->query('hub_verify_token');
        $challenge = (string) $request->query('hub_challenge');

        if ($verifyToken !== '' && $mode === 'subscribe' && hash_equals($verifyToken, $token)) {
            return response($challenge, 200)->header('Content-Type', 'text/plain');
        }

        return response('No autorizado', 403);
    }

    /**
     * Recepción de eventos de WhatsApp (la firma ya fue validada por el middleware).
     */
    public function receiveMessage(Request $request, WebhookService $webhooks)
    {
        try {
            $webhooks->process($request->all());
        } catch (\Throwable $e) {
            // Se responde 200 igualmente para que Meta no reintente en bucle;
            // el error queda registrado para revisarlo.
            Log::error('Error procesando webhook de WhatsApp: '.$e->getMessage(), ['exception' => $e]);
        }

        return response('EVENT_RECEIVED', 200);
    }
}
