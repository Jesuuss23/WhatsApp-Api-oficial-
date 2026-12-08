<?php

namespace App\Services\Telephony;

use Illuminate\Http\Response;

/** Respuestas TwiML (instrucciones que Twilio ejecuta durante la llamada). */
class Twiml
{
    /** @var array<int, string> */
    private array $verbs = [];

    public static function make(): self
    {
        return new self;
    }

    public function say(?string $text): self
    {
        if (filled($text)) {
            $this->verbs[] = '<Say language="es-MX">'.self::e($text).'</Say>';
        }

        return $this;
    }

    /** Desvía la llamada a un número; al terminar, Twilio avisa a $action. */
    public function dialNumber(string $number, string $action, int $timeout, ?string $callerId = null): self
    {
        $attrs = 'action="'.self::e($action).'" method="POST" timeout="'.max(5, min(60, $timeout)).'" answerOnBridge="true"';
        if ($callerId) {
            $attrs .= ' callerId="'.self::e($callerId).'"';
        }
        $this->verbs[] = '<Dial '.$attrs.'><Number>'.self::e($number).'</Number></Dial>';

        return $this;
    }

    public function hangup(): self
    {
        $this->verbs[] = '<Hangup/>';

        return $this;
    }

    public function toXml(): string
    {
        return '<?xml version="1.0" encoding="UTF-8"?>'."\n".'<Response>'.implode('', $this->verbs).'</Response>';
    }

    public function response(int $status = 200): Response
    {
        return response($this->toXml(), $status)->header('Content-Type', 'text/xml; charset=UTF-8');
    }

    private static function e(string $value): string
    {
        return htmlspecialchars($value, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }
}
