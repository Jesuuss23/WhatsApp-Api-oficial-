<?php

namespace App\Services\Google;

use RuntimeException;

class GoogleContactsException extends RuntimeException
{
    public function __construct(string $message, public readonly int $status = 0, public readonly ?string $reason = null)
    {
        parent::__construct($message, $status);
    }

    /** El permiso se revocó o venció: hay que volver a conectar la cuenta. */
    public function needsReconnect(): bool
    {
        return $this->reason === 'invalid_grant' || $this->status === 401;
    }

    public function etagMismatch(): bool
    {
        return $this->status === 400 && $this->reason === 'FAILED_PRECONDITION';
    }

    public function expiredSyncToken(): bool
    {
        return $this->status === 410 || $this->reason === 'EXPIRED_SYNC_TOKEN'
            || str_contains($this->getMessage(), 'EXPIRED_SYNC_TOKEN');
    }

    public function notFound(): bool
    {
        return $this->status === 404;
    }
}
