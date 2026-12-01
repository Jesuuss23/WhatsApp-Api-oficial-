<?php

namespace App\Notifications;

use Illuminate\Auth\Notifications\ResetPassword;

/**
 * Enlace para cambiar la contraseña enviado al correo de respaldo. El enlace
 * lleva el correo principal, que es el que identifica al usuario.
 */
class BackupResetPassword extends ResetPassword
{
    public function __construct(string $token, public string $primaryEmail)
    {
        parent::__construct($token);
    }

    protected function resetUrl($notifiable)
    {
        return url(route('password.reset', ['token' => $this->token, 'email' => $this->primaryEmail], false));
    }
}
