<?php

namespace App\Services\WhatsApp;

use Illuminate\Http\Client\Response;
use RuntimeException;

/**
 * Error devuelto por la Cloud API de Meta, con un mensaje entendible en español
 * y si vale la pena reintentar.
 */
class WhatsAppApiException extends RuntimeException
{
    /** Códigos de Meta que suelen resolverse solos al reintentar. */
    protected const TRANSIENT_CODES = [1, 2, 4, 17, 341, 80007, 130429, 131000, 131016, 131056, 133004];

    public function __construct(
        string $message,
        public readonly ?string $metaCode = null,
        public readonly ?int $httpStatus = null,
        public readonly bool $transient = false,
        public readonly ?string $details = null,
    ) {
        parent::__construct($message);
    }

    public static function fromResponse(Response $response): self
    {
        $error = $response->json('error') ?? [];
        $code = isset($error['code']) ? (string) $error['code'] : null;
        $details = $error['error_data']['details'] ?? $error['message'] ?? $response->body();

        $transient = $response->serverError()
            || ($code !== null && in_array((int) $code, self::TRANSIENT_CODES, true));

        return new self(
            self::humanize($code, $details),
            $code,
            $response->status(),
            $transient,
            is_string($details) ? mb_substr($details, 0, 500) : null,
        );
    }

    public static function connection(\Throwable $e): self
    {
        return new self('No se pudo conectar con WhatsApp. Se reintentará automáticamente.', null, null, true, $e->getMessage());
    }

    public static function notConfigured(): self
    {
        return new self('WhatsApp no está configurado. Ve a Configuración → Conexión WhatsApp.', 'config', null, false);
    }

    /**
     * Mensaje en español para los códigos más comunes de Meta.
     */
    public static function humanize(?string $code, ?string $fallback = null): string
    {
        return match ((int) $code) {
            131047 => 'Pasaron más de 24 horas desde el último mensaje del cliente. Envía una plantilla para retomar la conversación.',
            131026 => 'El mensaje no se pudo entregar. El número puede no tener WhatsApp o tener una versión antigua.',
            131051 => 'Este tipo de mensaje no es compatible con WhatsApp.',
            131052, 131053 => 'WhatsApp no pudo descargar el archivo. Revisa que el archivo sea accesible y de un formato válido.',
            130429, 131056 => 'Se alcanzó el límite de envíos de WhatsApp. Se reintentará en unos segundos.',
            131048 => 'WhatsApp limitó los envíos de este número por reportes de spam.',
            131049 => 'Meta decidió no entregar este mensaje para cuidar la experiencia del cliente.',
            131031 => 'La cuenta de WhatsApp Business está bloqueada. Revisa el Business Manager.',
            131042 => 'Hay un problema con el método de pago de la cuenta de WhatsApp Business.',
            132000 => 'La cantidad de variables no coincide con la plantilla.',
            132001 => 'La plantilla no existe en ese idioma o no está aprobada.',
            133010 => 'El número de WhatsApp Business no está registrado.',
            190 => 'El token de acceso de WhatsApp venció o es inválido. Actualízalo en Conexión WhatsApp.',
            10, 200 => 'El token no tiene permisos para este número. Revisa los permisos de la app en Meta.',
            100 => 'Meta rechazó la solicitud por un dato inválido'.($fallback ? ': '.$fallback : '.'),
            368 => 'La cuenta está bloqueada temporalmente por incumplir políticas de WhatsApp.',
            131000, 131016, 1, 2 => 'WhatsApp no está disponible en este momento. Se reintentará automáticamente.',
            default => 'WhatsApp rechazó el mensaje'.($fallback ? ': '.mb_substr($fallback, 0, 200) : '.'),
        };
    }
}
