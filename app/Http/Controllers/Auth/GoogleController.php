<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Auth\LoginFlow;
use App\Support\Audit;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Laravel\Socialite\Facades\Socialite;

/**
 * Entrar con Google, solo para usuarios que ya existen (nadie se registra
 * así). Reemplaza la contraseña, no el código del celular.
 */
class GoogleController extends Controller
{
    public function redirect()
    {
        abort_unless(filled(config('services.google.client_id')), 404);

        return Socialite::driver('google')->scopes(['openid', 'email'])->redirect();
    }

    public function callback(Request $request, LoginFlow $flow)
    {
        abort_unless(filled(config('services.google.client_id')), 404);

        try {
            $google = Socialite::driver('google')->user();
        } catch (\Throwable $e) {
            return $this->fail('No se pudo completar el ingreso con Google. Inténtalo de nuevo.');
        }

        $email = strtolower((string) $google->getEmail());
        if ($email === '' || ! ($google->user['email_verified'] ?? $google->user['verified_email'] ?? false)) {
            return $this->fail('Tu cuenta de Google no tiene el correo verificado.');
        }

        $user = User::whereRaw('LOWER(email) = ?', [$email])->first();
        if (! $user) {
            Audit::log('auth.google_unknown', null, ['email' => $email]);

            return $this->fail('Ese correo de Google no tiene usuario en el sistema. Pide al administrador que te cree uno.');
        }

        // Ya vinculado a otra cuenta de Google: no se acepta otra con el mismo correo.
        if ($user->google_id && $user->google_id !== (string) $google->getId()) {
            Audit::log('auth.google_mismatch', $user);

            return $this->fail('Esta cuenta de Google no es la que está vinculada a tu usuario.');
        }

        try {
            $response = $flow->complete($request, $user);
        } catch (ValidationException $e) {
            return $this->fail(collect($e->errors())->flatten()->first());
        }

        if (! $user->google_id) {
            $user->forceFill(['google_id' => (string) $google->getId()])->save();
            Audit::log('auth.google_linked', $user);
        }

        return $response;
    }

    private function fail(string $message)
    {
        return redirect()->route('login')->withErrors(['email' => $message]);
    }
}
