<?php

namespace App\Services\Audit;

use App\Models\AiSetting;
use App\Models\AiTurn;
use App\Models\AuditQuestion;
use App\Models\AuditSetting;
use App\Models\User;
use App\Services\Ai\AiBudget;
use App\Services\Ai\AiEngine;
use Illuminate\Support\Carbon;

/**
 * Asistente de auditoría: responde preguntas del jefe sobre el equipo usando
 * herramientas de solo lectura (AuditToolbox) sobre datos ya resumidos. Recuerda
 * las últimas preguntas del mismo hilo para entender «¿y la semana pasada?».
 */
class AuditAssistantService
{
    public const MAX_ROUNDS = 5;

    public const HISTORY = 4;

    /** Tope de lo que devuelve una herramienta, en caracteres de JSON. */
    public const TOOL_RESULT_CHARS = 14000;

    public function __construct(private AiEngine $engine, private AuditToolbox $toolbox) {}

    /**
     * @param  array{from?: ?string, to?: ?string, user_id?: ?int}  $context  lo elegido en pantalla
     */
    public function ask(User $user, string $question, string $thread, array $context = [], ?\App\Models\Audit $audit = null): AuditQuestion
    {
        $started = microtime(true);
        if ($audit) {
            $thread = $audit->thread();
            $context['from'] = ($context['from'] ?? null) ?: $audit->period_from;
            $context['to'] = ($context['to'] ?? null) ?: $audit->period_to;
        }
        $record = new AuditQuestion(['user_id' => $user->id, 'audit_id' => $audit?->id, 'thread' => $thread, 'question' => $question, 'context' => array_filter($context)]);

        $ai = AuditSetting::current()->assistantAiSettings();
        if (AiBudget::isPaused(AiSetting::current())) {
            $record->fill(['status' => 'budget', 'answer' => 'La IA está pausada porque se llegó al tope de gasto del mes. Puedes subir el tope en Ajustes de IA.'])->save();

            return $record;
        }

        $toolbox = $this->toolbox->forUser($user);
        $messages = $this->history($user, $thread);
        $messages[] = ['role' => 'user', 'content' => $this->withContext($question, $context)];
        $tools = AuditToolbox::definitions();
        $log = [];
        $in = $out = $cacheRead = $cacheWrite = 0;
        $answer = null;

        try {
            $driver = $this->engine->driverFor($ai);
            $options = [
                'model' => $ai->resolvedModel(),
                'temperature' => 0.2,
                'max_tokens' => 2000,
                'effort' => 'low',
            ];
            for ($round = 1; $round <= self::MAX_ROUNDS; $round++) {
                $response = $driver->chat($this->system($ai), $messages, $tools, $options + ['final' => $round === self::MAX_ROUNDS]);
                $in += $response->inputTokens;
                $out += $response->outputTokens;
                $cacheRead += $response->cacheReadTokens;
                $cacheWrite += $response->cacheWriteTokens;

                if (! $response->wantsTools()) {
                    $answer = trim((string) $response->text);
                    break;
                }

                $messages[] = ['role' => 'assistant', 'content' => $response->text, 'tool_calls' => $response->toolCalls, 'raw' => $response->raw];
                foreach ($response->toolCalls as $call) {
                    $result = $toolbox->execute($call['name'], (array) $call['arguments']);
                    $json = json_encode($result, JSON_UNESCAPED_UNICODE);
                    if (mb_strlen($json) > self::TOOL_RESULT_CHARS) {
                        $json = mb_substr($json, 0, self::TOOL_RESULT_CHARS).'… [recortado: pide menos filas o un rango más corto]';
                    }
                    $log[] = ['name' => $call['name'], 'arguments' => $call['arguments']];
                    $messages[] = ['role' => 'tool', 'tool_call_id' => $call['id'], 'name' => $call['name'], 'content' => $json];
                }
            }
            $record->fill(['status' => 'ok', 'answer' => $answer ?: 'No pude armar una respuesta. Intenta preguntarlo de otra forma.']);
        } catch (\Throwable $e) {
            report($e);
            $record->fill(['status' => 'error', 'error' => mb_substr($e->getMessage(), 0, 500), 'answer' => 'No se pudo consultar a la IA. Revisa la llave en Ajustes de IA o inténtalo de nuevo.']);
        }

        $cost = $ai->costFor($in, $out, $cacheRead, $cacheWrite);
        $duration = (int) ((microtime(true) - $started) * 1000);
        $record->fill(['tool_calls' => $log, 'input_tokens' => $in, 'output_tokens' => $out, 'cost' => $cost, 'duration_ms' => $duration])->save();

        // Cuenta en el gasto de la IA igual que el resto.
        $turn = AiTurn::create([
            'provider' => $ai->provider, 'model' => $ai->resolvedModel(), 'status' => $record->status === 'ok' ? 'ok' : 'error',
            'input' => [['role' => 'user', 'content' => '[auditoría] '.mb_substr($question, 0, 500)]],
            'tool_calls' => $log, 'reply' => $record->answer, 'error' => $record->error,
            'input_tokens' => $in, 'output_tokens' => $out, 'cache_read_tokens' => $cacheRead, 'cache_write_tokens' => $cacheWrite,
            'cost' => $cost, 'duration_ms' => $duration,
        ]);
        AiBudget::afterTurn($turn);

        return $record;
    }

