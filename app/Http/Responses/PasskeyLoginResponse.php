<?php

namespace App\Http\Responses;

use App\Services\Auth\Devices;
use App\Support\Audit;
use Illuminate\Http\JsonResponse;
use Laravel\Passkeys\Contracts\PasskeyLoginResponse as Contract;

/**
 * Tras entrar con una llave de acceso: la llave ya comprobó la huella o el PIN
 * del dispositivo (dos factores en uno), así que no se pide el código del
 * celular. Se registra el dispositivo como en cualquier entrada.
 */
class PasskeyLoginResponse implements Contract
{
    public function toResponse($request)
    {
        $user = $request->user();
        $devices = app(Devices::class);
        $devices->signIn($request, $user, $devices->current($request, $user));
        Audit::log('auth.passkey_login', $user);

        $target = redirect()->intended(route('dashboard', absolute: false))->getTargetUrl();

        return $request->wantsJson() ? new JsonResponse(['redirect' => $target]) : redirect($target);
    }
}
