<?php

namespace App\Support\Api;

use Illuminate\Http\Exceptions\HttpResponseException;
use Opis\JsonSchema\Errors\ErrorFormatter;
use Opis\JsonSchema\Validator;

/**
 * Valida el cuerpo de una petición contra su esquema JSON (resources/api/schemas).
 * Los mismos archivos se publican en GET /api/v1/schemas/{nombre} para que el
 * otro sistema valide antes de enviar.
 */
class JsonSchema
{
    public const BASE = 'https://schemas.crm.local/';

    public static function path(string $name): ?string
    {
        $file = resource_path("api/schemas/{$name}.json");

        return preg_match('/^[a-z0-9.\-]+$/', $name) && is_file($file) ? $file : null;
    }

    public static function validate(string $name, array $data): void
    {
        $validator = new Validator;
        $validator->resolver()->registerPrefix(self::BASE, resource_path('api/schemas/'));
        $validator->setMaxErrors(10);

        $result = $validator->validate(json_decode(json_encode((object) $data)), self::BASE.$name.'.json');
        if ($result->isValid()) {
            return;
        }

        $errors = [];
        foreach ((new ErrorFormatter)->format($result->error(), true) as $pointer => $messages) {
            $errors[ltrim(str_replace('/', '.', (string) $pointer), '.') ?: 'body'] = array_values((array) $messages);
        }

        throw new HttpResponseException(response()->json([
            'message' => 'Los datos no cumplen el esquema «'.$name.'».',
            'schema' => url("/api/v1/schemas/{$name}"),
            'errors' => $errors,
        ], 422));
    }
}
