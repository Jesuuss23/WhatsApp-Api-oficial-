<?php

namespace App\Http\Controllers\Telephony;

use App\Http\Controllers\Controller;
use App\Models\Call;
use App\Models\TelephonyNumber;
use App\Models\TelephonySetting;
use App\Services\Telephony\TwilioClient;
use App\Services\Telephony\TwilioException;
use App\Support\Audit;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Inertia\Inertia;

/**
 * Integraciones → Telefonía. El cliente pega las credenciales de su cuenta de
 * Twilio, elige sus números y el sistema los configura para que las llamadas
 * entren al CRM. Solo el Superadministrador (permiso telephony.manage).
 */
class TelephonySettingsController extends Controller
{
    public function edit()
    {
        $s = TelephonySetting::current();
        $monthStart = now('America/Lima')->startOfMonth()->utc();
        $month = Call::where('started_at', '>=', $monthStart);

        return Inertia::render('Settings/Telephony', [
            'settings' => [
                'is_enabled' => $s->is_enabled,
                'provider' => $s->provider,
                'account_sid' => $s->account_sid,
                'auth_token_masked' => $s->auth_token ? Str::mask($s->auth_token, '•', 4, max(0, strlen($s->auth_token) - 8)) : null,
                'account_name' => $s->account_name,
                'inbound_mode' => $s->inbound_mode,
                'forward_to' => $s->forward_to,
                'ring_seconds' => $s->ring_seconds,
                'greeting' => $s->greeting,
                'unavailable_message' => $s->unavailable_message,
                'rates' => $s->effectiveRates(),
                'last_verified_at' => $s->last_verified_at?->timezone('America/Lima')->format('d/m/Y H:i'),
                'last_error' => $s->last_error,
                'last_webhook_at' => $s->last_webhook_at?->timezone('America/Lima')->format('d/m/Y H:i'),
                'has_credentials' => $s->hasCredentials(),
                'ready' => $s->isReady(),
            ],
            'defaults' => [
                'greeting' => TelephonySetting::DEFAULT_GREETING,
                'unavailable_message' => TelephonySetting::DEFAULT_UNAVAILABLE,
                'rates' => TelephonySetting::DEFAULT_RATES,
            ],
            'numbers' => TelephonyNumber::orderBy('phone_number')->get()->map(fn (TelephonyNumber $n) => [
                'id' => $n->id,
                'phone_number' => $n->phone_number,
                'friendly_name' => $n->friendly_name,
                'is_active' => $n->is_active,
                'configured_at' => $n->configured_at?->timezone('America/Lima')->format('d/m/Y H:i'),
                'last_error' => $n->last_error,
                'calls_month' => $n->calls()->where('started_at', '>=', $monthStart)->count(),
            ]),
            'month' => [
                'calls' => (clone $month)->count(),
                'minutes' => (int) ceil(((clone $month)->sum('duration')) / 60),
                'cost' => round((float) (clone $month)->sum('price'), 2),
                'currency' => (clone $month)->whereNotNull('price_unit')->value('price_unit') ?: 'USD',
            ],
            'webhookUrl' => route('webhooks.voice', $s->webhook_token),
        ]);
    }

