<?php

namespace App\Services\Auth;

use App\Models\User;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use PragmaRX\Google2FA\Google2FA;

/**
 * Segundo factor con códigos de 6 dígitos (TOTP, compatible con Google
 * Authenticator, Microsoft Authenticator, 1Password, Authy…).
 */
class TwoFactor
{
    public function __construct(private Google2FA $engine) {}

    public function newSecret(): string
    {
        return $this->engine->generateSecretKey(32);
    }

    public function qrSvg(User $user, string $secret): string
    {
        $url = $this->engine->getQRCodeUrl((string) config('security.two_factor_issuer'), $user->email, $secret);
        $svg = (new Writer(new ImageRenderer(new RendererStyle(192, 1), new SvgImageBackEnd)))->writeString($url);

        return trim(substr($svg, strpos($svg, "\n") + 1)); // sin la cabecera XML
    }

    /**
     * Valida un código y no deja usar dos veces el mismo (aunque siga
     * vigente): quien lo vea por encima del hombro no puede reutilizarlo.
     */
    public function verify(User $user, string $secret, string $code): bool
    {
        $code = preg_replace('/\D/', '', $code);
        if (strlen($code) !== 6) {
            return false;
        }

        $key = "2fa-last:{$user->id}";
        $timestamp = $this->engine->verifyKeyNewer($secret, $code, Cache::get($key), 1);
        if ($timestamp === false) {
            return false;
        }
        Cache::put($key, $timestamp === true ? $this->engine->getTimestamp() : $timestamp, now()->addMinutes(5));

        return true;
    }

    /** Usa un código de recuperación: sirve una sola vez. */
    public function useRecoveryCode(User $user, string $code): bool
    {
        $code = Str::upper(trim($code));
        $codes = $user->two_factor_recovery_codes ?? [];
        foreach ($codes as $i => $stored) {
            if (hash_equals($stored, $code)) {
                unset($codes[$i]);
                $user->forceFill(['two_factor_recovery_codes' => array_values($codes)])->save();

                return true;
            }
        }

        return false;
    }

    /** @return array<int, string> */
    public static function recoveryCodes(): array
    {
        return collect(range(1, 8))->map(fn () => Str::upper(Str::random(5).'-'.Str::random(5)))->all();
    }
}
