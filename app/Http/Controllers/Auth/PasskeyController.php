<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Support\Audit;
use Illuminate\Http\Request;
use Laravel\Passkeys\Passkey;

/**
 * Llaves de acceso en Mi perfil. El registro en sí (la ceremonia WebAuthn) lo
 * hace el paquete en /user/passkeys tras confirmar la contraseña aquí.
 */
class PasskeyController extends Controller
{
    /** Confirma la contraseña sin salir de la página (antes de agregar una llave). */
    public function confirmPassword(Request $request)
    {
        $request->validate(['password' => ['required', 'current_password']]);
        $request->session()->passwordConfirmed();

        return response()->noContent();
    }

    public function destroy(Request $request, Passkey $passkey)
    {
        abort_unless($passkey->user_id === $request->user()->id, 404);
        $request->validate(['password' => ['required', 'current_password']]);
        $passkey->delete();
        Audit::log('passkey.deleted', $request->user(), ['name' => $passkey->name]);

        return back()->with('success', "Se eliminó la llave «{$passkey->name}».");
    }
}
