<?php

namespace App\Http\Controllers;

use App\Http\Requests\ProfileUpdateRequest;
use App\Services\Auth\Devices;
use App\Services\Auth\IpGuard;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Redirect;
use Inertia\Inertia;
use Inertia\Response;

class ProfileController extends Controller
{
    /**
     * Display the user's profile form.
     */
    public function edit(Request $request, Devices $devices, IpGuard $ips): Response
    {
        $user = $request->user();
        $current = $devices->sessionDeviceId($request, $user);

        return Inertia::render('Profile/Edit', [
            'devices' => $user->trustedDevices()->orderByDesc('last_used_at')->get()->map(fn ($d) => [
                'id' => $d->id,
                'name' => $d->name,
                'ip' => $d->ip_address,
                'last_used_at' => $d->last_used_at?->toIso8601String(),
                'created_at' => $d->created_at->toIso8601String(),
                'trusted_until' => $d->isTrusted() ? $d->trusted_until->toIso8601String() : null,
                'current' => $d->id === $current,
            ]),
            'trustDays' => (int) config('security.trusted_device_days'),
            'passkeys' => $user->passkeys()->latest()->get()->map(fn ($p) => [
                'id' => $p->id,
                'name' => $p->name,
                'authenticator' => $p->authenticator,
                'created_at' => $p->created_at?->toIso8601String(),
                'last_used_at' => $p->last_used_at?->toIso8601String(),
            ]),
            'backupEmail' => ['email' => $user->backup_email, 'verified' => (bool) $user->backup_email_verified_at],
            'googleLinked' => (bool) $user->google_id,
            'googleEnabled' => filled(config('services.google.client_id')),
            'allowedIps' => $user->isSuperAdmin() ? [
                'list' => $ips->allowed(),
                'current' => $request->ip(),
            ] : null,
        ]);
    }

    /**
     * Update the user's profile information.
     */
    public function update(ProfileUpdateRequest $request): RedirectResponse
    {
        $request->user()->fill($request->validated());

        if ($request->user()->isDirty('email')) {
            $request->user()->email_verified_at = null;
        }

        $request->user()->save();

        return Redirect::route('profile.edit');
    }

    /** Desvincula la cuenta de Google: la próxima vez se vincula la que entre con el mismo correo. */
    public function unlinkGoogle(Request $request): RedirectResponse
    {
        $request->user()->forceFill(['google_id' => null])->save();
        \App\Support\Audit::log('auth.google_unlinked', $request->user());

        return back()->with('success', 'Cuenta de Google desvinculada.');
    }
}
