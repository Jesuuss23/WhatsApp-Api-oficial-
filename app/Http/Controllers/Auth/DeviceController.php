<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\TrustedDevice;
use App\Services\Auth\Devices;
use App\Services\Auth\IpGuard;
use App\Support\Audit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\IpUtils;

/**
 * «Mis dispositivos» y, para el Superadministrador, sus redes permitidas.
 */
class DeviceController extends Controller
{
    public function __construct(private Devices $devices) {}

    public function destroy(Request $request, TrustedDevice $device)
    {
        abort_unless($device->user_id === $request->user()->id, 404);
        $this->devices->revoke($device);

        if ($device->id === $this->devices->sessionDeviceId($request, $request->user())) {
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return redirect()->route('login');
        }

        return back()->with('success', "Se cerró la sesión en «{$device->name}».");
    }

    public function destroyOthers(Request $request)
    {
        $current = $this->devices->sessionDeviceId($request, $request->user());
        $others = $request->user()->trustedDevices()->when($current, fn ($q) => $q->whereKeyNot($current))->get();
        $others->each(fn ($device) => $this->devices->revoke($device));

        return back()->with('success', $others->isEmpty() ? 'No había otros dispositivos.' : "Se cerró la sesión en {$others->count()} dispositivo(s).");
    }

    public function untrust(Request $request, TrustedDevice $device)
    {
        abort_unless($device->user_id === $request->user()->id, 404);
        $device->update(['trusted_until' => null]);
        Audit::log('device.untrusted', $device);

        return back()->with('success', "«{$device->name}» volverá a pedir el código del celular.");
    }

    public function updateAllowedIps(Request $request, IpGuard $ips)
    {
        abort_unless($request->user()->isSuperAdmin(), 403);
        $request->validate(['ips' => ['nullable', 'string', 'max:2000'], 'password' => ['required', 'current_password']]);

        $entries = collect(preg_split('/[\s,]+/', (string) $request->input('ips'), -1, PREG_SPLIT_NO_EMPTY))->values();
        if ($bad = $entries->reject(fn ($e) => IpGuard::isValid($e))->first()) {
            throw ValidationException::withMessages(['ips' => "«{$bad}» no es una IP ni un rango válido (ejemplo: 190.12.34.56 o 10.8.0.0/24)."]);
        }
        if ($entries->isNotEmpty() && ! IpUtils::checkIp((string) $request->ip(), $entries->all())) {
            throw ValidationException::withMessages(['ips' => "Tu IP actual ({$request->ip()}) no está en la lista: te quedarías fuera. Agrégala primero."]);
        }

        $ips->save($entries->all());
        Audit::log('security.allowed_ips', null, ['ips' => $entries->implode(', ') ?: 'sin restricción']);

        return back()->with('success', $entries->isEmpty() ? 'El Superadministrador puede entrar desde cualquier red.' : 'Redes permitidas guardadas.');
    }
}
