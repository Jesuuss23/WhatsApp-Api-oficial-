<?php

namespace App\Notifications;

use Illuminate\Notifications\Messages\BroadcastMessage;
use Illuminate\Notifications\Notification;

/**
 * Alerta del sistema para la campana del panel (base de datos + tiempo real).
 */
class SystemAlert extends Notification
{
    public function __construct(public array $payload) {}

    public function via(object $notifiable): array
    {
        return ['database', 'broadcast'];
    }

    public function toArray(object $notifiable): array
    {
        return $this->payload;
    }

    public function toBroadcast(object $notifiable): BroadcastMessage
    {
        // Se emite al instante, sin pasar por la cola.
        return (new BroadcastMessage($this->payload))->onConnection('sync');
    }

    public function broadcastType(): string
    {
        return 'system.alert';
    }
}
