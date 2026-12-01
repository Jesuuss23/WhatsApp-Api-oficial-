<?php

namespace App\Http\Middleware;

use App\Models\TrustedDevice;
use App\Services\Auth\Devices;
use App\Services\Auth\IpGuard;
use App\Support\Audit;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * En cada visita: el Superadministrador solo desde sus redes permitidas, y
 * una sesión cuyo dispositivo se revocó se cierra al instante.
 */
class EnsureDeviceIsAllowed
{
    public function __construct(private Devices $devices, private IpGuard $ips) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if (! $user) {
            return $next($request);
        }

        if (! $request->session()->get('emergency_access') && $this->ips->blocks($user, $request)) {
            Audit::log('security.ip_blocked', $user, ['ip' => $request->ip()]);

            return $this->signOut($request, 'Tu cuenta solo puede entrar desde las redes autorizadas (oficina o VPN).');
        }

        $id = $this->devices->sessionDeviceId($request, $user);
        if ($id) {
            $device = TrustedDevice::where('user_id', $user->id)->find($id);
            if (! $device) {
                return $this->signOut($request, 'Se cerró la sesión en este dispositivo.');
            }
            $this->devices->touch($request, $device);
        } elseif ($this->devices->wasRevoked($request, $user)) {
            // Volvió con la cookie «recordarme» desde un dispositivo revocado.
            return $this->signOut($request, 'Se cerró la sesión en este dispositivo.');
        } else {
            // Sesiones abiertas antes de existir el registro de dispositivos.
            $this->devices->signIn($request, $user, $this->devices->current($request, $user));
        }

        return $next($request);
    }

    private function signOut(Request $request, string $message): Response
    {
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return $request->expectsJson() && ! $request->header('X-Inertia')
            ? response()->json(['message' => $message], 401)
            : redirect()->route('login')->withErrors(['email' => $message]);
    }
}
