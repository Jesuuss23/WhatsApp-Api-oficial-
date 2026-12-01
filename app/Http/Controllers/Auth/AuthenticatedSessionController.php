<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\LoginRequest;
use App\Services\Auth\Devices;
use App\Services\Auth\IpGuard;
use App\Support\Audit;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class AuthenticatedSessionController extends Controller
{
    /**
     * Display the login view.
     */
    public function create(): Response
    {
        return Inertia::render('Auth/Login', [
            'canResetPassword' => Route::has('password.request'),
            'status' => session('status'),
        ]);
    }

    /**
     * Handle an incoming authentication request.
     */
    public function store(LoginRequest $request, Devices $devices, IpGuard $ips): RedirectResponse
    {
        $request->authenticate();
        $user = Auth::user();

        // El Superadministrador solo entra desde sus redes permitidas.
        if ($ips->blocks($user, $request)) {
            Auth::guard('web')->logout();
            Audit::log('security.ip_blocked', $user, ['ip' => $request->ip()]);

            throw ValidationException::withMessages(['email' => 'Tu cuenta solo puede entrar desde las redes autorizadas (oficina o VPN).']);
        }

        // Con segundo factor: la sesión no queda abierta hasta ingresar el código,
        // salvo en un dispositivo de confianza.
        $device = $devices->current($request, $user);
        if ($user->hasTwoFactor() && ! $device?->isTrusted()) {
            Auth::guard('web')->logout();
            $request->session()->regenerate();
            $request->session()->put([
                'login.2fa.id' => $user->id,
                'login.2fa.remember' => $request->boolean('remember'),
                'login.2fa.expires' => time() + 300,
            ]);

            return redirect()->route('two-factor.challenge');
        }

        $request->session()->regenerate();
        $devices->signIn($request, $user, $device);

        return redirect()->intended(route('dashboard', absolute: false));
    }

    /**
     * Destroy an authenticated session.
     */
    public function destroy(Request $request): RedirectResponse
    {
        Auth::guard('web')->logout();

        $request->session()->invalidate();

        $request->session()->regenerateToken();

        return redirect('/');
    }
}
