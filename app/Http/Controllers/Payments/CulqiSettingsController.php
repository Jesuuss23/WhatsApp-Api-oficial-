<?php

namespace App\Http\Controllers\Payments;

use App\Http\Controllers\Controller;
use App\Models\CulqiSetting;
use App\Services\Payments\CulqiClient;
use App\Services\Payments\CulqiException;
use App\Support\Audit;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Inertia\Inertia;

class CulqiSettingsController extends Controller
{
    public function edit()
    {
        $s = CulqiSetting::current();

        return Inertia::render('Settings/Culqi', [
            'settings' => [
                'is_enabled' => $s->is_enabled,
                'mode' => $s->mode,
                'public_key_test' => $s->public_key_test,
                'public_key_live' => $s->public_key_live,
                'secret_key_test_masked' => CulqiSetting::mask($s->secret_key_test),
                'secret_key_live_masked' => CulqiSetting::mask($s->secret_key_live),
                'rsa_id' => $s->rsa_id,
                'has_rsa_public_key' => filled($s->rsa_public_key),
                'enabled_methods' => $s->enabled_methods ?: [],
                'link_expiration_hours' => $s->link_expiration_hours,
                'last_verified_at' => $s->last_verified_at?->timezone('America/Lima')->format('d/m/Y H:i'),
                'last_error' => $s->last_error,
                'last_webhook_at' => $s->last_webhook_at?->timezone('America/Lima')->format('d/m/Y H:i'),
                'ready' => $s->isReady(),
            ],
            'methods' => CulqiSetting::METHODS,
            'webhookUrl' => route('webhooks.culqi', $s->webhook_token),
        ]);
    }

    public function update(Request $request)
    {
        $validated = $request->validate([
            'is_enabled' => ['required', 'boolean'],
            'mode' => ['required', 'in:test,live'],
            'public_key_test' => ['nullable', 'string', 'max:120', 'starts_with:pk_test_'],
            'public_key_live' => ['nullable', 'string', 'max:120', 'starts_with:pk_live_'],
            'secret_key_test' => ['nullable', 'string', 'max:120', 'starts_with:sk_test_'],
            'secret_key_live' => ['nullable', 'string', 'max:120', 'starts_with:sk_live_'],
            'rsa_id' => ['nullable', 'string', 'max:120'],
            'rsa_public_key' => ['nullable', 'string', 'max:4000'],
            'enabled_methods' => ['required', 'array', 'min:1'],
            'enabled_methods.*' => ['in:'.implode(',', array_keys(CulqiSetting::METHODS))],
            'link_expiration_hours' => ['required', 'integer', 'min:1', 'max:168'],
        ]);

        // Secretos en blanco: se conserva lo guardado.
        foreach (['secret_key_test', 'secret_key_live', 'rsa_public_key'] as $secret) {
            if (blank($validated[$secret] ?? null)) {
                unset($validated[$secret]);
            }
        }

        $settings = CulqiSetting::current();
        $settings->fill($validated);

        if ($settings->is_enabled && (blank($settings->publicKey()) || blank($settings->secretKey()))) {
            return back()->withErrors(['mode' => 'Para activar Culqi en modo '.($settings->mode === 'live' ? 'producción' : 'prueba').' faltan la llave pública y la secreta de ese modo.']);
        }

        $settings->save();

        $changes = Audit::diff($settings);
        unset($changes['secret_key_test'], $changes['secret_key_live']);
        Audit::log('culqi.updated', $settings, $changes);

        return back()->with('success', 'Pasarela Culqi actualizada.');
    }

    public function test()
    {
        $settings = CulqiSetting::current();

        try {
            (new CulqiClient($settings))->ping();
        } catch (CulqiException $e) {
            $settings->update(['last_error' => $e->getMessage()]);

            return back()->with('error', 'Culqi rechazó la llave secreta: '.$e->getMessage());
        }

        $settings->update(['last_verified_at' => now(), 'last_error' => null]);

        return back()->with('success', 'Llaves válidas en modo '.($settings->mode === 'live' ? 'producción' : 'prueba').'.');
    }

    public function rotateWebhook()
    {
        CulqiSetting::current()->update(['webhook_token' => Str::random(48)]);
        Audit::log('culqi.webhook_rotated');

        return back()->with('success', 'Se generó una nueva URL de webhook. Actualízala en CulqiPanel.');
    }
}
