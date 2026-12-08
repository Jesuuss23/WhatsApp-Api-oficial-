<?php

namespace App\Http\Controllers\Telephony;

use App\Http\Controllers\Controller;
use App\Models\Call;
use App\Models\TelephonyAgent;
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
        $twiml = Twiml::make()->say($settings->greeting);

        // 1) Navegador: timbran a la vez todos los agentes disponibles.
        if ($settings->inbound_mode === 'browser' && ($targets = $this->agentTargets($settings))) {
            return $twiml->dial($targets, $this->dialUrl($settings, 'agents'), $settings->ring_seconds ?: 25, $this->callerId($call))->response();
        }

        // 2) Desvío al celular (modo desvío, o respaldo del navegador sin agentes).
        if (in_array($settings->inbound_mode, ['forward', 'browser'], true) && filled($settings->forward_to)) {
            return $twiml->dialNumber($settings->forward_to, $this->dialUrl($settings, 'forward'), $settings->ring_seconds ?: 25, $this->callerId($call))->response();
        }

        // 3) Sin a quién pasar la llamada: mensaje, y queda como perdida para devolverla.
        $call->update(['outcome' => 'missed']);

        return $twiml->say($settings->unavailableText())->hangup()->response();
    }

    /**
     * Terminó un <Dial>. Si nadie contestó en el navegador se intenta el celular;
     * si tampoco, se da el mensaje de no disponible.
     */
    public function dial(Request $request, string $token)
    {
        $settings = $this->authorizeProvider($request, $token);
        $p = $this->params($request);
        $call = Call::where('provider_sid', (string) ($p['CallSid'] ?? ''))->first();

        if ($call) {
            $call = $this->logger->dialed($call, $p);
            if ($call->outcome === 'answered') {
                return Twiml::make()->hangup()->response();
            }

            // Saliente: quien escucha es el agente, no el cliente.
            if ($call->direction === 'outbound') {
                return Twiml::make()->say('El cliente no contestó.')->hangup()->response();
            }

            if ($request->query('stage') === 'agents' && filled($settings->forward_to)) {
                $call->update(['outcome' => 'in_progress']);

                return Twiml::make()
                    ->dialNumber($settings->forward_to, $this->dialUrl($settings, 'forward'), $settings->ring_seconds ?: 25, $this->callerId($call))
                    ->response();
            }
        }

        return Twiml::make()->say($settings->unavailableText())->hangup()->response();
    }

    /**
     * Llamada saliente: el agente ya contestó en su navegador; ahora se marca al
     * cliente desde uno de los números conectados.
     */
    public function bridge(Request $request, string $token)
    {
        $settings = $this->authorizeProvider($request, $token);
        $call = Call::where('direction', 'outbound')->find((int) $request->query('call'));

        if (! $call || $call->isFinished()) {
            return Twiml::make()->hangup()->response();
        }

        $call->update(['status' => 'in-progress']);

        return Twiml::make()
            ->dialNumber($call->to, $this->dialUrl($settings, 'outbound'), 40, $call->from)
            ->response();
    }

    /** @return array<int, array{0: string, 1: string}> */
    private function agentTargets(TelephonySetting $settings): array
    {
        try {
            $provider = TelephonyProviders::make($settings);
        } catch (TelephonyException) {
            return [];
        }

        return TelephonyAgent::reachable()->get()
            ->map(fn (TelephonyAgent $agent) => $provider->agentTarget($agent))
            ->filter()
            ->values()
            ->all();
    }

    private function dialUrl(TelephonySetting $settings, string $stage): string
    {
        return route('webhooks.voice.dial', ['token' => $settings->webhook_token, 'stage' => $stage]);
    }

    /** Se muestra el número del cliente a quien contesta (si es un número válido). */
    private function callerId(Call $call): ?string
    {
        return preg_match('/^\+[1-9]\d{6,14}$/', $call->from) ? $call->from : null;
    }

    /** Cambios de estado de la llamada (sonando, en curso, terminada) con su duración. */
    public function status(Request $request, string $token)
    {
        $settings = $this->authorizeProvider($request, $token);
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
