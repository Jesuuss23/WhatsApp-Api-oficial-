<?php

namespace App\Services\Flows;

use Carbon\CarbonInterface;

final class NodeResult
{
    public function __construct(
        public ?string $output = 'next',
        public ?string $detail = null,
        public ?string $error = null,
        public ?string $waitFor = null,
        public ?CarbonInterface $waitUntil = null,
        public int $sent = 0,
    ) {}

    public static function next(?string $detail = null, int $sent = 0): self
    {
        return new self('next', $detail, sent: $sent);
    }

    public static function to(string $output, ?string $detail = null): self
    {
        return new self($output, $detail);
    }

    public static function fail(string $error): self
    {
        return new self(null, null, $error);
    }

    public static function wait(string $for, CarbonInterface $until, ?string $detail = null, int $sent = 0): self
    {
        return new self(null, $detail, null, $for, $until, $sent);
    }
}
