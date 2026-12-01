<?php

namespace App\Notifications;

use App\Models\TrustedDevice;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class EmergencyAccessUsed extends Notification implements SecurityNotice
{
    public function __construct(public TrustedDevice $device) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('Se usó el acceso de emergencia en '.config('app.name'))
            ->greeting("Hola, {$notifiable->name}")
            ->line("Se entró a tu cuenta con un enlace de emergencia generado en el servidor, desde {$this->device->name} (IP {$this->device->ip_address}).")
            ->line('Si no fue alguien de tu equipo con acceso al servidor, cambia tu contraseña y revisa quién tiene acceso a la consola.');
    }
}
