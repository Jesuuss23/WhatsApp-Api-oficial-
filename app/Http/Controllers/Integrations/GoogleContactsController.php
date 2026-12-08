<?php

namespace App\Http\Controllers\Integrations;

use App\Http\Controllers\Controller;
use App\Jobs\GoogleContactsInitialSyncJob;
use App\Jobs\PullGoogleContactsJob;
use App\Models\Contact;
use App\Models\GoogleContactsSetting;
use App\Services\Google\GoogleContactsSync;
use App\Support\Audit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Inertia\Inertia;
use Laravel\Socialite\Facades\Socialite;

/**
 * Configuración → Google Contacts (solo Superadministrador). Se conecta una
 * cuenta de Google de la empresa y los contactos de WhatsApp API quedan en su
 * Google Contacts, en el grupo «CRM WhatsApp».
 */
class GoogleContactsController extends Controller
{
    public const SCOPE = 'https://www.googleapis.com/auth/contacts';

    public function edit()
    {
        $s = GoogleContactsSetting::current();

        return Inertia::render('Settings/GoogleContacts', [
            'settings' => [
                'app_configured' => GoogleContactsSetting::appConfigured(),
                'connected' => $s->isConnected(),
                'is_enabled' => $s->is_enabled,
                'account_email' => $s->account_email,
                'connected_at' => $s->connected_at?->toIso8601String(),
                'last_push_at' => $s->last_push_at?->toIso8601String(),
                'last_pull_at' => $s->last_pull_at?->toIso8601String(),
                'initial_sync_started_at' => $s->initial_sync_started_at?->toIso8601String(),
                'initial_sync_finished_at' => $s->initial_sync_finished_at?->toIso8601String(),
                'last_error' => $s->last_error,
                'last_error_at' => $s->last_error_at?->toIso8601String(),
                'group_name' => GoogleContactsSetting::GROUP_NAME,
                'redirect_uri' => route('settings.google-contacts.callback'),
            ],
            'stats' => [
                'eligible' => GoogleContactsSync::eligible()->count(),
                'synced' => GoogleContactsSync::eligible()->whereNotNull('google_resource_name')->count(),
                'failed' => GoogleContactsSync::eligible()->whereNull('google_resource_name')->whereNotNull('google_error')->count(),
            ],
        ]);
    }

    public function connect()
    {
        abort_unless(GoogleContactsSetting::appConfigured(), 404);

        return $this->driver()
            ->scopes(['openid', 'email', self::SCOPE])
            // offline + consent: Google entrega el refresh token para trabajar sin el usuario.
            ->with(['access_type' => 'offline', 'prompt' => 'consent', 'include_granted_scopes' => 'true'])
            ->redirect();
    }

    public function callback(Request $request)
    {
        abort_unless(GoogleContactsSetting::appConfigured(), 404);

        if ($request->filled('error')) {
            return $this->back('error', 'Cancelaste la conexión con Google.');
        }

        try {
            $google = $this->driver()->user();
        } catch (\Throwable $e) {
            return $this->back('error', 'No se pudo completar la conexión con Google. Inténtalo de nuevo.');
        }

        $scopes = (array) ($google->approvedScopes ?? []);
        if ($scopes && ! in_array(self::SCOPE, $scopes, true)) {
            return $this->back('error', 'Google no dio permiso sobre los contactos. Vuelve a conectar y marca la casilla de Contactos.');
        }
        if (blank($google->refreshToken)) {
            return $this->back('error', 'Google no entregó el permiso permanente. Quita el acceso de la app en tu cuenta de Google y vuelve a conectar.');
        }

        $s = GoogleContactsSetting::current();
        $email = strtolower((string) $google->getEmail());

        // Otra cuenta de Google: los contactos se subirán de nuevo a la cuenta nueva.
        if ($s->account_email && $s->account_email !== $email) {
            Contact::whereNotNull('google_resource_name')->orWhereNotNull('google_error')
                ->update(['google_resource_name' => null, 'google_etag' => null, 'google_synced_at' => null, 'google_error' => null]);
            $s->forceFill(['group_resource_name' => null, 'sync_token' => null, 'initial_sync_finished_at' => null]);
        }

        $s->forceFill([
            'account_email' => $email,
            'refresh_token' => $google->refreshToken,
            'access_token' => $google->token,
            'access_token_expires_at' => now()->addSeconds((int) ($google->expiresIn ?: 3600)),
            'connected_at' => now(),
            'last_error' => null,
            'last_error_at' => null,
        ])->save();

        Audit::log('google_contacts.connected', null, ['email' => $email]);

        return $this->back('success', 'Cuenta de Google conectada. Activa la sincronización para subir los contactos.');
    }

    public function update(Request $request)
    {
        $data = $request->validate(['is_enabled' => 'required|boolean']);
        $s = GoogleContactsSetting::current();

        if ($data['is_enabled'] && ! $s->isConnected()) {
            return back()->with('error', 'Primero conecta la cuenta de Google.');
        }

        $s->forceFill(['is_enabled' => $data['is_enabled']])->save();
        Audit::log($data['is_enabled'] ? 'google_contacts.enabled' : 'google_contacts.disabled');

        if ($data['is_enabled']) {
            $this->startSync($s);

            return back()->with('success', 'Sincronización activada. Los contactos se están subiendo a Google.');
        }

        return back()->with('success', 'Sincronización pausada.');
    }

    /** Sube lo que falte (incluidos los que fallaron) y trae los cambios de Google. */
    public function sync()
    {
        $s = GoogleContactsSetting::current();
        if (! $s->isActive()) {
            return back()->with('error', 'Conecta la cuenta y activa la sincronización.');
        }

        GoogleContactsSync::eligible()->whereNull('google_resource_name')->whereNotNull('google_error')->update(['google_error' => null]);
        $this->startSync($s);
        PullGoogleContactsJob::dispatch();

        return back()->with('success', 'Sincronizando. Puede tardar unos minutos si hay muchos contactos.');
    }

    public function disconnect()
    {
        $s = GoogleContactsSetting::current();
        if ($s->refresh_token) {
            // Se revoca en Google; si falla, igual se borra de aquí.
            rescue(fn () => Http::asForm()->timeout(10)->post('https://oauth2.googleapis.com/revoke', ['token' => $s->refresh_token]), null, false);
        }

        // Se recuerda el correo: si se vuelve a conectar la misma cuenta, no se duplican los contactos.
        $s->forceFill([
            'is_enabled' => false,
            'refresh_token' => null,
            'access_token' => null,
            'access_token_expires_at' => null,
            'sync_token' => null,
        ])->save();
        Audit::log('google_contacts.disconnected');

        return back()->with('success', 'Cuenta de Google desconectada. Los contactos que ya estaban en Google se quedan allí.');
    }

    private function startSync(GoogleContactsSetting $s): void
    {
        $s->forceFill(['initial_sync_started_at' => now(), 'initial_sync_finished_at' => null])->save();
        GoogleContactsInitialSyncJob::dispatch();
    }

    private function driver()
    {
        return Socialite::driver('google')->redirectUrl(route('settings.google-contacts.callback'));
    }

    private function back(string $type, string $message)
    {
        return redirect()->route('settings.google-contacts.edit')->with($type, $message);
    }
}
