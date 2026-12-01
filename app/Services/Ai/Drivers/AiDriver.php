<?php

namespace App\Services\Ai\Drivers;

use App\Services\Ai\AiResponse;

/**
 * Formato interno de mensajes (independiente del proveedor):
 *  - ['role' => 'user', 'content' => string, 'images' => [['mime' => ..., 'data' => base64]]]
 *  - ['role' => 'assistant', 'content' => ?string, 'tool_calls' => [['id', 'name', 'arguments' => array]]]
 *  - ['role' => 'tool', 'tool_call_id' => string, 'name' => string, 'content' => string]
 *
 *    (puede traer 'raw': el contenido original del proveedor, que se reenvía tal cual)
 *
 * Herramientas: [['name' => ..., 'description' => ..., 'parameters' => JSON Schema]]
 *
 * $system puede ser un texto o ['stable' => ..., 'dynamic' => ...]: la parte estable
 * (identidad, secciones, reglas) se cachea; la dinámica (datos del cliente) va después.
 *
 * Opciones: model, max_tokens, temperature, effort, timeout y final (última vuelta:
 * se mantienen las herramientas pero el modelo debe contestar con texto).
 */
interface AiDriver
{
    public function chat(string|array $system, array $messages, array $tools, array $options): AiResponse;
}
