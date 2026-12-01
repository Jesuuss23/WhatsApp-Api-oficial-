<?php

namespace App\Services\Ai\Drivers;

use App\Services\Ai\AiException;
use App\Services\Ai\AiResponse;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

class AnthropicDriver implements AiDriver
{
    public const URL = 'https://api.anthropic.com/v1/messages';

    public function __construct(private string $apiKey) {}

    /** Modelos de la familia 5: razonamiento adaptativo, sin temperatura, con nivel de esfuerzo. */
    public static function isModern(string $model): bool
    {
        return (bool) preg_match('/^claude-(opus|sonnet|haiku|fable|mythos)-([5-9])/', $model);
    }

    /** Modelos con respaldo automático en el servidor si el modelo principal declina responder. */
    public static function supportsFallbacks(string $model): bool
    {
        return (bool) preg_match('/^claude-(opus-5-5|opus-5|sonnet-5-5|fable-5-1|fable-5-2)(\b|-|$)/', $model);
    }

    public function chat(string|array $system, array $messages, array $tools, array $options): AiResponse
    {
        $model = $options['model'];
        $modern = self::isModern($model);

        $payload = [
            'model' => $model,
            // En los modelos nuevos max_tokens incluye el razonamiento: es un tope de seguridad,
            // no el largo de la respuesta (eso lo fija el prompt). Solo se cobra lo que se usa.
            'max_tokens' => $modern ? max(4096, (int) ($options['max_tokens'] ?? 800)) : ($options['max_tokens'] ?? 800),
            'system' => $this->systemBlocks($system),
            'messages' => $this->convert($messages),
            // Caché automática del historial: cada vuelta del turno y el siguiente mensaje
            // del cliente reutilizan lo ya procesado.
            'cache_control' => ['type' => 'ephemeral'],
        ];

        if ($modern) {
            if (filled($options['effort'] ?? null)) {
                $payload['output_config'] = ['effort' => $options['effort']];
            }
        } else {
            $payload['temperature'] = $options['temperature'] ?? 0.4;
        }

        $headers = [
            'x-api-key' => $this->apiKey,
            'anthropic-version' => '2023-06-01',
        ];
        if (self::supportsFallbacks($model)) {
            $headers['anthropic-beta'] = 'server-side-fallback-2026-07-01';
            $payload['fallbacks'] = 'default';
        }

        if ($tools) {
            $payload['tools'] = array_map(fn ($t) => [
                'name' => $t['name'],
                'description' => $t['description'],
                'input_schema' => $t['parameters'],
            ], $tools);
            // Última vuelta: las herramientas no cambian (cambiarlas rompe la caché y el
            // razonamiento previo); solo se pide que conteste con texto.
            if (! empty($options['final'])) {
                $payload['tool_choice'] = ['type' => 'none'];
            }
        }

        try {
            $response = Http::withHeaders($headers)
                ->timeout($options['timeout'] ?? 60)->acceptJson()->post(self::URL, $payload);
        } catch (ConnectionException $e) {
            throw new AiException('No se pudo conectar con Anthropic: '.$e->getMessage(), true);
        }

        if ($response->failed()) {
            throw AiException::fromHttp('Anthropic', $response->status(), $response->body());
        }

        $stop = $response->json('stop_reason');
        if ($stop === 'refusal') {
            throw new AiException('Claude declinó responder este mensaje.');
        }

        $content = $response->json('content', []);
        $text = [];
        $calls = [];
        foreach ($content as $block) {
            if (($block['type'] ?? '') === 'text') {
                $text[] = $block['text'];
            } elseif (($block['type'] ?? '') === 'tool_use') {
                $calls[] = [
                    'id' => $block['id'],
                    'name' => $block['name'],
                    'arguments' => (array) ($block['input'] ?? []),
                ];
            }
        }

        if ($stop === 'max_tokens' && ! $calls && ! $text) {
            throw new AiException('La respuesta de Claude se cortó antes de terminar.', true);
        }

        return new AiResponse(
            $text ? implode("\n", $text) : null,
            $calls,
            (int) $response->json('usage.input_tokens', 0),
            (int) $response->json('usage.output_tokens', 0),
            (int) $response->json('usage.cache_read_input_tokens', 0),
            (int) $response->json('usage.cache_creation_input_tokens', 0),
            $content,
            $stop,
        );
    }

    /**
     * Parte estable primero, con marca de caché (junto con las herramientas que van antes,
     * es lo que más pesa y casi nunca cambia); después los datos de este cliente.
     */
    private function systemBlocks(string|array $system): array
    {
        if (is_string($system)) {
            $system = ['stable' => $system];
        }

        $blocks = [];
        if (filled($system['stable'] ?? null)) {
            $blocks[] = ['type' => 'text', 'text' => $system['stable'], 'cache_control' => ['type' => 'ephemeral']];
        }
        if (filled($system['dynamic'] ?? null)) {
            $blocks[] = ['type' => 'text', 'text' => $system['dynamic']];
        }

        return $blocks;
    }

    /**
     * Anthropic exige alternar user/assistant y que los resultados de
     * herramientas vayan dentro de un mensaje "user".
     */
    private function convert(array $messages): array
    {
        $out = [];

        foreach ($messages as $m) {
            $role = $m['role'] === 'assistant' ? 'assistant' : 'user';
            $blocks = match ($m['role']) {
                'user' => array_merge(
                    array_map(fn ($img) => [
                        'type' => 'image',
                        'source' => ['type' => 'base64', 'media_type' => $img['mime'], 'data' => $img['data']],
                    ], $m['images'] ?? []),
                    filled($m['content'] ?? null) ? [['type' => 'text', 'text' => (string) $m['content']]] : [],
                ),
                // Contenido original de una vuelta anterior del mismo turno: se reenvía sin tocar,
                // con su razonamiento firmado, para que el modelo no pierda el hilo.
                'assistant' => ! empty($m['raw']) ? self::echoRaw($m['raw']) : array_merge(
                    filled($m['content'] ?? null) ? [['type' => 'text', 'text' => (string) $m['content']]] : [],
                    array_map(fn ($c) => [
                        'type' => 'tool_use',
                        'id' => $c['id'],
                        'name' => $c['name'],
                        'input' => (object) $c['arguments'],
                    ], $m['tool_calls'] ?? []),
                ),
                'tool' => [[
                    'type' => 'tool_result',
                    'tool_use_id' => $m['tool_call_id'],
                    'content' => (string) $m['content'],
                ]],
            };

            if ($blocks === []) {
                continue;
            }

            $last = array_key_last($out);
            if ($last !== null && $out[$last]['role'] === $role) {
                $out[$last]['content'] = array_merge($out[$last]['content'], $blocks);
            } else {
                $out[] = ['role' => $role, 'content' => $blocks];
            }
        }

        // La conversación debe empezar con el usuario.
        while ($out && $out[0]['role'] !== 'user') {
            array_shift($out);
        }

        return $out;
    }

    /** JSON decodifica {} como []: los argumentos vacíos de una herramienta deben volver como objeto. */
    private static function echoRaw(array $blocks): array
    {
        return array_map(function ($b) {
            if (($b['type'] ?? '') === 'tool_use') {
                $b['input'] = (object) ($b['input'] ?? []);
            }

            return $b;
        }, $blocks);
    }
}
