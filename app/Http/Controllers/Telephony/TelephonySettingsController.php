<?php

namespace App\Http\Controllers\Telephony;

use App\Http\Controllers\Controller;
use App\Models\Call;
use App\Models\TelephonyNumber;
use App\Models\TelephonySetting;
use App\Services\Telephony\TelephonyException;
use App\Services\Telephony\TelephonyProviders;
use App\Support\Audit;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Inertia\Inertia;

/**
 * Integraciones → Telefonía. El cliente elige su proveedor (Twilio o Telnyx),
 * pega las credenciales de su cuenta, elige sus números y el sistema los
 * configura para que las llamadas entren al CRM. Solo el Superadministrador
 * (permiso telephony.manage).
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
                'auth_token_masked' => self::mask($s->auth_token),
                'telnyx_api_key_masked' => self::mask($s->telnyx_api_key),
                'has_telnyx_public_key' => filled($s->telnyx_public_key),
                'account_name' => $s->account_name,
                'inbound_mode' => $s->inbound_mode,
                'forward_to' => $s->forward_to,
                'ring_seconds' => $s->ring_seconds,
                'greeting' => $s->greeting,
                'unavailable_message' => $s->unavailable_message,
                'rates' => $s->effectiveRates(),
                'business_hours_enabled' => $s->business_hours_enabled,
                'business_hours' => $s->business_hours ?? TelephonySetting::DEFAULT_HOURS,
                'after_hours_message' => $s->after_hours_message,
                'queue_enabled' => $s->queue_enabled,
                'queue_max_wait' => $s->queue_max_wait,
                'hold_music_url' => $s->hold_music_url,
                'hold_message' => $s->hold_message,
                'voicemail_enabled' => $s->voicemail_enabled,
                'voicemail_message' => $s->voicemail_message,
                'is_open' => $s->isOpen(),
                'record_calls' => $s->record_calls,
                'recording_notice' => $s->recording_notice,
                'recording_notice_text' => $s->recording_notice_text,
                'recording_delete_remote' => $s->recording_delete_remote,
                'recording_retention_days' => $s->recording_retention_days,
                'recording_transcribe' => $s->recording_transcribe,
                'recording_summarize' => $s->recording_summarize,
                'has_transcription_key' => filled(\App\Models\AiSetting::current()->resolvedTranscriptionKey()),
                'has_ai' => filled(\App\Models\AiSetting::current()->resolvedApiKey()),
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
                'after_hours_message' => TelephonySetting::DEFAULT_AFTER_HOURS,
                'hold_message' => TelephonySetting::DEFAULT_HOLD,
                'hold_music_url' => TelephonySetting::DEFAULT_HOLD_MUSIC,
                'voicemail_message' => TelephonySetting::DEFAULT_VOICEMAIL,
                'recording_notice_text' => TelephonySetting::DEFAULT_RECORDING_NOTICE,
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
            'providers' => TelephonyProviders::NAMES,
        ]);
    }

    public function update(Request $request)
    {
        $validated = $request->validate([
            'is_enabled' => ['required', 'boolean'],
            'provider' => ['required', 'in:'.implode(',', array_keys(TelephonyProviders::NAMES))],
            'telnyx_api_key' => ['nullable', 'string', 'starts_with:KEY', 'max:200'],
            'telnyx_public_key' => ['nullable', 'string', 'max:200', function ($attr, $value, $fail) {
                $raw = base64_decode((string) $value, true);
                if ($raw === false || strlen($raw) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
                    $fail('La Public Key de Telnyx no es válida: cópiala tal cual del portal (Keys & Credentials → Public Key).');
                }
            }],
            'account_sid' => ['nullable', 'string', 'regex:/^AC[0-9a-fA-F]{32}$/'],
            'auth_token' => ['nullable', 'string', 'min:16', 'max:128'],
            'inbound_mode' => ['required', 'in:browser,forward,message'],
            'forward_to' => ['nullable', 'required_if:inbound_mode,forward', 'string', 'regex:/^\+[1-9]\d{6,14}$/'],
            'ring_seconds' => ['required', 'integer', 'min:5', 'max:60'],
            'greeting' => ['nullable', 'string', 'max:500'],
            'unavailable_message' => ['nullable', 'string', 'max:500'],
            'business_hours_enabled' => ['sometimes', 'boolean'],
            'business_hours' => ['nullable', 'array'],
            'business_hours.*' => ['array', 'max:3'],
            'business_hours.*.*.open' => ['required', 'date_format:H:i'],
            'business_hours.*.*.close' => ['required', 'date_format:H:i'],
            'after_hours_message' => ['nullable', 'string', 'max:500'],
            'queue_enabled' => ['sometimes', 'boolean'],
            'queue_max_wait' => ['sometimes', 'integer', 'min:15', 'max:1800'],
            'hold_music_url' => ['nullable', 'url:https,http', 'max:500'],
            'hold_message' => ['nullable', 'string', 'max:500'],
            'voicemail_enabled' => ['sometimes', 'boolean'],
            'voicemail_message' => ['nullable', 'string', 'max:500'],
            'record_calls' => ['sometimes', 'boolean'],
            'recording_notice' => ['sometimes', 'boolean'],
            'recording_notice_text' => ['nullable', 'string', 'max:300'],
            'recording_delete_remote' => ['sometimes', 'boolean'],
            'recording_retention_days' => ['nullable', 'integer', 'min:1', 'max:3650'],
            'recording_transcribe' => ['sometimes', 'boolean'],
            'recording_summarize' => ['sometimes', 'boolean'],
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
            'telnyx_api_key.starts_with' => 'La API Key de Telnyx empieza con «KEY».',
        ]);

        foreach ($validated['business_hours'] ?? [] as $day => $ranges) {
            if (! in_array((int) $day, range(1, 7), true)) {
                return back()->withErrors(['business_hours' => 'Día de la semana no válido.']);
            }
            foreach ($ranges as $range) {
                if ($range['open'] >= $range['close']) {
                    return back()->withErrors(['business_hours' => 'En el horario, la hora de cierre debe ser después de la de apertura.']);
                }
            }
        }
        if (isset($validated['business_hours'])) {
            // Se guardan los 7 días (los que no vienen, cerrados).
            $validated['business_hours'] = collect(range(1, 7))->mapWithKeys(fn ($d) => [(string) $d => array_values($validated['business_hours'][$d] ?? $validated['business_hours'][(string) $d] ?? [])])->all();
        }

        $settings = TelephonySetting::current();

        // Secretos en blanco: se conserva lo guardado.
        foreach (['auth_token', 'telnyx_api_key', 'telnyx_public_key'] as $secret) {
            if (blank($validated[$secret] ?? null)) {
                unset($validated[$secret]);
            }
        }

        $hasNumbers = TelephonyNumber::exists();
        if ($hasNumbers && $validated['provider'] !== $settings->provider) {
            return back()->withErrors(['provider' => 'Desconecta los números antes de cambiar de proveedor.']);
        }

        $newSid = $validated['account_sid'] ?? null;
        if ($validated['provider'] === 'twilio' && $settings->account_sid && $newSid !== $settings->account_sid && $hasNumbers) {
            return back()->withErrors(['account_sid' => 'Desconecta los números antes de cambiar de cuenta de Twilio.']);
        }
        if ($validated['provider'] === 'telnyx' && isset($validated['telnyx_api_key']) && $settings->telnyx_api_key
            && $validated['telnyx_api_key'] !== $settings->telnyx_api_key && $hasNumbers) {
            return back()->withErrors(['telnyx_api_key' => 'Desconecta los números antes de cambiar de cuenta de Telnyx.']);
        }

        $before = [$settings->provider, $settings->account_sid, $settings->auth_token, $settings->telnyx_api_key];
        $oldSid = $settings->account_sid;
        $oldTelnyxKey = $settings->telnyx_api_key;
        $settings->fill($validated);
        $credentialsChanged = $before !== [$settings->provider, $settings->account_sid, $settings->auth_token, $settings->telnyx_api_key];

        $providerName = TelephonyProviders::NAMES[$settings->provider];
        if ($settings->is_enabled && ! $settings->hasCredentials()) {
            $field = $settings->provider === 'telnyx' ? 'telnyx_api_key' : 'account_sid';
            $needs = $settings->provider === 'telnyx' ? 'la API Key y la Public Key' : 'el Account SID y el Auth Token';

            return back()->withErrors([$field => "Para activar la telefonía con {$providerName} faltan {$needs}."]);
        }

        if ($credentialsChanged && $settings->hasCredentials()) {
            try {
                $account = TelephonyProviders::make($settings)->verify();
            } catch (TelephonyException $e) {
                $field = $settings->provider === 'telnyx' ? 'telnyx_api_key' : 'auth_token';

                return back()->withErrors([$field => "{$providerName} rechazó las credenciales: ".$e->getMessage()]);
            }
            $settings->account_name = $account['name'];
            // Otra cuenta: lo que se creó en la anterior (API Key, conexión, credenciales) ya no sirve.
            if ($settings->account_sid !== $oldSid) {
                $settings->forceFill(['twilio_api_key_sid' => null, 'twilio_api_key_secret' => null]);
            }
            if ($settings->telnyx_api_key !== $oldTelnyxKey) {
                $settings->forceFill(['telnyx_credential_connection_id' => null, 'telnyx_texml_app_id' => null]);
                \App\Models\TelephonyAgent::query()->update(['credential_id' => null, 'sip_username' => null]);
            }
            $settings->last_verified_at = now();
            $settings->last_error = null;
        }

        $settings->save();

        $changes = Audit::diff($settings);
        unset($changes['auth_token'], $changes['telnyx_api_key'], $changes['telnyx_public_key']);
        Audit::log('telephony.updated', $settings, $changes);

        return back()->with('success', 'Telefonía actualizada.');
    }

    public function test()
    {
        $settings = TelephonySetting::current();
        $providerName = TelephonyProviders::NAMES[$settings->provider] ?? 'el proveedor';

        try {
            $account = TelephonyProviders::make($settings)->verify();
        } catch (TelephonyException $e) {
            $settings->update(['last_error' => $e->getMessage()]);

            return back()->with('error', "{$providerName} respondió: ".$e->getMessage());
        }

        $settings->update([
            'account_name' => $account['name'] ?: $settings->account_name,
            'last_verified_at' => now(),
            'last_error' => null,
        ]);

        $who = $account['name'] ? '«'.$account['name'].'»' : $providerName;

        return back()->with('success', "Conexión correcta con {$who}".($account['detail'] ? " ({$account['detail']})" : '').'.');
    }

    /** Números de la cuenta del cliente en su proveedor, para elegir cuáles conectar. */
    public function available()
    {
        $settings = TelephonySetting::current();
        $ours = route('webhooks.voice', $settings->webhook_token);

        try {
            $numbers = TelephonyProviders::make($settings)->listNumbers();
        } catch (TelephonyException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        $connected = TelephonyNumber::pluck('provider_sid')->all();

        return response()->json([
            'numbers' => collect($numbers)->map(fn ($n) => [
                'sid' => $n['sid'],
                'phone_number' => $n['phone_number'],
                'friendly_name' => $n['friendly_name'],
                'voice' => $n['voice'],
                'connected' => in_array($n['sid'], $connected, true),
                // Ya tiene otro destino configurado (otra app o conexión): se avisa antes de reemplazarlo.
                'in_use' => filled($n['current']) && $n['current'] !== $ours,
                'voice_url' => $n['current'],
            ])->values(),
        ]);
    }

    public function connect(Request $request)
    {
        $settings = TelephonySetting::current();
        $data = $request->validate(['sid' => ['required', 'string', $settings->provider === 'telnyx'
            ? 'regex:/^\d{4,32}$/'
            : 'regex:/^PN[0-9a-fA-F]{32}$/']]);
        $providerName = TelephonyProviders::NAMES[$settings->provider];

        try {
            $result = TelephonyProviders::make($settings)->connectNumber($data['sid'], $this->webhooks($settings));
        } catch (TelephonyException $e) {
            return back()->with('error', "No se pudo configurar el número en {$providerName}: ".$e->getMessage());
        }

        $existing = TelephonyNumber::where('provider_sid', $data['sid'])->first();
        $number = TelephonyNumber::updateOrCreate(['provider_sid' => $data['sid']], array_merge([
            'provider' => $settings->provider,
            'phone_number' => $result['phone_number'],
            'friendly_name' => $result['friendly_name'],
            'is_active' => true,
            'configured_at' => now(),
            'last_error' => null,
        ], $existing ? [] : $result['previous'])); // si ya estaba conectado, se conserva lo de antes

        Audit::log('telephony.number_connected', $number, ['phone_number' => $number->phone_number, 'provider' => $number->provider]);

        return back()->with('success', "Listo: las llamadas a {$number->phone_number} ahora entran al CRM.");
    }

    public function disconnect(TelephonyNumber $number)
    {
        $settings = TelephonySetting::current();
        $providerName = TelephonyProviders::NAMES[$number->provider] ?? 'el proveedor';

        try {
            TelephonyProviders::make($settings, $number->provider)->disconnectNumber($number);
        } catch (TelephonyException $e) {
            return back()->with('error', "{$providerName} no dejó desconectar el número: ".$e->getMessage());
        }

        Audit::log('telephony.number_disconnected', $number, ['phone_number' => $number->phone_number]);
        $number->delete();

        return back()->with('success', "Número desconectado. Quedó como estaba antes en {$providerName}.");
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
        $numbers = TelephonyNumber::all();
        if ($numbers->isEmpty()) {
            return [];
        }

        try {
            return TelephonyProviders::make($settings)->refreshWebhooks($numbers, $this->webhooks($settings));
        } catch (TelephonyException) {
            return $numbers->pluck('phone_number')->all();
        }
    }

    private function webhooks(TelephonySetting $settings): array
    {
        return [
            'voice' => route('webhooks.voice', $settings->webhook_token),
            'status' => route('webhooks.voice.status', $settings->webhook_token),
        ];
    }

    private static function mask(?string $value): ?string
    {
        return $value ? Str::mask($value, '•', 4, max(0, strlen($value) - 8)) : null;
    }
}
