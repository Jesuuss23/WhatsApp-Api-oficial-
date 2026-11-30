<?php

namespace App\Http\Controllers;

use App\Jobs\ProcessWhatsAppWebhookJob;
use App\Models\WhatsAppWebhookEvent;
use App\Services\WhatsApp\WhatsAppConfig;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class WhatsAppController extends Controller
{
    /**
     * Verificación del webhook que hace Meta al configurarlo (hub.challenge).
     */
    public function verifyWebhook(Request $request)
    {
        $verifyToken = (string) WhatsAppConfig::resolve()->verifyToken;

        $mode = (string) $request->query('hub_mode');
        $token = (string) $request->query('hub_verify_token');
        $challenge = (string) $request->query('hub_challenge');

        if ($verifyToken !== '' && $mode === 'subscribe' && hash_equals($verifyToken, $token)) {
            return response($challenge, 200)->header('Content-Type', 'text/plain');
        }

        return response('No autorizado', 403);
    }

    /**
     * Recepción de eventos (firma ya validada por el middleware).
     *
     * Se guarda el evento y se responde 200 al instante; el procesamiento va en
     * cola. Así Meta no reintenta por lentitud, que era lo que duplicaba mensajes.
     */
    public function receiveMessage(Request $request)
    {
        try {
            $event = WhatsAppWebhookEvent::create(['payload' => $request->json()->all()]);

            ProcessWhatsAppWebhookJob::dispatch($event->id);

            WhatsAppConfig::resolve()->account?->forceFill(['last_webhook_at' => now()])->saveQuietly();
        } catch (\Throwable $e) {
            Log::error('Error guardando webhook de WhatsApp: '.$e->getMessage(), ['exception' => $e]);
        }

        return response('EVENT_RECEIVED', 200);
    }
}
