<?php

namespace App\Http\Controllers;

use App\Models\WhatsAppAccount;
use App\Models\WhatsAppWebhookEvent;
use App\Services\WhatsApp\WhatsAppApiException;
use App\Services\WhatsApp\WhatsAppConfig;
use App\Services\WhatsAppService;
use App\Support\Audit;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Inertia\Inertia;

/**
 * Pantalla "Conexión WhatsApp": credenciales de la Cloud API guardadas cifradas.
 */
class WhatsAppSettingsController extends Controller
{
    public function edit()
    {
        $account = WhatsAppAccount::current();
        $verifyTokens = WhatsAppConfig::verifyTokens();

        return Inertia::render('Settings/WhatsApp', [
            'account' => $account ? [
                'name' => $account->name,
                'phone_number_id' => $account->phone_number_id,
                'business_account_id' => $account->business_account_id,
                'app_id' => $account->app_id,
                'graph_version' => $account->graph_version,
                'access_token_masked' => WhatsAppAccount::mask($account->access_token),
                'app_secret_masked' => WhatsAppAccount::mask($account->app_secret),
                'verify_token' => $account->verify_token,
                'display_phone_number' => $account->display_phone_number,
                'verified_name' => $account->verified_name,
                'quality_rating' => $account->quality_rating,
                'messaging_limit' => $account->messaging_limit,
                'last_verified_at' => $account->last_verified_at?->diffForHumans(),
                'last_error' => $account->last_error,
                'last_webhook_at' => $account->last_webhook_at?->diffForHumans(),
            ] : null,
            'lines' => WhatsAppAccount::where('is_default', false)->when($account, fn ($q) => $q->whereKeyNot($account->id))->orderBy('id')->get()
                ->map(fn (WhatsAppAccount $l) => [
                    'id' => $l->id,
                    'name' => $l->name,
                    'phone_number_id' => $l->phone_number_id,
                    'business_account_id' => $l->business_account_id,
                    'own_token' => filled($l->access_token),
                    'own_secret' => filled($l->app_secret),
                    'access_token_masked' => WhatsAppAccount::mask($l->access_token),
                    'display_phone_number' => $l->display_phone_number,
                    'verified_name' => $l->verified_name,
                    'quality_rating' => $l->quality_rating,
                    'is_active' => $l->is_active,
                    'last_verified_at' => $l->last_verified_at?->diffForHumans(),
                    'last_error' => $l->last_error,
                    'last_webhook_at' => $l->last_webhook_at?->diffForHumans(),
                    'open_chats' => \App\Models\Conversation::where('whatsapp_account_id', $l->id)->where('estado', '!=', 'cerrada')->count(),
                ])->values(),
            'usingEnvFallback' => ! $account && WhatsAppConfig::resolve()->isConfigured(),
            'webhookUrl' => url('/webhook/whatsapp'),
            'webhookVerifyToken' => $verifyTokens[0] ?? Str::random(32),
            'webhookStats' => [
                'pending' => WhatsAppWebhookEvent::where('status', 'pending')->count(),
                'failed' => WhatsAppWebhookEvent::where('status', 'failed')->count(),
            ],
            // Por qué un número podría no estar recibiendo: firma de otra app o número no conectado.
            'webhookDiagnostics' => \App\Services\WhatsApp\WebhookDiagnostics::summary(),
        ]);
    }

    public function update(Request $request)
    {
        $account = WhatsAppAccount::current();
        $isNew = $account === null;

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'phone_number_id' => ['required', 'string', 'regex:/^\d{5,30}$/'],
            'business_account_id' => ['required', 'string', 'regex:/^\d{5,30}$/'],
            'app_id' => ['nullable', 'string', 'regex:/^\d{5,30}$/'],
            'graph_version' => ['required', 'string', 'regex:/^v\d{2}\.\d$/'],
            // Los secretos vacíos conservan el valor guardado.
            'access_token' => [$isNew ? 'required' : 'nullable', 'string', 'min:20', 'max:1000'],
            'app_secret' => [$isNew ? 'required' : 'nullable', 'string', 'min:16', 'max:200'],
            'verify_token' => ['required', 'string', 'min:12', 'max:200'],
        ], [
            'phone_number_id.regex' => 'El Phone Number ID son solo números (lo ves en Meta → WhatsApp → Configuración de la API).',
            'business_account_id.regex' => 'El WhatsApp Business Account ID son solo números.',
            'app_id.regex' => 'El App ID son solo números.',
            'graph_version.regex' => 'Formato de versión: v21.0',
        ]);

        $account ??= new WhatsAppAccount(['is_default' => true, 'is_active' => true]);

        foreach (['access_token', 'app_secret'] as $secret) {
            if (blank($validated[$secret] ?? null)) {
                unset($validated[$secret]);
            }
        }

        $account->fill($validated);
        $changedCredentials = $account->isDirty(['phone_number_id', 'access_token', 'business_account_id']);

        if ($changedCredentials) {
            $account->last_verified_at = null;
        }

        $account->save();

        Audit::log($isNew ? 'whatsapp.connected' : 'whatsapp.updated', $account, collect(Audit::diff($account))
            ->except(['access_token', 'app_secret', 'verify_token'])
            ->all());

        return redirect()->route('settings.whatsapp.edit')
            ->with('success', 'Conexión guardada. Usa "Probar conexión" para verificarla.');
    }

    public function test()
    {
        $account = WhatsAppAccount::current();

        if (! $account) {
            return back()->with('error', 'Primero guarda las credenciales.');
        }

        try {
            $info = (new WhatsAppService(WhatsAppConfig::resolve()))->phoneNumberInfo();
        } catch (WhatsAppApiException $e) {
            $account->update(['last_error' => mb_substr($e->getMessage(), 0, 500)]);

            return back()->with('error', 'No se pudo conectar: '.$e->getMessage());
        }

        $account->update([
            'display_phone_number' => $info['display_phone_number'] ?? null,
            'verified_name' => $info['verified_name'] ?? null,
            'quality_rating' => $info['quality_rating'] ?? null,
            'messaging_limit' => $info['messaging_limit_tier'] ?? null,
            'last_verified_at' => now(),
            'last_error' => null,
        ]);

        return back()->with('success', 'Conexión correcta con '.($info['verified_name'] ?? 'WhatsApp').' ('.($info['display_phone_number'] ?? '').').');
    }
}
