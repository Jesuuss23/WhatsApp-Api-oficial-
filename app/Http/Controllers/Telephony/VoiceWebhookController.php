<?php

namespace App\Http\Controllers\Telephony;

use App\Http\Controllers\Controller;
use App\Models\Call;
use App\Models\TelephonySetting;
use App\Services\Telephony\CallLogger;
use App\Services\Telephony\Twiml;
use App\Services\Telephony\TelephonyException;
use App\Services\Telephony\TelephonyProviders;
use Illuminate\Http\Request;

/**
 * Webhooks de voz de Twilio o Telnyx (TeXML, misma sintaxis que TwiML). La URL
 * lleva un token secreto y cada aviso se valida con la firma del proveedor:
 * X-Twilio-Signature (Auth Token) o Ed25519 de Telnyx (llave pública).
 */
class VoiceWebhookController extends Controller
{
    public function __construct(private CallLogger $logger) {}

    /** Entra una llamada a uno de los números conectados. */
    public function incoming(Request $request, string $token)
    {
        $settings = $this->authorizeProvider($request, $token);
        $p = $this->params($request);

        if (! $settings->is_enabled || blank($p['CallSid'] ?? null)) {
            return Twiml::make()->say($settings->unavailableText())->hangup()->response();
        }

        $call = $this->logger->incoming($p, $settings->provider);

        if ($settings->inbound_mode === 'forward' && filled($settings->forward_to)) {
            return Twiml::make()
                ->say($settings->greeting)
                ->dialNumber(
                    $settings->forward_to,
                    route('webhooks.voice.dial', $settings->webhook_token),
                    $settings->ring_seconds ?: 25,
                    filled($call->from) ? $call->from : null,
                )
                ->response();
        }

        // Sin a quién desviar: se da el mensaje y queda como perdida para devolver la llamada.
        $call->update(['outcome' => 'missed']);

        return Twiml::make()->say($settings->greeting)->say($settings->unavailableText())->hangup()->response();
    }

    /** Terminó el desvío: si nadie contestó, se da el mensaje de no disponible. */
    public function dial(Request $request, string $token)
    {
        $settings = $this->authorizeProvider($request, $token);
        $call = Call::where('provider_sid', (string) ($this->params($request)['CallSid'] ?? ''))->first();

        if ($call) {
            $call = $this->logger->dialed($call, $this->params($request));
            if ($call->outcome === 'answered') {
                return Twiml::make()->hangup()->response();
            }
        }

        return Twiml::make()->say($settings->unavailableText())->hangup()->response();
    }

    /** Cambios de estado de la llamada (sonando, en curso, terminada) con su duración. */
    public function status(Request $request, string $token)
    {
        $this->authorizeProvider($request, $token);
        $p = $this->params($request);

        $call = Call::where('provider_sid', (string) ($p['CallSid'] ?? ''))->first();
        if (! $call && filled($p['CallSid'] ?? null) && ($p['Direction'] ?? 'inbound') === 'inbound') {
            $call = $this->logger->incoming($p, $settings->provider);
        }
        if ($call) {
            $this->logger->status($call, $p);
        }

        return response()->noContent();
    }

    /** Twilio manda formulario; Telnyx puede mandar formulario o JSON. */
    private function params(Request $request): array
    {
        return $request->isJson() ? $request->json()->all() : $request->post();
    }

    private function authorizeProvider(Request $request, string $token): TelephonySetting
    {
        $settings = TelephonySetting::current();

        if (! hash_equals($settings->webhook_token, $token) || ! $settings->hasCredentials()) {
            abort(404);
        }

        try {
            $valid = TelephonyProviders::make($settings)->validateWebhook($request);
        } catch (TelephonyException) {
            $valid = false;
        }

        if (! $valid) {
            abort(403, 'Firma del proveedor de telefonía inválida.');
        }

        $settings->forceFill(['last_webhook_at' => now()])->saveQuietly();

        return $settings;
    }
}
