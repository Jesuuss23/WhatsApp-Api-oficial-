<?php

namespace App\Services\Flows;

use App\Models\Automation;
use App\Models\AutomationConversationProgress;
use App\Models\Flow;
use App\Models\FlowRun;
use App\Models\FlowVersion;
use App\Models\Message;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * Publicación y versiones de flujos, y conversión de las automatizaciones antiguas.
 */
class FlowService
{
    public function __construct(protected FlowValidator $validator) {}

    public static function emptyGraph(): array
    {
        return [
            'nodes' => [[
                'id' => 'trigger',
                'type' => 'trigger',
                'position' => ['x' => 80, 'y' => 160],
                'data' => ['event' => 'keyword', 'keywords' => [], 'match' => 'contains', 'skip_states' => ['humano']],
            ]],
            'edges' => [],
        ];
    }

    /** Deja solo lo que el motor necesita del grafo que manda el editor. */
    public static function clean(array $graph): array
    {
        return [
            'nodes' => collect($graph['nodes'] ?? [])->filter(fn ($n) => is_array($n) && isset($n['id'], $n['type']))->map(fn ($n) => [
                'id' => (string) $n['id'],
                'type' => (string) $n['type'],
                'position' => ['x' => round((float) ($n['position']['x'] ?? 0)), 'y' => round((float) ($n['position']['y'] ?? 0))],
                'data' => is_array($n['data'] ?? null) ? $n['data'] : [],
            ])->values()->all(),
            'edges' => collect($graph['edges'] ?? [])->filter(fn ($e) => is_array($e) && isset($e['source'], $e['target']))->map(fn ($e) => [
                'id' => (string) ($e['id'] ?? $e['source'].'-'.$e['target']),
                'source' => (string) $e['source'],
                'target' => (string) $e['target'],
                'sourceHandle' => (string) (($e['sourceHandle'] ?? null) ?: 'next'),
            ])->values()->all(),
        ];
    }

    public function publish(Flow $flow, ?User $user = null, ?string $note = null): FlowVersion
    {
        $graph = self::clean($flow->draft_graph ?? []);
        $result = $this->validator->validate($graph);

        if ($result['errors']) {
            throw ValidationException::withMessages(['graph' => collect($result['errors'])->pluck('message')->unique()->values()->all()]);
        }

        return DB::transaction(function () use ($flow, $graph, $user, $note) {
            $version = FlowVersion::create([
                'flow_id' => $flow->id,
                'version' => (int) $flow->versions()->max('version') + 1,
                'graph' => $graph,
                'note' => $note,
                'published_by' => $user?->id,
            ]);

            $trigger = collect($graph['nodes'])->firstWhere('type', 'trigger');
            $flow->update([
                'published_version_id' => $version->id,
                'status' => 'active',
                'trigger_type' => $trigger['data']['event'],
                'trigger_config' => $trigger['data'],
                // Un programado nuevo puede volver a dispararse.
                'last_scheduled_at' => null,
            ]);

            return $version;
        });
    }

    /** Vuelve el borrador a una versión anterior y la publica. */
    public function restore(Flow $flow, FlowVersion $version, ?User $user = null): FlowVersion
    {
        $flow->update(['draft_graph' => $version->graph]);

        return $this->publish($flow, $user, "Restaurada desde la versión {$version->version}");
    }

    // ------------------------------------------------------------------
    // Migración de automatizaciones por pasos
    // ------------------------------------------------------------------

