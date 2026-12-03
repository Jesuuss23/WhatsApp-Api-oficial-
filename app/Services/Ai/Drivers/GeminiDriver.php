<?php

namespace App\Services\Ai\Drivers;

use App\Services\Ai\AiException;
use App\Services\Ai\AiResponse;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * Google Gemini por la API de Google AI (generateContent).
 */
class GeminiDriver implements AiDriver
{
    public const URL = 'https://generativelanguage.googleapis.com/v1beta/models/';

    /** Firma comodín que Google acepta en llamadas a herramientas que no vienen de esta misma respuesta. */
    private const DUMMY_SIGNATURE = 'skip_thought_signature_validator';

    public function __construct(private string $apiKey) {}

    public function chat(string|array $system, array $messages, array $tools, array $options): AiResponse
    {
        if (is_array($system)) {
            $system = implode("\n\n", array_filter([$system['stable'] ?? '', $system['dynamic'] ?? '']));
        }

        $model = (string) $options['model'];
        $modern = self::isModern($model);

        // En Gemini 3 en adelante el razonamiento cuenta como salida: hace falta margen.
        $generation = ['maxOutputTokens' => $modern
            ? max(4096, (int) ($options['max_tokens'] ?? 800))
            : (int) ($options['max_tokens'] ?? 800)];
        if (! $modern) {
            // Google recomienda no tocar la temperatura en los modelos nuevos.
            $generation['temperature'] = (float) ($options['temperature'] ?? 0.4);
        }

        $payload = [
            'contents' => $this->contents($messages),
            'generationConfig' => $generation,
        ];
        if (filled($system)) {
            $payload['systemInstruction'] = ['parts' => [['text' => $system]]];
        }

        if ($tools) {
            $payload['tools'] = [['functionDeclarations' => array_map(fn ($t) => $this->declaration($t), $tools)]];
            if (! empty($options['final'])) {
                $payload['toolConfig'] = ['functionCallingConfig' => ['mode' => 'NONE']];
            }
        }

        try {
            $response = Http::withHeaders(['x-goog-api-key' => $this->apiKey])
                ->timeout($options['timeout'] ?? 45)
                ->acceptJson()
                ->post(self::URL.rawurlencode($model).':generateContent', $payload);
        } catch (ConnectionException $e) {
            throw new AiException('No se pudo conectar con Gemini: '.$e->getMessage(), true);
        }

        if ($response->failed()) {
            throw AiException::fromHttp('Gemini', $response->status(), $response->body());
        }

        $candidate = $response->json('candidates.0');
        if (! $candidate) {
            $reason = $response->json('promptFeedback.blockReason') ?? 'sin respuesta';
            throw new AiException("Gemini no devolvió respuesta ({$reason}).");
        }

        $parts = $candidate['content']['parts'] ?? [];
        $text = '';
        $calls = [];
        foreach ($parts as $part) {
            if (isset($part['functionCall'])) {
                $name = (string) ($part['functionCall']['name'] ?? '');
                $calls[] = [
                    'id' => $part['functionCall']['id'] ?? 'gemini_'.count($calls).'_'.$name,
                    'name' => $name,
                    'arguments' => (array) ($part['functionCall']['args'] ?? []),
                ];
            } elseif (isset($part['text']) && empty($part['thought'])) {
                $text .= $part['text'];
            }
        }

        $finish = $candidate['finishReason'] ?? null;
        if ($text === '' && ! $calls) {
            if ($finish === 'MAX_TOKENS') {
                throw new AiException('Gemini agotó el límite de salida sin responder.', true);
            }
            if ($finish && $finish !== 'STOP') {
                throw new AiException("Gemini no respondió ({$finish}).");
            }
        }

        // Google cuenta lo cacheado dentro de promptTokenCount y el razonamiento aparte de la respuesta.
        $usage = $response->json('usageMetadata') ?? [];
        $cached = (int) ($usage['cachedContentTokenCount'] ?? 0);

        return new AiResponse(
            $text === '' ? null : $text,
            $calls,
            max(0, (int) ($usage['promptTokenCount'] ?? 0) - $cached),
            (int) ($usage['candidatesTokenCount'] ?? 0) + (int) ($usage['thoughtsTokenCount'] ?? 0),
            $cached,
            0,
            // Las partes originales llevan la firma del razonamiento: deben volver sin cambios.
            $calls ? ['gemini_parts' => $parts] : null,
            $finish,
        );
    }

