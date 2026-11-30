<?php

namespace App\Services\Ai;

use RuntimeException;

class AiException extends RuntimeException
{
    public function __construct(string $message, public readonly bool $transient = false)
    {
        parent::__construct($message);
    }

    public static function fromHttp(string $provider, int $status, string $body): self
    {
        $transient = $status === 429 || $status >= 500;
        $detail = mb_substr(trim($body), 0, 300);

        return new self("{$provider} respondió {$status}: {$detail}", $transient);
    }
}
