<?php

namespace App\Http\Controllers\Telephony;

use App\Http\Controllers\Controller;
use App\Models\Call;
use App\Models\TelephonySetting;
use App\Services\Telephony\CallLogger;
use App\Services\Telephony\Twiml;
use App\Services\Telephony\TwilioClient;
use Illuminate\Http\Request;

/**
 * Webhooks de voz de Twilio. La URL lleva un token secreto y cada aviso se
 * valida con la firma X-Twilio-Signature (hecha con el Auth Token del cliente).
 */
class VoiceWebhookController extends Controller
{
    public function __construct(private CallLogger $logger) {}

    /** Entra una llamada a uno de los números conectados. */
    public function incoming(Request $request, string $token)
    {
        $settings = $this->authorizeTwilio($request, $token);
        $p = $request->post();

        if (! $settings->is_enabled || blank($p['CallSid'] ?? null)) {
            return Twiml::make()->say($settings->unavailableText())->hangup()->response();
        }

        $call = $this->logger->incoming($p);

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
        $settings = $this->authorizeTwilio($request, $token);
        $call = Call::where('provider_sid', (string) $request->post('CallSid'))->first();

        if ($call) {
            $call = $this->logger->dialed($call, $request->post());
            if ($call->outcome === 'answered') {
                return Twiml::make()->hangup()->response();
            }
        }

        return Twiml::make()->say($settings->unavailableText())->hangup()->response();
    }

    /** Cambios de estado de la llamada (sonando, en curso, terminada) con su duración. */
    public function status(Request $request, string $token)
    {
        $this->authorizeTwilio($request, $token);
        $p = $request->post();

        $call = Call::where('provider_sid', (string) ($p['CallSid'] ?? ''))->first();
        if (! $call && filled($p['CallSid'] ?? null) && ($p['Direction'] ?? 'inbound') === 'inbound') {
            $call = $this->logger->incoming($p);
        }
        if ($call) {
            $this->logger->status($call, $p);
        }

        return response()->noContent();
    }

    private function authorizeTwilio(Request $request, string $token): TelephonySetting
    {
        $settings = TelephonySetting::current();

        if (! hash_equals($settings->webhook_token, $token) || ! $settings->hasCredentials()) {
            abort(404);
        }

        $signature = (string) $request->header('X-Twilio-Signature');
        $params = $request->post();
        // Twilio firma la URL exacta que tiene configurada; detrás de un proxy la
        // URL que ve Laravel puede cambiar de esquema, así que se aceptan ambas.
        $candidates = array_unique([
            $request->fullUrl(),
            url($request->getRequestUri()),
            preg_replace('#^http://#', 'https://', $request->fullUrl()),
        ]);

        $valid = $signature !== '' && collect($candidates)->contains(
            fn ($url) => hash_equals(TwilioClient::signature($settings->auth_token, $url, $params), $signature)
        );

        if (! $valid) {
            abort(403, 'Firma de Twilio inválida.');
        }

        $settings->forceFill(['last_webhook_at' => now()])->saveQuietly();

        return $settings;
    }
}
