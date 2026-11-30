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

    public function chat(string $system, array $messages, array $tools, array $options): AiResponse
    {
        $payload = [
            'model' => $options['model'],
            'max_tokens' => $options['max_tokens'] ?? 800,
            'temperature' => $options['temperature'] ?? 0.4,
            'system' => $system,
            'messages' => $this->convert($messages),
        ];

        if ($tools) {
            $payload['tools'] = array_map(fn ($t) => [
                'name' => $t['name'],
                'description' => $t['description'],
                'input_schema' => $t['parameters'],
            ], $tools);
        }

        try {
            $response = Http::withHeaders([
                'x-api-key' => $this->apiKey,
                'anthropic-version' => '2023-06-01',
            ])->timeout($options['timeout'] ?? 45)->acceptJson()->post(self::URL, $payload);
        } catch (ConnectionException $e) {
            throw new AiException('No se pudo conectar con Anthropic: '.$e->getMessage(), true);
        }

        if ($response->failed()) {
            throw AiException::fromHttp('Anthropic', $response->status(), $response->body());
        }

        $text = [];
        $calls = [];
        foreach ($response->json('content', []) as $block) {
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

        return new AiResponse(
            $text ? implode("\n", $text) : null,
            $calls,
            (int) $response->json('usage.input_tokens', 0),
            (int) $response->json('usage.output_tokens', 0),
        );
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
                'assistant' => array_merge(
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
}
