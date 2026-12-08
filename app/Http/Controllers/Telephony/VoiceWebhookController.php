<?php

namespace App\Http\Controllers\Telephony;

use App\Http\Controllers\Controller;
use App\Jobs\DownloadCallRecordingJob;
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

        // Fuera de horario: aviso y, si está activo, buzón de voz.
        if (! $settings->isOpen()) {
            return $this->finish($settings, $call, Twiml::make()->say($settings->afterHoursText()));
        }

        // Saludo y, si se graba, el aviso (una sola vez, no en cada vuelta de la cola).
        $twiml = Twiml::make()->say($settings->greeting)->say($settings->inbound_mode === 'message' ? null : $settings->recordingNoticeText());

        return match ($settings->inbound_mode) {
            'browser' => $this->agentsOrQueue($settings, $call, $twiml),
            'forward' => $this->forwardOrFinish($settings, $call, $twiml),
            default => $this->finish($settings, $call, $twiml),
        };
    }

    /**
     * Terminó un <Dial>. Si nadie contestó en el navegador, el cliente espera en
     * la cola (si está activa) o se intenta el celular; al final, buzón o mensaje.
     */
    public function dial(Request $request, string $token)
    {
        $settings = $this->authorizeProvider($request, $token);
        $p = $this->params($request);
        $call = Call::where('provider_sid', (string) ($p['CallSid'] ?? ''))->first();

        if (! $call) {
            return Twiml::make()->say($settings->unavailableText())->hangup()->response();
        }

        $call = $this->logger->dialed($call, $p);
        if ($call->outcome === 'answered') {
            return Twiml::make()->hangup()->response();
        }

        // Saliente: quien escucha es el agente, no el cliente.
        if ($call->direction === 'outbound') {
            return Twiml::make()->say('El cliente no contestó.')->hangup()->response();
        }

        $call->update(['outcome' => 'in_progress']);

        return match ($request->query('stage')) {
            'agents' => $this->canWait($settings, $call)
                ? $this->hold($settings, Twiml::make())
                : $this->forwardOrFinish($settings, $call, Twiml::make()),
            default => $this->finish($settings, $call, Twiml::make()),
        };
    }

    /** Siguiente vuelta de la cola de espera: se vuelve a timbrar a los agentes. */
    public function queue(Request $request, string $token)
    {
        $settings = $this->authorizeProvider($request, $token);
        $call = Call::where('provider_sid', (string) ($this->params($request)['CallSid'] ?? ''))->first();

        if (! $call || $call->isFinished()) {
            return Twiml::make()->hangup()->response();
        }

        return $this->agentsOrQueue($settings, $call, Twiml::make());
    }

    /** Terminó de grabarse el mensaje de voz (también llega como aviso de grabación). */
    public function voicemail(Request $request, string $token)
    {
        $settings = $this->authorizeProvider($request, $token);
        $p = $this->params($request);
        $call = Call::where('provider_sid', (string) ($p['CallSid'] ?? ''))->first();
        $url = (string) ($p['RecordingUrl'] ?? $p['RecordingUrls'] ?? '');
        $seconds = (int) ($p['RecordingDuration'] ?? 0);

        if ($call && $url !== '' && $seconds > 0 && blank($call->voicemail_url)) {
            $call->update([
                'outcome' => 'voicemail',
                'voicemail_sid' => filled($p['RecordingSid'] ?? null) ? mb_substr((string) $p['RecordingSid'], 0, 128) : null,
                'voicemail_url' => $url,
                'voicemail_duration' => $seconds,
            ]);
            DownloadCallRecordingJob::dispatch($call->id)->delay(now()->addSeconds(10));
        }

        return Twiml::make()->say('Gracias, recibimos tu mensaje. Te llamaremos pronto.')->hangup()->response();
    }

    /** Grabación de la llamada: el proveedor avisa aquí cuando el audio está listo. */
    public function recording(Request $request, string $token)
    {
        $this->authorizeProvider($request, $token);
        $p = $this->params($request);
        $call = Call::where('provider_sid', (string) ($p['CallSid'] ?? ''))->first();
        $url = (string) ($p['RecordingUrl'] ?? '');
        $status = (string) ($p['RecordingStatus'] ?? 'completed');

        if ($call && $url !== '' && $status === 'completed' && blank($call->recording_url)) {
            $call->update([
                'recording_sid' => filled($p['RecordingSid'] ?? null) ? mb_substr((string) $p['RecordingSid'], 0, 128) : null,
                'recording_url' => $url,
                'recording_duration' => (int) ($p['RecordingDuration'] ?? 0) ?: null,
            ]);
            DownloadCallRecordingJob::dispatch($call->id, 'recording')->delay(now()->addSeconds(10));
        }

        return response()->noContent();
    }

    private function recordUrl(TelephonySetting $settings): ?string
    {
        return $settings->record_calls ? route('webhooks.voice.recording', $settings->webhook_token) : null;
    }

    /** Timbra a los agentes disponibles; si no hay, el cliente espera o se pasa al respaldo. */
    private function agentsOrQueue(TelephonySetting $settings, Call $call, Twiml $twiml)
    {
        if ($targets = $this->agentTargets($settings)) {
            return $twiml->dial($targets, $this->dialUrl($settings, 'agents'), $settings->ring_seconds ?: 25, $this->callerId($call), $this->recordUrl($settings))->response();
        }

        return $this->canWait($settings, $call)
            ? $this->hold($settings, $twiml)
            : $this->forwardOrFinish($settings, $call, $twiml);
    }

    /** Cola: mensaje, música y vuelta a intentar con los agentes. */
    private function hold(TelephonySetting $settings, Twiml $twiml)
    {
        return $twiml->say($settings->holdText())
            ->play($settings->holdMusic())
            ->redirect(route('webhooks.voice.queue', $settings->webhook_token))
            ->response();
    }

    /** El cliente puede seguir esperando en la cola (sin pasar la espera máxima). */
    private function canWait(TelephonySetting $settings, Call $call): bool
    {
        return $settings->inbound_mode === 'browser' && $settings->queue_enabled
            && $call->started_at && $call->started_at->diffInSeconds(now()) < max(15, $settings->queue_max_wait);
    }

    private function forwardOrFinish(TelephonySetting $settings, Call $call, Twiml $twiml)
    {
        if (filled($settings->forward_to)) {
            return $twiml->dialNumber($settings->forward_to, $this->dialUrl($settings, 'forward'), $settings->ring_seconds ?: 25, $this->callerId($call), $this->recordUrl($settings))->response();
        }

        return $this->finish($settings, $call, $twiml);
    }

    /** Nadie pudo contestar: buzón de voz si está activo; si no, mensaje y queda como perdida. */
    private function finish(TelephonySetting $settings, Call $call, Twiml $twiml)
    {
        if ($settings->voicemail_enabled) {
            $call->update(['outcome' => 'missed']);

            return $twiml->say($settings->voicemailText())
                ->record(route('webhooks.voice.voicemail', $settings->webhook_token))
                ->say('No recibimos tu mensaje. Hasta luego.')
                ->hangup()
                ->response();
        }

        $call->update(['outcome' => 'missed']);

        return $twiml->say($settings->unavailableText())->hangup()->response();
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
            ->dialNumber($call->to, $this->dialUrl($settings, 'outbound'), 40, $call->from, $this->recordUrl($settings))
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