    public function importAutomation(Automation $automation): Flow
    {
        if ($existing = Flow::where('migrated_from_automation_id', $automation->id)->first()) {
            return $existing;
        }

        $steps = $automation->steps()->orderBy('step_order')->get()->values();
        $nodes = [[
            'id' => 'trigger',
            'type' => 'trigger',
            'position' => ['x' => 0, 'y' => 0],
            'data' => [
                'event' => 'tag_added',
                'tag_ids' => array_map('intval', $automation->tag_ids ?? []),
                'include_existing' => true,
                // Como antes: no corría con la IA a cargo ni en conversaciones cerradas.
                'skip_states' => ['bot', 'cerrada'],
            ],
        ]];
        $edges = [];
        $prev = ['trigger', 'next'];
        $y = 140;
        $stepEntry = [];

        $connect = function (string $id, string $type, array $data, ?string $out = 'next') use (&$nodes, &$edges, &$prev, &$y) {
            $nodes[] = ['id' => $id, 'type' => $type, 'position' => ['x' => 0, 'y' => $y], 'data' => $data];
            $edges[] = ['id' => "{$prev[0]}-{$id}", 'source' => $prev[0], 'target' => $id, 'sourceHandle' => $prev[1]];
            $prev = [$id, $out];
            $y += 140;
        };

        foreach ($steps as $i => $step) {
            if ($i > 0) {
                $stopOnReply = (bool) ($steps[$i - 1]->stop_on_response ?? true);
                $delay = max(0, (int) $step->delay_minutes);

                if ($stopOnReply) {
                    $connect("wait{$step->step_order}", 'wait', ['mode' => 'reply', 'amount' => max(1, $delay), 'unit' => 'minutes', 'label' => "Esperar {$delay} min (se detiene si responde)"], 'timeout');
                } elseif ($delay > 0) {
                    $connect("wait{$step->step_order}", 'wait', ['mode' => 'duration', 'amount' => $delay, 'unit' => 'minutes']);
                }
            }

            $stepEntry[$step->step_order] = null;
            $first = count($nodes);

            if ($step->use_ia_for_message) {
                $instruction = $step->ia_prompt ?: 'Escribe un mensaje breve y amable para retomar la conversación.';
                if ($step->message_text) {
                    $instruction .= "\n\nMensaje base sugerido: {$step->message_text}";
                }
                $connect("send{$step->step_order}", 'ai_reply', ['mode' => 'generate', 'instruction' => $instruction, 'label' => "Paso {$step->step_order} (IA)"]);
            } elseif (filled($step->message_text)) {
                $connect("send{$step->step_order}", 'send_text', array_filter([
                    'text' => $step->message_text,
                    'fallback_template' => $step->template_name,
                    'fallback_language' => $step->language ?: 'es',
                    'label' => "Paso {$step->step_order}",
                ]));
            } elseif (filled($step->template_name)) {
                $connect("send{$step->step_order}", 'send_template', ['name' => $step->template_name, 'language' => $step->language ?: 'es', 'params' => [], 'label' => "Paso {$step->step_order}"]);
            }

            if ($step->attachment_path) {
                $mime = \App\Support\MediaStore::exists($step->attachment_path) ? (string) \App\Support\MediaStore::disk($step->attachment_path)->mimeType($step->attachment_path) : '';
                $connect("file{$step->step_order}", 'send_media', [
                    'media_type' => str_starts_with($mime, 'image/') ? 'image' : 'document',
                    'path' => $step->attachment_path,
                    'filename' => basename($step->attachment_path),
                ]);
            }

            $stepEntry[$step->step_order] = $nodes[$first]['id'] ?? null;
        }

        $graph = ['nodes' => $nodes, 'edges' => $edges];

        return DB::transaction(function () use ($automation, $graph, $stepEntry, $steps) {
            $flow = Flow::create([
                'name' => $automation->name,
                'description' => 'Migrado desde la automatización por pasos #'.$automation->id,
                'status' => 'draft',
                'draft_graph' => $graph,
                'reentry' => 'once',
                'pause_ai' => false,
                'migrated_from_automation_id' => $automation->id,
            ]);

            $version = $this->publish($flow);
            if (! $automation->is_active) {
                $flow->update(['status' => 'paused']);
            }

            $this->importProgress($automation, $flow->fresh(), $version, $graph, $stepEntry, $steps->pluck('step_order')->all());
            $automation->update(['is_active' => false]);

            return $flow->fresh();
        });
    }

    /** Conserva en qué paso iba cada conversación para no repetir mensajes. */
    private function importProgress(Automation $automation, Flow $flow, FlowVersion $version, array $graph, array $stepEntry, array $orders): void
    {
        $engine = app(FlowEngine::class);
        $last = end($orders);

        foreach (AutomationConversationProgress::where('automation_id', $automation->id)->where('last_step_order', '!=', 0)->get() as $progress) {
            $base = [
                'flow_id' => $flow->id,
                'flow_version_id' => $version->id,
                'conversation_id' => $progress->conversation_id,
                'variables' => [],
                'trigger_data' => ['event' => 'migrated', 'depth' => 0],
            ];

            $done = $progress->last_step_order === -1 || $progress->last_step_order === $last;
            $nextOrder = collect($orders)->first(fn ($o) => $o > $progress->last_step_order);
            $repliedSince = $progress->last_sent_at && Message::where('conversation_id', $progress->conversation_id)
                ->where('direccion', 'incoming')->where('created_at', '>', $progress->last_sent_at)->exists();
            $prevStep = $automation->steps->firstWhere('step_order', $progress->last_step_order);

            if ($done || ! $nextOrder || ($repliedSince && ($prevStep?->stop_on_response ?? true))) {
                FlowRun::create($base + ['status' => 'completed', 'finished_at' => now(), 'error' => null]);

                continue;
            }

            // Queda esperando antes del siguiente paso, como estaba.
            $waitId = "wait{$nextOrder}";
            $waitNode = $engine->node($graph, $waitId);
            $nextStep = $automation->steps->firstWhere('step_order', $nextOrder);
            $until = ($progress->last_sent_at ?? now())->copy()->addMinutes((int) ($nextStep?->delay_minutes ?? 0));

            FlowRun::create($base + [
                'status' => 'waiting',
                'current_node_id' => $waitNode ? $waitId : $stepEntry[$nextOrder],
                'waiting_for' => $waitNode && ($waitNode['data']['mode'] ?? '') === 'reply' ? 'reply' : 'time',
                'wait_until' => $until,
            ]);
        }
    }
}