    public function update(Request $request)
    {
        $validated = $request->validate([
            'is_enabled' => ['required', 'boolean'],
            'account_sid' => ['nullable', 'string', 'regex:/^AC[0-9a-fA-F]{32}$/'],
            'auth_token' => ['nullable', 'string', 'min:16', 'max:128'],
            'inbound_mode' => ['required', 'in:forward,message'],
            'forward_to' => ['nullable', 'required_if:inbound_mode,forward', 'string', 'regex:/^\+[1-9]\d{6,14}$/'],
            'ring_seconds' => ['required', 'integer', 'min:5', 'max:60'],
            'greeting' => ['nullable', 'string', 'max:500'],
            'unavailable_message' => ['nullable', 'string', 'max:500'],
            'rates' => ['nullable', 'array'],
            'rates.currency' => ['nullable', 'string', 'max:8'],
            'rates.number_monthly' => ['nullable', 'numeric', 'min:0', 'max:1000'],
            'rates.inbound_per_min' => ['nullable', 'numeric', 'min:0', 'max:10'],
            'rates.outbound_per_min' => ['nullable', 'numeric', 'min:0', 'max:10'],
            'rates.browser_per_min' => ['nullable', 'numeric', 'min:0', 'max:10'],
            'rates.recording_per_min' => ['nullable', 'numeric', 'min:0', 'max:10'],
        ], [
            'account_sid.regex' => 'El Account SID empieza con «AC» y tiene 34 caracteres.',
            'forward_to.regex' => 'Escribe el número con código de país, por ejemplo +51987654321.',
            'forward_to.required_if' => 'Escribe el número al que se desvían las llamadas.',
        ]);

        $settings = TelephonySetting::current();

        if (blank($validated['auth_token'] ?? null)) {
            unset($validated['auth_token']);
        }

        $newSid = $validated['account_sid'] ?? null;
        if ($settings->account_sid && $newSid !== $settings->account_sid && TelephonyNumber::exists()) {
            return back()->withErrors(['account_sid' => 'Desconecta los números antes de cambiar de cuenta de Twilio.']);
        }

        $credentialsChanged = $newSid !== $settings->account_sid || isset($validated['auth_token']);
        $settings->fill($validated);

        if ($settings->is_enabled && ! $settings->hasCredentials()) {
            return back()->withErrors(['account_sid' => 'Para activar la telefonía faltan el Account SID y el Auth Token.']);
        }

        if ($credentialsChanged && $settings->hasCredentials()) {
            try {
                $account = (new TwilioClient($settings->account_sid, $settings->auth_token))->account();
            } catch (TwilioException $e) {
                return back()->withErrors(['auth_token' => 'Twilio rechazó las credenciales: '.$e->getMessage()]);
            }
            $settings->account_name = mb_substr((string) ($account['friendly_name'] ?? ''), 0, 191) ?: null;
            $settings->last_verified_at = now();
            $settings->last_error = null;
        }

        $settings->save();

        $changes = Audit::diff($settings);
        unset($changes['auth_token']);
        Audit::log('telephony.updated', $settings, $changes);

        return back()->with('success', 'Telefonía actualizada.');
    }

    public function test()
    {
        $settings = TelephonySetting::current();

        try {
            $account = TwilioClient::fromSettings($settings)->account();
        } catch (TwilioException $e) {
            $settings->update(['last_error' => $e->getMessage()]);

            return back()->with('error', 'Twilio respondió: '.$e->getMessage());
        }

        $settings->update([
            'account_name' => mb_substr((string) ($account['friendly_name'] ?? ''), 0, 191) ?: $settings->account_name,
            'last_verified_at' => now(),
            'last_error' => null,
        ]);

        $status = ($account['type'] ?? '') === 'Trial' ? ' (cuenta de prueba)' : '';

        return back()->with('success', 'Conexión correcta con «'.($account['friendly_name'] ?? 'Twilio').'»'.$status.'.');
    }

