<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Notifications\VerifyBackupEmail;
use App\Support\Audit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\Rule;

/**
 * Correo de respaldo: recibe los avisos de seguridad y sirve para recuperar
 * la contraseña si se pierde el acceso al principal. Se usa solo después de
 * confirmarlo con el enlace que se le envía.
 */
class BackupEmailController extends Controller
{
    public function update(Request $request)
    {
        $user = $request->user();
        $data = $request->validate([
            'backup_email' => ['nullable', 'email', 'max:255', Rule::notIn([$user->email]), Rule::unique('users', 'email')],
            'password' => ['required', 'current_password'],
        ], ['backup_email.not_in' => 'Debe ser distinto de tu correo principal.', 'backup_email.unique' => 'Ese correo es el principal de otro usuario.']);

        $email = $data['backup_email'] ? strtolower($data['backup_email']) : null;
        $user->forceFill(['backup_email' => $email, 'backup_email_verified_at' => null])->save();
        Audit::log('security.backup_email', $user, ['backup_email' => $email ?? 'quitado']);

        if (! $email) {
            return back()->with('success', 'Correo de respaldo quitado.');
        }
        Notification::route('mail', $email)->notify(new VerifyBackupEmail($user));

        return back()->with('success', "Te enviamos un enlace a {$email}. Ábrelo para confirmarlo.");
    }

    public function verify(Request $request, User $user, string $hash)
    {
        abort_unless($user->backup_email && hash_equals(sha1($user->backup_email), $hash), 403, 'El enlace ya no corresponde a tu correo de respaldo.');

        if (! $user->backup_email_verified_at) {
            $user->forceFill(['backup_email_verified_at' => now()])->save();
            Audit::log('security.backup_email_verified', $user);
        }

        return redirect()->route($request->user() ? 'profile.edit' : 'login')->with('success', 'Correo de respaldo confirmado.')->with('status', 'Correo de respaldo confirmado.');
    }
}
