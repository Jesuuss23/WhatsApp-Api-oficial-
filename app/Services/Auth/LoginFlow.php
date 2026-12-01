<?php

namespace App\Services\Auth;

use App\Models\User;
use App\Support\Audit;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

/**
 * Lo que pasa después de comprobar quién es (contraseña o Google): redes del
 * Superadministrador, código del celular salvo en un dispositivo de
 * confianza, y registro del dispositivo.
 */
class LoginFlow
{
    public const BLOCKED_NETWORK = 'Tu cuenta solo puede entrar desde las redes autorizadas (oficina o VPN).';

    public function __construct(private Devices $devices, private IpGuard $ips) {}

    public function ensureAllowed(Request $request, User $user, string $field = 'email'): void
    {
        if (! $user->activo) {
            throw ValidationException::withMessages([$field => 'Tu usuario está desactivado. Contacta al administrador.']);
        }
        if ($this->ips->blocks($user, $request)) {
            Audit::log('security.ip_blocked', $user, ['ip' => $request->ip()]);

            throw ValidationException::withMessages([$field => self::BLOCKED_NETWORK]);
        }
    }

    public function complete(Request $request, User $user, bool $remember = false): RedirectResponse
    {
        $this->ensureAllowed($request, $user);

        // Con segundo factor: la sesión no queda abierta hasta ingresar el código,
        // salvo en un dispositivo de confianza.
        $device = $this->devices->current($request, $user);
        if ($user->hasTwoFactor() && ! $device?->isTrusted()) {
            Auth::guard('web')->logout();
            $request->session()->regenerate();
            $request->session()->put([
                'login.2fa.id' => $user->id,
                'login.2fa.remember' => $remember,
                'login.2fa.expires' => time() + 300,
            ]);

            return redirect()->route('two-factor.challenge');
        }

        Auth::guard('web')->login($user, $remember);
        $request->session()->regenerate();
        $this->devices->signIn($request, $user, $device);

        return redirect()->intended(route('dashboard', absolute: false));
    }
}
