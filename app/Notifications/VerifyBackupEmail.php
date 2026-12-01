<?php

namespace App\Notifications;

use App\Models\User;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\URL;

class VerifyBackupEmail extends Notification
{
    public function __construct(public User $user) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function url(): string
    {
        return URL::temporarySignedRoute('backup-email.verify', now()->addDay(), ['user' => $this->user->id, 'hash' => sha1($this->user->backup_email)]);
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('Confirma tu correo de respaldo')
            ->greeting("Hola, {$this->user->name}")
            ->line('Pusiste este correo como respaldo de tu cuenta en '.config('app.name').'. Aquí te llegarán los avisos de seguridad y podrás recuperar tu contraseña.')
            ->action('Confirmar correo de respaldo', $this->url())
            ->line('El enlace vence en 24 horas. Si no fuiste tú, ignora este mensaje.');
    }
}
