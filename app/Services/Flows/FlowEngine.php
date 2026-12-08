<?php

namespace App\Services\Flows;

use App\Jobs\ExecuteFlowRunJob;
use App\Models\Conversation;
use App\Models\Flow;
use App\Models\FlowRun;
use App\Models\FlowRunStep;
use App\Models\Message;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Motor de ejecución de flujos. Cada ejecución guarda en base de datos en qué
 * nodo va, así las esperas de horas o días sobreviven a reinicios.
 */
class FlowEngine
{
    /** Profundidad de la ejecución en curso: un flujo que dispara otro (al etiquetar, por ejemplo). */
    public static ?int $depth = null;

    public function __construct(protected NodeExecutor $executor) {}

    /**
     * Inicia un flujo para una conversación. Devuelve null si los límites lo impiden.
     */
    public function start(Flow $flow, Conversation $conversation, array $event = [], bool $test = false, ?array $graph = null): ?FlowRun
    {
        $limits = config('flows.limits');
        $depth = (int) ($event['depth'] ?? (self::$depth === null ? 0 : self::$depth + 1));

        // Los flujos son automatizaciones: van solo por la línea oficial, nunca por un número personal (Evolution).
        if ($conversation->personal_account_id) {
            return null;
        }

        if (! $test) {
            if ($flow->status !== 'active' || ! $flow->publishedVersion) {
                return null;
            }
            if ($depth > $limits['max_trigger_depth']) {
                return null;
            }
            // Estados de la conversación en los que el flujo no arranca (por ejemplo, si atiende un asesor).
            if (in_array($conversation->estado, (array) ($flow->trigger_config['skip_states'] ?? []), true)) {
                return null;
            }
            $previous = FlowRun::where('flow_id', $flow->id)->where('conversation_id', $conversation->id)->where('is_test', false);
            if ((clone $previous)->whereIn('status', FlowRun::ACTIVE)->exists()) {
                return null;
            }
            if ($flow->reentry === 'once' && (clone $previous)->exists()) {
                return null;
            }
            if ($flow->reentry === 'cooldown' && (clone $previous)->where('created_at', '>', now()->subMinutes(max(1, $flow->cooldown_minutes)))->exists()) {
                return null;
            }
            $recent = FlowRun::where('conversation_id', $conversation->id)->where('created_at', '>', now()->subHour())->count();
            if ($recent >= $limits['max_runs_per_conversation_hour']) {
                return null;
            }
        }

        $graph = $test ? ($graph ?? $flow->draft_graph ?? []) : $flow->publishedVersion->graph;
        $trigger = collect($graph['nodes'] ?? [])->firstWhere('type', 'trigger');
        if (! $trigger) {
            return null;
        }

        $run = FlowRun::create([
            'flow_id' => $flow->id,
            'flow_version_id' => $test ? null : $flow->published_version_id,
            'conversation_id' => $conversation->id,
            'status' => 'running',
            'is_test' => $test,
            'graph' => $test ? $graph : null,
            'variables' => [],
            'trigger_data' => array_merge(array_filter($this->triggerData($trigger, $event)), ['depth' => $depth]),
        ]);

        $this->log($run, $trigger, 'ok', null, $run->is_test ? 'Prueba manual' : (NodeCatalog::TRIGGERS[$trigger['data']['event'] ?? ''] ?? null));
        $run->update(['current_node_id' => $this->nextNode($graph, $trigger['id'], 'next')]);

        ExecuteFlowRunJob::dispatch($run->id)->afterCommit();

        return $run;
    }

    /** Datos del disparador que se guardan en la ejecución. */
    private function triggerData(array $triggerNode, array $data): array
    {
        return [
            'event' => $data['event'] ?? ($triggerNode['data']['event'] ?? null),
            'message_id' => $data['message_id'] ?? null,
            'message_text' => isset($data['message_text']) ? Str::limit((string) $data['message_text'], 1000) : null,
            'referral' => $data['referral'] ?? null,
            'order_id' => $data['order_id'] ?? null,
            'tag_id' => $data['tag_id'] ?? null,
        ];
    }

    /**
     * Ejecuta nodos hasta terminar o llegar a una espera.
     *
     * @param  bool  $resume  true cuando se reanuda un nodo que esperaba
     */
    public function execute(FlowRun $run, bool $resume = false, ?Message $reply = null): void
    {
        $lock = Cache::lock("flow-run:{$run->id}", 60);
        if (! $lock->get()) {
            return;
        }
        $outerDepth = self::$depth;

        try {
            $run->refresh();
            if (! in_array($run->status, FlowRun::ACTIVE, true)) {
                return;
            }

            $graph = $run->resolveGraph();
            $conversation = $run->conversation()->with('contact')->first();
            if (! $conversation || ! $conversation->contact) {
                $this->finish($run, 'cancelled', 'La conversación ya no existe.');

                return;
            }

            self::$depth = (int) ($run->trigger_data['depth'] ?? 0);

            if ($resume) {
                if ($run->status !== 'waiting') {
                    return;
                }
                $node = $this->node($graph, $run->current_node_id);
                if (! $node) {
                    $this->finish($run, 'failed', 'El nodo en espera ya no existe en el flujo.');

                    return;
                }
                if (! in_array($node['type'], NodeCatalog::WAITING, true)) {
                    // Pausa antes de un nodo normal (ejecuciones migradas): se continúa desde él.
                    $run->fill(['status' => 'running', 'waiting_for' => null, 'wait_until' => null])->save();
                    $this->loop($run, $graph, $conversation);

                    return;
                }
                $output = $this->executor->resumeOutput($node, $run, $reply);
                $vars = $run->variables ?? [];
                unset($vars['_visits']);
                if ($reply) {
                    $vars['_reply'] = (string) $reply->texto_cuerpo;
                }
                $run->fill(['variables' => $vars, 'status' => 'running', 'waiting_for' => null, 'wait_until' => null]);
                $this->log($run, $node, 'ok', $output, $reply ? 'Respondió: '.Str::limit((string) $reply->texto_cuerpo, 80) : 'Se cumplió el tiempo');
                $run->current_node_id = $this->nextNode($graph, $node['id'], $output);
                $run->save();
            } elseif ($run->status !== 'running') {
                return;
            }

            $this->loop($run, $graph, $conversation);
        } catch (\Throwable $e) {
            report($e);
            $this->finish($run, 'failed', 'Error interno: '.Str::limit($e->getMessage(), 200));
        } finally {
            self::$depth = $outerDepth;
            $lock->release();
        }
    }