    /** Gemini 3 en adelante: razonamiento siempre activo y firmas obligatorias. */
    public static function isModern(string $model): bool
    {
        return ! preg_match('/^gemini-[12](\.|-)/', $model);
    }

    private function declaration(array $tool): array
    {
        $declaration = ['name' => $tool['name'], 'description' => $tool['description']];
        $schema = $this->schema($tool['parameters'] ?? []);
        if (! empty($schema['properties'])) {
            $declaration['parameters'] = $schema;
        }

        return $declaration;
    }

    /** Google acepta un subconjunto de JSON Schema: se quitan las claves que rechaza. */
    private function schema(mixed $node): mixed
    {
        if ($node instanceof \stdClass) {
            $node = (array) $node;
        }
        if (! is_array($node)) {
            return $node;
        }

        unset($node['additionalProperties'], $node['$schema']);
        foreach ($node as $key => $value) {
            if ($key === 'properties') {
                $node[$key] = array_map(fn ($v) => $this->schema($v), (array) $value);
            } elseif ($key === 'items') {
                $node[$key] = $this->schema($value);
            }
        }

        return $node;
    }

    /** Convierte el historial interno a `contents` (roles user / model). */
    private function contents(array $messages): array
    {
        $contents = [];
        foreach ($messages as $m) {
            [$role, $parts] = match ($m['role']) {
                'assistant' => ['model', $this->assistantParts($m)],
                'tool' => ['user', [['functionResponse' => [
                    'name' => (string) ($m['name'] ?? ''),
                    'response' => $this->toolResult($m['content'] ?? ''),
                ]]]],
                default => ['user', $this->userParts($m)],
            };
            if (! $parts) {
                continue;
            }

            // Los resultados de herramientas de una misma vuelta van juntos, y los roles deben alternar.
            $last = count($contents) - 1;
            if ($last >= 0 && $contents[$last]['role'] === $role) {
                $contents[$last]['parts'] = array_merge($contents[$last]['parts'], $parts);
            } else {
                $contents[] = ['role' => $role, 'parts' => $parts];
            }
        }

        // La conversación debe empezar con el usuario.
        while ($contents && $contents[0]['role'] !== 'user') {
            array_shift($contents);
        }

        return $contents;
    }

    private function userParts(array $m): array
    {
        $parts = [];
        if (filled($m['content'] ?? null)) {
            $parts[] = ['text' => (string) $m['content']];
        }
        foreach ($m['images'] ?? [] as $img) {
            $parts[] = ['inlineData' => ['mimeType' => $img['mime'], 'data' => $img['data']]];
        }

        return $parts;
    }

    private function assistantParts(array $m): array
    {
        if (! empty($m['raw']['gemini_parts'])) {
            return $m['raw']['gemini_parts'];
        }

        $parts = [];
        if (filled($m['content'] ?? null)) {
            $parts[] = ['text' => (string) $m['content']];
        }
        foreach (array_values($m['tool_calls'] ?? []) as $i => $call) {
            $part = ['functionCall' => ['name' => $call['name'], 'args' => (object) ($call['arguments'] ?? [])]];
            if ($i === 0) {
                $part['thoughtSignature'] = self::DUMMY_SIGNATURE;
            }
            $parts[] = $part;
        }

        return $parts;
    }

    /** Google exige que el resultado de una herramienta sea un objeto. */
    private function toolResult(mixed $content): array|object
    {
        $decoded = is_string($content) ? json_decode($content, true) : $content;
        if (is_array($decoded) && $decoded !== [] && ! array_is_list($decoded)) {
            return $decoded;
        }

        return ['result' => $decoded ?? (string) $content];
    }
}
