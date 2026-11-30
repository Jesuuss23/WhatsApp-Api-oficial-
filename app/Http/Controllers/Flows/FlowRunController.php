<?php

namespace App\Http\Controllers\Flows;

use App\Http\Controllers\Controller;
use App\Models\Flow;
use App\Models\FlowRun;
use App\Services\Flows\FlowEngine;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

/**
 * Historial de ejecuciones: por qué nodos pasó cada conversación y dónde falló.
 */
class FlowRunController extends Controller
{
    public function index(Request $request)
    {
        $filters = $request->validate([
            'flow' => ['nullable', 'integer'],
            'status' => ['nullable', Rule::in(['running', 'waiting', 'completed', 'failed', 'cancelled'])],
            'q' => ['nullable', 'string', 'max:60'],
        ]);

        $runs = FlowRun::with(['flow:id,name', 'conversation.contact', 'version:id,version'])
            ->when($filters['flow'] ?? null, fn ($q, $id) => $q->where('flow_id', $id))
            ->when($filters['status'] ?? null, fn ($q, $s) => $q->where('status', $s))
            ->when($filters['q'] ?? null, fn ($q, $term) => $q->whereHas('conversation.contact', fn ($c) => $c
                ->where('nombre_whatsapp', 'like', "%{$term}%")->orWhere('nombre_personalizado', 'like', "%{$term}%")->orWhere('whatsapp_id', 'like', "%{$term}%")))
            ->latest('id')
            ->paginate(30)
            ->withQueryString()
            ->through(fn (FlowRun $r) => self::present($r));

        return Inertia::render('Flows/Runs', [
            'runs' => $runs,
            'filters' => $filters,
            'flows' => Flow::orderBy('name')->get(['id', 'name']),
        ]);
    }

    public function show(FlowRun $run)
    {
        $run->load(['steps', 'flow:id,name', 'conversation.contact', 'version:id,version']);

        return response()->json([
            ...self::present($run),
            'variables' => collect($run->variables ?? [])->reject(fn ($v, $k) => str_starts_with((string) $k, '_') && $k !== '_reply'),
            'steps' => $run->steps->map(fn ($s) => [
                'id' => $s->id,
                'node_id' => $s->node_id,
                'type' => $s->node_type,
                'label' => $s->label,
                'status' => $s->status,
                'output' => $s->output,
                'detail' => $s->detail,
                'at' => $s->created_at?->timezone(config('flows.timezone'))->format('d/m H:i:s'),
            ]),
        ]);
    }

    public function cancel(FlowRun $run, FlowEngine $engine)
    {
        $engine->cancel($run, 'Cancelado por '.request()->user()->name);

        return back()->with('success', 'Ejecución cancelada.');
    }

    public static function present(FlowRun $r): array
    {
        $contact = $r->conversation?->contact;

        return [
            'id' => $r->id,
            'flow' => ['id' => $r->flow_id, 'name' => $r->flow?->name],
            'version' => $r->version?->version,
            'conversation_id' => $r->conversation_id,
            'contact' => $contact ? ($contact->nombre_personalizado ?: $contact->nombre_whatsapp ?: $contact->whatsapp_id) : null,
            'status' => $r->status,
            'is_test' => $r->is_test,
            'error' => $r->error,
            'steps_count' => $r->steps_count,
            'messages_sent' => $r->messages_sent,
            'wait_until' => $r->wait_until?->timezone(config('flows.timezone'))->format('d/m H:i'),
            'started_at' => $r->created_at?->timezone(config('flows.timezone'))->format('d/m/Y H:i'),
            'ago' => $r->created_at?->diffForHumans(),
        ];
    }
}
