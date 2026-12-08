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
    public function dialNumber(string $number, string $action, int $timeout, ?string $callerId = null, ?string $recordCallback = null): self
    {
        return $this->dial([['number', $number]], $action, $timeout, $callerId, $recordCallback);
    }

    /**
     * Timbra a la vez a todos los destinos (el primero que contesta se queda con
     * la llamada). Cada destino: ['number', '+51…'], ['client', 'agent_5']
     * (Twilio) o ['sip', 'sip:usuario@sip.telnyx.com'] (Telnyx).
     *
     * @param  array<int, array{0: string, 1: string}>  $targets
     */
    public function dial(array $targets, string $action, int $timeout, ?string $callerId = null, ?string $recordCallback = null): self
    {
        $attrs = 'action="'.self::e($action).'" method="POST" timeout="'.max(5, min(60, $timeout)).'" answerOnBridge="true"';
        if ($callerId) {
            $attrs .= ' callerId="'.self::e($callerId).'"';
        }
        // Grabación desde que contestan, en dos canales (cliente y agente por separado).
        if ($recordCallback) {
            $attrs .= ' record="record-from-answer-dual" recordingStatusCallback="'.self::e($recordCallback).'" recordingStatusCallbackMethod="POST"';
        }

        $nouns = '';
        foreach ($targets as [$type, $value]) {
            $tag = match ($type) {
                'client' => 'Client',
                'sip' => 'Sip',
                default => 'Number',
            };
            $nouns .= "<{$tag}>".self::e($value)."</{$tag}>";
        }
        $this->verbs[] = '<Dial '.$attrs.'>'.$nouns.'</Dial>';

        return $this;
    }

    /** Música o audio (la cola de espera la repite con <Redirect>). */
    public function play(string $url, int $loop = 1): self
    {
        $this->verbs[] = '<Play loop="'.max(1, $loop).'">'.self::e($url).'</Play>';

        return $this;
    }

    /** Vuelve a pedir instrucciones a otra URL (siguiente vuelta de la cola). */
    public function redirect(string $url): self
    {
        $this->verbs[] = '<Redirect method="POST">'.self::e($url).'</Redirect>';

        return $this;
    }

    /** Graba un mensaje de voz; al terminar, el proveedor avisa a $action. */
    public function record(string $action, int $maxLength = 120): self
    {
        $this->verbs[] = '<Record action="'.self::e($action).'" method="POST" maxLength="'.max(5, min(600, $maxLength)).'"'
            .' playBeep="true" finishOnKey="#" recordingStatusCallback="'.self::e($action).'" recordingStatusCallbackMethod="POST"/>';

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
