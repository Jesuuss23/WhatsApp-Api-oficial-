<?php

namespace App\Notifications;

use App\Models\TrustedDevice;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Correo cuando alguien entra a tu cuenta desde un dispositivo nuevo.
 */
class NewDeviceSignIn extends Notification implements SecurityNotice, ShouldQueue
{
    use Queueable;

    /** Si el dispositivo ya se cerró antes de enviar el correo, no se envía. */
    public bool $deleteWhenMissingModels = true;

    public function __construct(public TrustedDevice $device)
    {
        $this->afterCommit();
    }

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $when = $this->device->created_at->timezone(config('app.timezone'))->format('d/m/Y H:i');

        return (new MailMessage)
            ->subject('Nuevo inicio de sesión en '.config('app.name'))
            ->greeting("Hola, {$notifiable->name}")
            ->line('Se entró a tu cuenta desde un dispositivo que no habías usado antes:')
            ->line("**{$this->device->name}** · IP {$this->device->ip_address} · {$when}")
            ->line('Si fuiste tú, no tienes que hacer nada.')
            ->action('Revisar mis dispositivos', route('profile.edit').'#dispositivos')
            ->line('Si no fuiste tú, ciérralo desde «Mis dispositivos» y cambia tu contraseña de inmediato.');
    }
}
