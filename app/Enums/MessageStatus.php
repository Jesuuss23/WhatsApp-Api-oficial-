<?php

namespace App\Enums;

/**
 * Ciclo de vida de un mensaje saliente:
 * pending (en cola) → sent (Meta lo aceptó) → delivered (llegó al teléfono) → read (el cliente lo leyó).
 * failed puede ocurrir en cualquier punto antes de delivered.
 */
enum MessageStatus: string
{
    case Pending = 'pending';
    case Sent = 'sent';
    case Delivered = 'delivered';
    case Read = 'read';
    case Failed = 'failed';

    public function rank(): int
    {
        return match ($this) {
            self::Pending => 0,
            self::Sent => 1,
            self::Delivered => 2,
            self::Read => 3,
            self::Failed => 1,
        };
    }

    /**
     * Un estado de Meta solo se aplica si hace avanzar el mensaje
     * (los webhooks pueden llegar desordenados).
     */
    public function canTransitionTo(self $next): bool
    {
        if ($this === $next) {
            return false;
        }

        if ($next === self::Failed) {
            return in_array($this, [self::Pending, self::Sent], true);
        }

        if ($this === self::Failed) {
            // Meta puede reportar entregado/leído después de un "failed" transitorio.
            return in_array($next, [self::Delivered, self::Read], true);
        }

        return $next->rank() > $this->rank();
    }
}
