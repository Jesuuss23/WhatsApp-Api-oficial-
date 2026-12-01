<?php

namespace App\Services\Evolution;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use RuntimeException;

/** Error del servidor Evolution, con el motivo en español. */
class EvolutionException extends RuntimeException
{
    public function __construct(string $message, public readonly ?int $httpStatus = null, public readonly bool $transient = false)
    {
        parent::__construct($message);
    }

    public static function fromResponse(Response $response): self
    {
        // Evolution responde {status, error, response: {message: [...]}}.
        $detail = $response->json('response.message') ?? $response->json('message') ?? $response->json('error');
        $detail = is_array($detail) ? implode(' ', array_map(fn ($m) => is_scalar($m) ? (string) $m : json_encode($m), \Illuminate\Support\Arr::flatten($detail))) : (string) $detail;

        $message = match (true) {
            $response->json('response.message.0.exists') === false => 'Ese número no tiene WhatsApp.',
            $response->status() === 401 => 'Evolution rechazó la API key. Revísala en la configuración del servidor.',
            $response->status() === 403 && str_contains(strtolower($detail), 'already in use') => 'Ya existe una instancia con ese nombre en Evolution.',
            $response->status() === 404 => 'Esa instancia no existe en Evolution (quizá se borró desde el servidor).',
            $response->serverError() => 'El servidor Evolution tuvo un error. Intenta de nuevo en un momento.',
            default => 'Evolution respondió: '.mb_substr($detail ?: 'error '.$response->status(), 0, 300),
        };

        return new self($message, $response->status(), $response->serverError() || $response->status() === 429);
    }

    public static function connection(ConnectionException $e): self
    {
        return new self('No se pudo conectar con el servidor Evolution. Revisa la URL y que esté encendido.', null, true);
    }

    public static function notConfigured(): self
    {
        return new self('Falta configurar el servidor Evolution (URL y API key).');
    }
}
