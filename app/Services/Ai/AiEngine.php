<?php

namespace App\Services\Ai;

use App\Models\AiSetting;
use App\Models\AiTurn;
use App\Services\Ai\Drivers\AiDriver;
use App\Services\Ai\Drivers\AnthropicDriver;
use App\Services\Ai\Drivers\GeminiDriver;
use App\Services\Ai\Drivers\OpenAiDriver;

/**
 * Ejecuta un turno de la IA: llama al proveedor, resuelve las herramientas
 * que pida (hasta MAX_ROUNDS) y registra todo en ai_turns.
 */
class AiEngine
{
    public const MAX_ROUNDS = 6;

    public function __construct(
        private AiToolbox $toolbox,
        private PromptBuilder $prompts,
    ) {}

    public function driverFor(AiSetting $settings): AiDriver
    {
        $key = $settings->resolvedApiKey();
        if (blank($key)) {
            throw new AiException('Falta la llave del proveedor de IA. Configúrala en Configuración de IA → Motor.');
        }

        return match ($settings->provider) {
            'anthropic' => new AnthropicDriver($key),
            'gemini' => new GeminiDriver($key),
            default => new OpenAiDriver($key),
        };
    }

    /**
     * @param  array  $messages  historial en formato interno (ver AiDriver)
     */
    public function run(AiSetting $settings, array $messages, TurnContext $ctx, array $triggerIds = [], ?\App\Models\AiPromptVersion $promptOverride = null): AiTurn
    {
        $started = microtime(true);
        $version = $promptOverride ?? $settings->activePrompt;
        $toolLog = [];
        $inTokens = 0;
        $outTokens = 0;
        $cacheRead = 0;
        $cacheWrite = 0;
        $reply = null;
        $input = self::redactImages($messages);

        $turn = new AiTurn([
            'conversation_id' => $ctx->conversation?->id,
            'is_simulation' => $ctx->simulation,
            'prompt_version_id' => $version?->exists ? $version->id : null,
            'provider' => $settings->provider,
            'model' => $settings->resolvedModel(),
            'trigger_message_ids' => $triggerIds,
            'input' => $input,
        ]);

        try {
            $driver = $this->driverFor($settings);
            $system = $this->prompts->parts($settings, $version, $ctx);
            $messages = self::withClock($messages);
            $options = $this->options($settings);
            $tools = AiToolbox::definitions();

            for ($round = 1; $round <= self::MAX_ROUNDS; $round++) {
                // Última vuelta: mismas herramientas (no rompe la caché), pero debe contestar con texto.
                $response = $driver->chat($system, $messages, $tools, $options + ['final' => $round === self::MAX_ROUNDS]);
                $inTokens += $response->inputTokens;
                $outTokens += $response->outputTokens;
                $cacheRead += $response->cacheReadTokens;
                $cacheWrite += $response->cacheWriteTokens;

                if (! $response->wantsTools()) {
                    $reply = trim((string) $response->text);
                    break;
                }

                $messages[] = ['role' => 'assistant', 'content' => $response->text, 'tool_calls' => $response->toolCalls, 'raw' => $response->raw];

                foreach ($response->toolCalls as $call) {
                    $result = $this->toolbox->execute($call['name'], $call['arguments'], $ctx);
                    $toolLog[] = ['name' => $call['name'], 'arguments' => $call['arguments'], 'result' => $result];
                    $messages[] = [
                        'role' => 'tool',
                        'tool_call_id' => $call['id'],
                        'name' => $call['name'],
                        'content' => json_encode($result, JSON_UNESCAPED_UNICODE),
                    ];
                }
            }

            $turn->fill([
                'status' => 'ok',
                'reply' => $reply,
                'tool_calls' => $toolLog,
            ]);
        } catch (\Throwable $e) {
            $turn->fill([
                'status' => 'error',
                'error' => mb_substr($e->getMessage(), 0, 2000),
                'tool_calls' => $toolLog,
            ]);

            throw $e;
        } finally {
            $turn->fill([
                'input_tokens' => $inTokens,
                'output_tokens' => $outTokens,
                'cache_read_tokens' => $cacheRead,
                'cache_write_tokens' => $cacheWrite,
                'cost' => $settings->costFor($inTokens, $outTokens, $cacheRead, $cacheWrite),
                'duration_ms' => (int) ((microtime(true) - $started) * 1000),
            ])->save();
            AiBudget::afterTurn($turn);
        }

        return $turn;
    }

    /**
     * Texto libre sin herramientas (por ejemplo, mensajes de automatizaciones).
     */
    public function complete(AiSetting $settings, string $system, string $prompt, ?int $conversationId = null): string
    {
        $started = microtime(true);
        $turn = new AiTurn([
            'conversation_id' => $conversationId,
            'provider' => $settings->provider,
            'model' => $settings->resolvedModel(),
            'input' => [['role' => 'user', 'content' => $prompt]],
        ]);

        try {
            $response = $this->driverFor($settings)->chat($system, [['role' => 'user', 'content' => $prompt]], [], $this->options($settings));
            $turn->fill([
                'status' => 'ok',
                'reply' => $response->text,
                'input_tokens' => $response->inputTokens,
                'output_tokens' => $response->outputTokens,
                'cache_read_tokens' => $response->cacheReadTokens,
                'cache_write_tokens' => $response->cacheWriteTokens,
                'cost' => $settings->costFor($response->inputTokens, $response->outputTokens, $response->cacheReadTokens, $response->cacheWriteTokens),
            ]);

            return trim((string) $response->text);
        } catch (\Throwable $e) {
            $turn->fill(['status' => 'error', 'error' => mb_substr($e->getMessage(), 0, 2000)]);

            throw $e;
        } finally {
            $turn->fill(['duration_ms' => (int) ((microtime(true) - $started) * 1000)])->save();
            AiBudget::afterTurn($turn);
        }
    }

    private function options(AiSetting $settings): array
    {
        return [
            'model' => $settings->resolvedModel(),
            'temperature' => $settings->temperature,
            'max_tokens' => $settings->max_output_tokens,
            'effort' => $settings->ai_effort ?: 'low',
        ];
    }

    /**
     * La hora va al final del último mensaje del cliente y no en el prompt de sistema:
     * así el prompt queda idéntico entre mensajes y se lee de la caché.
     */
    private static function withClock(array $messages): array
    {
        for ($i = count($messages) - 1; $i >= 0; $i--) {
            if (($messages[$i]['role'] ?? '') === 'user') {
                $content = trim((string) ($messages[$i]['content'] ?? ''));
                $messages[$i]['content'] = ($content !== '' ? $content."\n\n" : '').PromptBuilder::clockNote();
                break;
            }
        }

        return $messages;
    }

    private static function redactImages(array $messages): array
    {
        return array_map(function ($m) {
            if (! empty($m['images'])) {
                $m['images'] = count($m['images']).' imagen(es)';
            }

            return $m;
        }, $messages);
    }
}
