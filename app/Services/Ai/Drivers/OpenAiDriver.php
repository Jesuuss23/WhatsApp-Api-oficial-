<?php

namespace App\Services\Ai\Drivers;

use App\Services\Ai\AiException;
use App\Services\Ai\AiResponse;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

class OpenAiDriver implements AiDriver
{
    public const URL = 'https://api.openai.com/v1/chat/completions';

    public function __construct(private string $apiKey) {}

    public function chat(string|array $system, array $messages, array $tools, array $options): AiResponse
    {
        if (is_array($system)) {
            $system = implode("\n\n", array_filter([$system['stable'] ?? '', $system['dynamic'] ?? '']));
        }

        $payload = [
            'model' => $options['model'],
            'temperature' => $options['temperature'] ?? 0.4,
            'max_tokens' => $options['max_tokens'] ?? 800,
            'messages' => array_merge(
                [['role' => 'system', 'content' => $system]],
                array_map(fn ($m) => $this->convert($m), $messages),
            ),
        ];

        if ($tools) {
            $payload['tools'] = array_map(fn ($t) => [
                'type' => 'function',
                'function' => [
                    'name' => $t['name'],
                    'description' => $t['description'],
                    'parameters' => $t['parameters'],
                ],
            ], $tools);
            if (! empty($options['final'])) {
                $payload['tool_choice'] = 'none';
            }
        }

        try {
            $response = Http::withToken($this->apiKey)
                ->timeout($options['timeout'] ?? 45)
                ->acceptJson()
                ->post(self::URL, $payload);
        } catch (ConnectionException $e) {
            throw new AiException('No se pudo conectar con OpenAI: '.$e->getMessage(), true);
        }

        if ($response->failed()) {
            throw AiException::fromHttp('OpenAI', $response->status(), $response->body());
        }

        $message = $response->json('choices.0.message') ?? [];
        $calls = [];
        foreach ($message['tool_calls'] ?? [] as $call) {
            $calls[] = [
                'id' => $call['id'],
                'name' => $call['function']['name'] ?? '',
                'arguments' => json_decode($call['function']['arguments'] ?? '{}', true) ?: [],
            ];
        }

        // OpenAI cachea solo y cuenta lo cacheado dentro de prompt_tokens.
        $cached = (int) $response->json('usage.prompt_tokens_details.cached_tokens', 0);

        return new AiResponse(
            $message['content'] ?? null,
            $calls,
            max(0, (int) $response->json('usage.prompt_tokens', 0) - $cached),
            (int) $response->json('usage.completion_tokens', 0),
            $cached,
        );
    }

    private function convert(array $m): array
    {
        return match ($m['role']) {
            'user' => [
                'role' => 'user',
                'content' => empty($m['images'])
                    ? (string) $m['content']
                    : array_merge(
                        [['type' => 'text', 'text' => (string) $m['content']]],
                        array_map(fn ($img) => [
                            'type' => 'image_url',
                            'image_url' => ['url' => 'data:'.$img['mime'].';base64,'.$img['data']],
                        ], $m['images']),
                    ),
            ],
            'assistant' => array_filter([
                'role' => 'assistant',
                'content' => $m['content'] ?? null,
                'tool_calls' => empty($m['tool_calls']) ? null : array_map(fn ($c) => [
                    'id' => $c['id'],
                    'type' => 'function',
                    'function' => ['name' => $c['name'], 'arguments' => json_encode((object) $c['arguments'])],
                ], $m['tool_calls']),
            ], fn ($v) => $v !== null) + ['content' => null],
            'tool' => [
                'role' => 'tool',
                'tool_call_id' => $m['tool_call_id'],
                'content' => (string) $m['content'],
            ],
        };
    }
}
