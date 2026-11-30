<?php

namespace App\Services\Payments;

use RuntimeException;

class CulqiException extends RuntimeException
{
    public function __construct(string $message, public readonly int $httpStatus = 0, public readonly array $body = [])
    {
        parent::__construct($message);
    }

    /** Mensaje apto para mostrar al cliente. */
    public function userMessage(): string
    {
        if ($this->body === []) {
            return $this->getMessage();
        }

        return $this->body['user_message']
            ?? 'No se pudo procesar el pago. Intenta nuevamente o usa otro medio.';
    }
}