    public function system(AiSetting $ai): array
    {
        $now = now(DailyChatMetrics::TZ);
        $operators = collect(AuditToolbox::operators())->map(fn ($o) => "- {$o['id']}: {$o['nombre']}")->implode("\n") ?: '- (todavía no hay operadores con métricas)';
        $business = $ai->business_name ?: 'la empresa';
        $name = \App\Models\AuditSetting::current()->assistantName();

        return [
            'stable' => <<<TXT
Te llamas {$name} y eres el asistente de auditoría interna de {$business}. Hablas con el jefe o supervisor sobre el desempeño del equipo de atención por WhatsApp y teléfono.
Reglas:
- Responde en español, claro y ejecutivo: primero la respuesta, luego 2 a 5 viñetas con datos. Máximo 180 palabras salvo que pidan detalle.
- Usa las herramientas para cada dato. No inventes cifras, nombres ni reclamos. Si no hay datos, dilo.
- Los tiempos vienen en segundos: exprésalos en minutos u horas.
- Cuando menciones un chat concreto, di la fecha y el cliente.
- "Esta semana" es de lunes a hoy; "la semana pasada", de lunes a domingo anteriores; "este mes", del día 1 a hoy.
- Pide el rango más corto que responda la pregunta y filtra por operador cuando la pregunta es de una persona.
- Para juzgar trato, cortesía, tono o si una respuesta fue adecuada, lee los mensajes reales con mensajes_chats (filtra por operador y empieza por solo_problemas). Cita frases cortas como ejemplo, con fecha y cliente. Los resúmenes no bastan para eso.
- Si un resultado dice [recortado], vuelve a consultar con un rango más corto o menos filas antes de responder; no digas que tu respuesta se cortó.
- Solo lees datos: no puedes cambiar nada en el sistema.
- A veces la pregunta llega dictada por voz en una reunión y tus respuestas se leen en voz alta: si la pregunta no tiene sentido o está cortada, pide que la repitan en una frase.
TXT,
            'dynamic' => "Hoy es {$now->copy()->locale('es')->isoFormat('dddd D [de] MMMM [de] YYYY')} ({$now->toDateString()}), hora de Lima {$now->format('H:i')}.\nOperadores (id: nombre):\n{$operators}",
        ];
    }

    /** Últimas preguntas del hilo, solo texto (sin herramientas), para dar continuidad. */
    private function history(User $user, string $thread): array
    {
        return AuditQuestion::where('user_id', $user->id)->where('thread', $thread)->where('status', 'ok')
            ->latest('id')->limit(self::HISTORY)->get()->reverse()
            ->flatMap(fn (AuditQuestion $q) => [
                ['role' => 'user', 'content' => $this->withContext($q->question, $q->context ?? [])],
                ['role' => 'assistant', 'content' => (string) $q->answer],
            ])->values()->all();
    }

    private function withContext(string $question, array $context): string
    {
        $parts = [];
        if (! empty($context['from']) && ! empty($context['to'])) {
            $parts[] = "rango elegido en pantalla: {$context['from']} a {$context['to']}";
        }
        if (! empty($context['user_id'])) {
            $name = User::find($context['user_id'])?->nombre;
            $parts[] = 'operador elegido: '.($name ? "{$name} (id {$context['user_id']})" : "id {$context['user_id']}");
        }

        return $parts ? $question."\n\n(".implode('; ', $parts).')' : $question;
    }
}
