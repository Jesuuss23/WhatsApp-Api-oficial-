<?php

namespace App\Services\Auth;

use App\Models\TrustedDevice;
use App\Models\User;
use App\Notifications\NewDeviceSignIn;
use App\Support\Audit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Str;

/**
 * Cada navegador recibe una cookie propia por usuario (un token largo que
 * solo se guarda como hash). Así se reconoce el dispositivo en la próxima
 * entrada, se puede revocar desde «Mis dispositivos» y, si se marcó de
 * confianza, no vuelve a pedir el código del celular.
 */
class Devices
{
    /** Unos 400 días: el máximo que los navegadores aceptan para una cookie. */
    protected const COOKIE_MINUTES = 60 * 24 * 400;

    public function cookieName(User $user): string
    {
        return 'device_'.substr(hash_hmac('sha256', (string) $user->id, (string) config('app.key')), 0, 16);
    }

    /** El dispositivo de este navegador, si sigue registrado. */
    public function current(Request $request, User $user): ?TrustedDevice
    {
        $token = $request->cookie($this->cookieName($user));
        if (! is_string($token) || $token === '') {
            return null;
        }

        return TrustedDevice::where('user_id', $user->id)->where('token_hash', hash('sha256', $token))->first();
    }

    /** Trae la cookie de un dispositivo que ya no existe: fue revocado. */
    public function wasRevoked(Request $request, User $user): bool
    {
        return filled($request->cookie($this->cookieName($user))) && ! $this->current($request, $user);
    }

    /**
     * Deja la sesión atada al dispositivo. Si es nuevo lo registra y avisa por
     * correo (salvo que sea el primero del usuario: no hay con qué comparar).
     */
    public function signIn(Request $request, User $user, ?TrustedDevice $device = null, bool $trust = false): TrustedDevice
    {
        $device ??= $this->register($request, $user);

        $device->forceFill([
            'ip_address' => $request->ip(),
            'user_agent' => $this->userAgent($request),
            'last_used_at' => now(),
        ]);
        if ($trust && ($days = (int) config('security.trusted_device_days')) > 0) {
            $device->trusted_until = now()->addDays($days);
            Audit::log('device.trusted', $device);
        }
        $device->save();

        $request->session()->put(['device_id' => $device->id, 'device_user_id' => $user->id, 'device_seen' => time()]);

        return $device;
    }

    /** El dispositivo al que está atada esta sesión (id), si es de este usuario. */
    public function sessionDeviceId(Request $request, User $user): ?int
    {
        return $request->session()->get('device_user_id') === $user->id ? $request->session()->get('device_id') : null;
    }

    /** Marca de uso, como mucho una vez cada cinco minutos. */
    public function touch(Request $request, TrustedDevice $device): void
    {
        if ($request->session()->get('device_seen', 0) > time() - 300) {
            return;
        }
        $device->forceFill(['last_used_at' => now(), 'ip_address' => $request->ip()])->save();
        $request->session()->put('device_seen', time());
    }

    public function revoke(TrustedDevice $device): void
    {
        $device->delete();
        Audit::log('device.revoked', $device);
    }

    /** Nadie entra sin código: tras restablecer o quitar el segundo factor. */
    public function untrustAll(User $user): void
    {
        $user->trustedDevices()->whereNotNull('trusted_until')->update(['trusted_until' => null]);
    }

    protected function register(Request $request, User $user): TrustedDevice
    {
        $first = ! $user->trustedDevices()->exists();
        $token = Str::random(64);
        $device = $user->trustedDevices()->create([
            'token_hash' => hash('sha256', $token),
            'name' => self::describe($request->userAgent()),
            'user_agent' => $this->userAgent($request),
            'ip_address' => $request->ip(),
        ]);
        Cookie::queue(Cookie::make($this->cookieName($user), $token, self::COOKIE_MINUTES, secure: $request->isSecure() ?: null, httpOnly: true, sameSite: 'lax'));
        Audit::log('device.new', $device, ['name' => $device->name]);

        if (! $first && filled($user->email)) {
            $user->notify(new NewDeviceSignIn($device));
        }

        return $device;
    }

    protected function userAgent(Request $request): ?string
    {
        return $request->userAgent() ? substr($request->userAgent(), 0, 255) : null;
    }

    /** «Chrome en Windows», «Safari en iPhone»… para reconocerlo en la lista. */
    public static function describe(?string $agent): string
    {
        $agent = (string) $agent;
        $browser = match (true) {
            str_contains($agent, 'Edg/') => 'Edge',
            str_contains($agent, 'OPR/') || str_contains($agent, 'Opera') => 'Opera',
            str_contains($agent, 'SamsungBrowser') => 'Samsung Internet',
            str_contains($agent, 'Firefox/') || str_contains($agent, 'FxiOS') => 'Firefox',
            str_contains($agent, 'Chrome/') || str_contains($agent, 'CriOS') => 'Chrome',
            str_contains($agent, 'Safari/') => 'Safari',
            default => 'Navegador',
        };
        $system = match (true) {
            str_contains($agent, 'iPhone') => 'iPhone',
            str_contains($agent, 'iPad') => 'iPad',
            str_contains($agent, 'Android') => 'Android',
            str_contains($agent, 'Windows') => 'Windows',
            str_contains($agent, 'Mac OS X') || str_contains($agent, 'Macintosh') => 'Mac',
            str_contains($agent, 'CrOS') => 'Chromebook',
            str_contains($agent, 'Linux') => 'Linux',
            default => null,
        };

        return $system ? "{$browser} en {$system}" : $browser;
    }
}