    /** Números de la cuenta de Twilio del cliente, para elegir cuáles conectar. */
    public function available()
    {
        $settings = TelephonySetting::current();
        $ours = route('webhooks.voice', $settings->webhook_token);

        try {
            $numbers = TwilioClient::fromSettings($settings)->incomingNumbers();
        } catch (TwilioException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        $connected = TelephonyNumber::pluck('provider_sid')->all();

        return response()->json([
            'numbers' => collect($numbers)->map(fn ($n) => [
                'sid' => $n['sid'] ?? null,
                'phone_number' => $n['phone_number'] ?? null,
                'friendly_name' => $n['friendly_name'] ?? null,
                'voice' => (bool) ($n['capabilities']['voice'] ?? true),
                'connected' => in_array($n['sid'] ?? null, $connected, true),
                // Ya tiene otro destino configurado (otra app o un TwiML): se avisa antes de reemplazarlo.
                'in_use' => filled($n['voice_url'] ?? null) && ($n['voice_url'] ?? null) !== $ours,
                'voice_url' => $n['voice_url'] ?? null,
            ])->filter(fn ($n) => $n['sid'])->values(),
        ]);
    }

    public function connect(Request $request)
    {
        $data = $request->validate(['sid' => ['required', 'string', 'regex:/^PN[0-9a-fA-F]{32}$/']]);
        $settings = TelephonySetting::current();

        try {
            $client = TwilioClient::fromSettings($settings);
            $current = $client->incomingNumber($data['sid']);
            $client->updateIncomingNumber($data['sid'], $this->webhookFields($settings));
        } catch (TwilioException $e) {
            return back()->with('error', 'No se pudo configurar el número en Twilio: '.$e->getMessage());
        }

        $existing = TelephonyNumber::where('provider_sid', $data['sid'])->first();
        $number = TelephonyNumber::updateOrCreate(['provider_sid' => $data['sid']], [
            'provider' => 'twilio',
            'phone_number' => (string) ($current['phone_number'] ?? ''),
            'friendly_name' => $current['friendly_name'] ?? null,
            // Si ya estaba conectado, se conserva lo que tenía antes de nosotros.
            'previous_voice_url' => $existing ? $existing->previous_voice_url : ($current['voice_url'] ?? null),
            'previous_voice_method' => $existing ? $existing->previous_voice_method : ($current['voice_method'] ?? null),
            'previous_status_callback' => $existing ? $existing->previous_status_callback : ($current['status_callback'] ?? null),
            'is_active' => true,
            'configured_at' => now(),
            'last_error' => null,
        ]);

        Audit::log('telephony.number_connected', $number, ['phone_number' => $number->phone_number]);

        return back()->with('success', "Listo: las llamadas a {$number->phone_number} ahora entran al CRM.");
    }

    public function disconnect(TelephonyNumber $number)
    {
        $settings = TelephonySetting::current();

        try {
            TwilioClient::fromSettings($settings)->updateIncomingNumber($number->provider_sid, [
                'VoiceUrl' => $number->previous_voice_url ?? '',
                'VoiceMethod' => $number->previous_voice_method ?: 'POST',
                'StatusCallback' => $number->previous_status_callback ?? '',
            ]);
        } catch (TwilioException $e) {
            // Si el número ya no existe en Twilio, se quita igual de nuestro lado.
            if ($e->getCode() !== 404) {
                return back()->with('error', 'Twilio no dejó desconectar el número: '.$e->getMessage());
            }
        }

        Audit::log('telephony.number_disconnected', $number, ['phone_number' => $number->phone_number]);
        $number->delete();

        return back()->with('success', 'Número desconectado. Quedó como estaba antes en Twilio.');
    }

    /** Nueva URL secreta: se vuelve a configurar en todos los números conectados. */
    public function rotateWebhook()
    {
        $settings = TelephonySetting::current();
        $settings->update(['webhook_token' => Str::random(48)]);
        $failed = $this->reconfigureAll($settings);

        Audit::log('telephony.webhook_rotated');

        return $failed
            ? back()->with('error', 'Se generó la URL nueva, pero no se pudo actualizar: '.implode(', ', $failed).'. Vuelve a conectarlos.')
            : back()->with('success', 'URL nueva generada y actualizada en tus números.');
    }

    /** @return array<int, string> números que fallaron */
    private function reconfigureAll(TelephonySetting $settings): array
    {
        $failed = [];
        foreach (TelephonyNumber::all() as $number) {
            try {
                TwilioClient::fromSettings($settings)->updateIncomingNumber($number->provider_sid, $this->webhookFields($settings));
                $number->update(['configured_at' => now(), 'last_error' => null]);
            } catch (TwilioException $e) {
                $number->update(['last_error' => $e->getMessage()]);
                $failed[] = $number->phone_number;
            }
        }

        return $failed;
    }

    private function webhookFields(TelephonySetting $settings): array
    {
        return [
            'VoiceUrl' => route('webhooks.voice', $settings->webhook_token),
            'VoiceMethod' => 'POST',
            'StatusCallback' => route('webhooks.voice.status', $settings->webhook_token),
            'StatusCallbackMethod' => 'POST',
        ];
    }
}
