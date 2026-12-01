<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Auth\Devices;
use App\Services\Auth\TwoFactor;
use App\Support\Audit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

class TwoFactorController extends Controller
{
    public function __construct(private TwoFactor $twoFactor, private Devices $devices) {}

    // ----- Paso de inicio de sesión ------------------------------------

    public function challenge(Request $request)
    {
        if (! $request->session()->has('login.2fa.id')) {
            return redirect()->route('login');
        }

        return Inertia::render('Auth/TwoFactorChallenge', ['trustDays' => (int) config('security.trusted_device_days')]);
    }

    public function verifyChallenge(Request $request)
    {
        $data = $request->validate([
            'code' => ['nullable', 'string', 'max:20'],
            'recovery_code' => ['nullable', 'string', 'max:20'],
            'trust_device' => ['nullable', 'boolean'],
        ]);

        $user = User::find($request->session()->get('login.2fa.id'));
        if (! $user || ! $user->hasTwoFactor() || $request->session()->get('login.2fa.expires', 0) < time()) {
            $request->session()->forget(['login.2fa.id', 'login.2fa.remember', 'login.2fa.expires']);

            return redirect()->route('login')->withErrors(['email' => 'El tiempo para ingresar el código venció. Vuelve a entrar.']);
        }

        $key = '2fa-challenge:'.$user->id;
        if (RateLimiter::tooManyAttempts($key, 5)) {
            throw ValidationException::withMessages(['code' => 'Demasiados intentos. Espera '.RateLimiter::availableIn($key).' segundos.']);
        }

        $ok = filled($data['recovery_code'] ?? null)
            ? $this->twoFactor->useRecoveryCode($user, $data['recovery_code'])
            : $this->twoFactor->verify($user, $user->two_factor_secret, (string) ($data['code'] ?? ''));

        if (! $ok) {
            RateLimiter::hit($key, 60);
            throw ValidationException::withMessages([filled($data['recovery_code'] ?? null) ? 'recovery_code' : 'code' => 'El código no es válido.']);
        }

        RateLimiter::clear($key);
        $remember = (bool) $request->session()->pull('login.2fa.remember', false);
        $request->session()->forget(['login.2fa.id', 'login.2fa.expires']);

        Auth::login($user, $remember);
        $request->session()->regenerate();
        $this->devices->signIn($request, $user, $this->devices->current($request, $user), trust: (bool) ($data['trust_device'] ?? false));

        if (filled($data['recovery_code'] ?? null)) {
            Audit::log('two_factor.recovery_used', $user);
            $left = count($user->two_factor_recovery_codes ?? []);

            return redirect()->intended(route('dashboard', absolute: false))
                ->with('error', "Usaste un código de recuperación. Te quedan {$left}; genera nuevos en Mi perfil.");
        }

        return redirect()->intended(route('dashboard', absolute: false));
    }

    // ----- Activación ----------------------------------------------------

    public function setup(Request $request)
    {
        $user = $request->user();
        if ($user->hasTwoFactor()) {
            return redirect()->route('profile.edit');
        }

        $secret = $request->session()->get('2fa.setup.secret') ?: $this->twoFactor->newSecret();
        $request->session()->put('2fa.setup.secret', $secret);

        return Inertia::render('Auth/TwoFactorSetup', [
            'qr' => $this->twoFactor->qrSvg($user, $secret),
            'secret' => trim(chunk_split($secret, 4, ' ')),
            'required' => $user->requiresTwoFactor(),
        ]);
    }

    public function confirm(Request $request)
    {
        $request->validate(['code' => ['required', 'string', 'max:10']]);
        $user = $request->user();
        $secret = $request->session()->get('2fa.setup.secret');

        if (! $secret || ! $this->twoFactor->verify($user, $secret, $request->input('code'))) {
            throw ValidationException::withMessages(['code' => 'El código no coincide. Revisa la hora del celular y prueba con el siguiente.']);
        }

        $codes = TwoFactor::recoveryCodes();
        $user->forceFill([
            'two_factor_secret' => $secret,
            'two_factor_recovery_codes' => $codes,
            'two_factor_confirmed_at' => now(),
        ])->save();
        $request->session()->forget('2fa.setup.secret');
        Audit::log('two_factor.enabled', $user);

        return redirect()->route('profile.edit')
            ->with('recoveryCodes', $codes)
            ->with('success', 'Segundo factor activado. Guarda los códigos de recuperación.');
    }

    public function regenerateCodes(Request $request)
    {
        $request->validate(['password' => ['required', 'current_password']]);
        $codes = TwoFactor::recoveryCodes();
        $request->user()->forceFill(['two_factor_recovery_codes' => $codes])->save();
        Audit::log('two_factor.codes_regenerated', $request->user());

        return back()->with('recoveryCodes', $codes)->with('success', 'Códigos nuevos generados. Los anteriores ya no sirven.');
    }

    public function disable(Request $request)
    {
        $request->validate(['password' => ['required', 'current_password']]);
        $user = $request->user();
        if ($user->requiresTwoFactor()) {
            return back()->with('error', 'Tu rol debe usar el segundo factor; no se puede desactivar.');
        }

        $this->clear($user);
        Audit::log('two_factor.disabled', $user);

        return back()->with('success', 'Segundo factor desactivado.');
    }

    /** El administrador lo restablece cuando alguien pierde el celular. */
    public function reset(Request $request, User $user)
    {
        // Un Administrador no puede quitarle el segundo factor a un administrador (sería una vía para tomar su cuenta).
        abort_unless($request->user()->canManageUser($user), 403, 'Solo el Superadministrador puede restablecer el segundo factor de un administrador.');
        $this->clear($user);
        Audit::log('two_factor.reset', $user);

        return back()->with('success', "Se restableció el segundo factor de {$user->name}. Deberá configurarlo al entrar.");
    }

    private function clear(User $user): void
    {
        $user->forceFill(['two_factor_secret' => null, 'two_factor_recovery_codes' => null, 'two_factor_confirmed_at' => null])->save();
        $this->devices->untrustAll($user);
    }
}