    private function loop(FlowRun $run, array $graph, Conversation $conversation): void
    {
        $limits = config('flows.limits');

        while (true) {
            if (! $run->current_node_id) {
                $this->finish($run, 'completed');

                return;
            }

            $node = $this->node($graph, $run->current_node_id);
            if (! $node) {
                $this->finish($run, 'failed', 'Una conexión apunta a un nodo que no existe.');

                return;
            }

            // Corta bucles: el mismo nodo varias veces sin esperar, o demasiados pasos.
            $vars = $run->variables ?? [];
            $vars['_visits'][$node['id']] = ($vars['_visits'][$node['id']] ?? 0) + 1;
            $run->variables = $vars;
            $run->steps_count++;

            if ($vars['_visits'][$node['id']] > $limits['max_node_visits'] || $run->steps_count > $limits['max_steps_per_run']) {
                $this->log($run, $node, 'error', null, 'Bucle detectado');
                $this->finish($run, 'failed', 'Se detuvo el flujo: pasó demasiadas veces por «'.NodeCatalog::label($node).'» (posible bucle).');

                return;
            }

            if ($this->sendsMessages($node) && ($reason = $this->sendLimitReached($run, $conversation))) {
                $this->log($run, $node, 'error', null, $reason);
                $this->finish($run, 'failed', $reason);

                return;
            }

            $ctx = FlowContext::build($run, $conversation);
            $result = $this->executor->run($node, $run, $conversation, $ctx);
            $run->messages_sent += $result->sent;

            if ($result->error) {
                $this->log($run, $node, 'error', null, $result->error);
                $this->finish($run, 'failed', $result->error);

                return;
            }

            if ($result->waitFor) {
                $this->log($run, $node, 'waiting', null, $result->detail);
                $run->fill([
                    'status' => 'waiting',
                    'waiting_for' => $result->waitFor,
                    'wait_until' => $result->waitUntil,
                ])->save();

                return;
            }

            $this->log($run, $node, 'ok', $result->output, $result->detail);
            $run->current_node_id = $this->nextNode($graph, $node['id'], $result->output ?? 'next');
            $run->save();
            $conversation->refresh();
        }
    }

    private function sendsMessages(array $node): bool
    {
        return in_array($node['type'], ['send_text', 'send_template', 'send_media', 'send_buttons', 'send_list', 'ai_reply', 'payment_link'], true);
    }

    private function sendLimitReached(FlowRun $run, Conversation $conversation): ?string
    {
        $limits = config('flows.limits');

        if ($run->messages_sent >= $limits['max_messages_per_run']) {
            return "Se detuvo el flujo: llegó al máximo de {$limits['max_messages_per_run']} mensajes por ejecución.";
        }

        $lastHour = Message::where('conversation_id', $conversation->id)->where('origin', 'automation')
            ->where('created_at', '>', now()->subHour())->count();
        if ($lastHour >= $limits['max_messages_per_conversation_hour']) {
            return 'Se detuvo el flujo: esta conversación ya recibió demasiados mensajes automáticos en la última hora.';
        }

        return null;
    }

    public function cancel(FlowRun $run, string $reason = 'Cancelado manualmente'): void
    {
        if (in_array($run->status, FlowRun::ACTIVE, true)) {
            $this->finish($run, 'cancelled', $reason);
        }
    }

    private function finish(FlowRun $run, string $status, ?string $error = null): void
    {
        $vars = $run->variables ?? [];
        unset($vars['_visits']);

        $run->fill([
            'status' => $status,
            'error' => $error ? Str::limit($error, 490) : null,
            'waiting_for' => null,
            'wait_until' => null,
            'variables' => $vars,
            'finished_at' => now(),
        ])->save();
    }

    private function log(FlowRun $run, array $node, string $status, ?string $output, ?string $detail): void
    {
        FlowRunStep::create([
            'flow_run_id' => $run->id,
            'node_id' => (string) $node['id'],
            'node_type' => (string) $node['type'],
            'label' => Str::limit(NodeCatalog::label($node), 115),
            'status' => $status,
            'output' => $output,
            'detail' => $detail ? Str::limit($detail, 490) : null,
        ]);
    }

    public function node(array $graph, ?string $id): ?array
    {
        return $id === null ? null : collect($graph['nodes'] ?? [])->first(fn ($n) => (string) ($n['id'] ?? '') === $id);
    }

    public function nextNode(array $graph, string $from, string $output): ?string
    {
        $edge = collect($graph['edges'] ?? [])->first(fn ($e) => (string) ($e['source'] ?? '') === $from
            && ((string) ($e['sourceHandle'] ?? '') ?: 'next') === $output);

        return $edge ? (string) $edge['target'] : null;
    }
}
