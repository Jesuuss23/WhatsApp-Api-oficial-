<?php

namespace App\Services\Auth;

use App\Models\SystemSetting;
use App\Models\User;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\IpUtils;

/**
 * Redes (IP sueltas o rangos CIDR, por ejemplo la de la oficina o la VPN)
 * desde las que puede entrar el Superadministrador. Lista vacía = sin
 * restricción. Si alguien queda fuera: php artisan security:superadmin-ips --clear
 */
class IpGuard
{
    /** @return list<string> */
    public function allowed(): array
    {
        return array_values(SystemSetting::current()->superadmin_allowed_ips ?? []);
    }

    public function blocks(User $user, Request $request): bool
    {
        if (! $user->isSuperAdmin()) {
            return false;
        }
        $allowed = $this->allowed();

        return $allowed !== [] && ! IpUtils::checkIp((string) $request->ip(), $allowed);
    }

    /** IP «1.2.3.4», «2001:db8::1» o rango «10.8.0.0/24». */
    public static function isValid(string $entry): bool
    {
        [$ip, $mask] = array_pad(explode('/', $entry, 2), 2, null);
        if (! filter_var($ip, FILTER_VALIDATE_IP)) {
            return false;
        }
        if ($mask === null) {
            return true;
        }
        $max = str_contains($ip, ':') ? 128 : 32;

        return ctype_digit($mask) && (int) $mask >= 0 && (int) $mask <= $max;
    }

    /** @param  list<string>  $entries */
    public function save(array $entries): void
    {
        SystemSetting::current()->update(['superadmin_allowed_ips' => array_values(array_unique($entries)) ?: null]);
    }
}
