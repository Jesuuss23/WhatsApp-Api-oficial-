<?php

namespace App\Services\Auth;

use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Acceso de emergencia: un enlace de un solo uso, válido 15 minutos, que solo
 * se puede generar desde la consola del servidor. Sirve cuando el
 * Superadministrador perdió el celular y los códigos, o quedó fuera por la
 * lista de redes. Entra sin código ni restricción de red y queda auditado.
 */
class EmergencyAccess
{
    public const MINUTES = 15;

    public function issue(User $user): string
    {
        $token = Str::random(48);
        Cache::put($this->key($token), $user->id, now()->addMinutes(self::MINUTES));

        return route('emergency.access', $token);
    }

    /** Usa el enlace: después ya no sirve. */
    public function redeem(string $token): ?User
    {
        $id = Cache::pull($this->key($token));

        return $id ? User::where('activo', true)->find($id) : null;
    }

    private function key(string $token): string
    {
        return 'emergency-access:'.hash('sha256', $token);
    }
}
