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
        $tokens = WhatsAppConfig::verifyTokens();

        $mode = (string) $request->query('hub_mode');
        $token = (string) $request->query('hub_verify_token');
        $challenge = (string) $request->query('hub_challenge');

        if ($mode === 'subscribe' && $token !== '' && collect($tokens)->contains(fn ($t) => hash_equals($t, $token))) {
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

            // Última señal de vida de cada línea que aparece en el evento (o de la principal).
            if (in_array($request->json('object'), ['page', 'instagram'], true)) {
                return response('EVENT_RECEIVED', 200);
            }
            $ids = collect($request->json('entry', []))->flatMap(fn ($e) => $e['changes'] ?? [])
                ->pluck('value.metadata.phone_number_id')->filter()->unique()->values();
            $lines = $ids->isNotEmpty() ? \App\Models\WhatsAppAccount::whereIn('phone_number_id', $ids)->get() : collect();
            \App\Models\WhatsAppAccount::query()->exists() && \App\Services\WhatsApp\WebhookDiagnostics::unknown($ids->diff($lines->where('is_active', true)->pluck('phone_number_id'))->values()->all());
            ($lines->isNotEmpty() ? $lines : collect([WhatsAppConfig::resolve()->account])->filter())
                ->each(fn ($a) => $a->forceFill(['last_webhook_at' => now()])->saveQuietly());

        } catch (\Throwable $e) {
            Log::error('Error guardando webhook de WhatsApp: '.$e->getMessage(), ['exception' => $e]);
        }

        return response('EVENT_RECEIVED', 200);
    }
}
