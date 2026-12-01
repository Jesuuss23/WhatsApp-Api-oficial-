<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Notifications\EmergencyAccessUsed;
use App\Services\Auth\Devices;
use App\Services\Auth\EmergencyAccess;
use App\Support\Audit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class EmergencyAccessController extends Controller
{
    public function __invoke(Request $request, string $token, EmergencyAccess $access, Devices $devices)
    {
        $user = $access->redeem($token);
        if (! $user) {
            return redirect()->route('login')->withErrors(['email' => 'El enlace de emergencia no es válido o ya se usó.']);
        }

        Auth::guard('web')->login($user);
        $request->session()->regenerate();
        $request->session()->put('emergency_access', true);
        $device = $devices->signIn($request, $user, $devices->current($request, $user));
        Audit::log('security.emergency_used', $user, ['ip' => $request->ip()]);
        $user->notify(new EmergencyAccessUsed($device));

        return redirect()->route('profile.edit')->with('error', 'Entraste con el acceso de emergencia. Revisa tu segundo factor, tus dispositivos y las redes permitidas.');
    }
}
