<?php

namespace App\Services\Ai\Drivers;

use App\Services\Ai\AiResponse;

/**
 * Formato interno de mensajes (independiente del proveedor):
 *  - ['role' => 'user', 'content' => string, 'images' => [['mime' => ..., 'data' => base64]]]
 *  - ['role' => 'assistant', 'content' => ?string, 'tool_calls' => [['id', 'name', 'arguments' => array]]]
 *  - ['role' => 'tool', 'tool_call_id' => string, 'name' => string, 'content' => string]
 *
 * Herramientas: [['name' => ..., 'description' => ..., 'parameters' => JSON Schema]]
 */
interface AiDriver
{
    public function chat(string $system, array $messages, array $tools, array $options): AiResponse;
}
