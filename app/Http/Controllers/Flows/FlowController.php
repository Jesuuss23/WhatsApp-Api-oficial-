<?php

namespace App\Http\Controllers\Flows;

use App\Http\Controllers\Controller;
use App\Models\Automation;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Flow;
use App\Models\FlowRun;
use App\Models\FlowVersion;
use App\Models\Role;
use App\Models\Tag;
use App\Models\User;
use App\Services\Flows\FlowContext;
use App\Services\Flows\FlowEngine;
use App\Services\Flows\FlowService;
use App\Services\Flows\FlowValidator;
use App\Services\Flows\NodeCatalog;
use App\Support\Uploads;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

class FlowController extends Controller
{
    public function index()
    {
        $flows = Flow::with('publishedVersion:id,version')
            ->withCount([
                'runs as active_runs' => fn ($q) => $q->whereIn('status', FlowRun::ACTIVE)->where('is_test', false),
                'runs as week_runs' => fn ($q) => $q->where('created_at', '>', now()->subWeek())->where('is_test', false),
                'runs as week_failed' => fn ($q) => $q->where('created_at', '>', now()->subWeek())->where('status', 'failed')->where('is_test', false),
            ])
            ->orderByDesc('updated_at')
            ->get()
            ->map(fn (Flow $f) => [
                'id' => $f->id,
                'name' => $f->name,
                'description' => $f->description,
                'status' => $f->status,
                'trigger' => NodeCatalog::TRIGGERS[$f->trigger_type] ?? null,
                'version' => $f->publishedVersion?->version,
                'unpublished' => $f->hasUnpublishedChanges(),
                'active_runs' => $f->active_runs,
                'week_runs' => $f->week_runs,
                'week_failed' => $f->week_failed,
                'updated_at' => $f->updated_at?->diffForHumans(),
            ]);

        return Inertia::render('Flows/Index', [
            'flows' => $flows,
            'legacyAutomations' => Automation::whereDoesntHave('flow')->count(),
        ]);
    }

    public function store(Request $request)
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:120']]);

        $flow = Flow::create([
            'name' => $data['name'],
            'draft_graph' => FlowService::emptyGraph(),
            'created_by' => $request->user()->id,
        ]);

        return redirect()->route('flows.edit', $flow);
    }

    public function edit(Request $request, Flow $flow)
    {
        $highlight = null;
        if ($runId = $request->integer('run')) {
            $run = $flow->runs()->with('steps')->find($runId);
            $highlight = $run ? ['run' => $run->id, 'nodes' => $run->steps->pluck('node_id')->unique()->values(), 'version' => $run->version?->version] : null;
            $graph = $run?->resolveGraph();
        }

        return Inertia::render('Flows/Editor', [
            'flow' => [
                'id' => $flow->id,
                'name' => $flow->name,
                'description' => $flow->description,
                'status' => $flow->status,
                'reentry' => $flow->reentry,
                'cooldown_minutes' => $flow->cooldown_minutes,
                'pause_ai' => $flow->pause_ai,
                'version' => $flow->publishedVersion?->version,
                'unpublished' => $flow->hasUnpublishedChanges(),
            ],
            'graph' => $graph ?? $flow->draft_graph ?? FlowService::emptyGraph(),
            'readonly' => (bool) $highlight,
            'highlight' => $highlight,
            'versions' => $flow->versions()->with('publisher:id,name')->limit(20)->get()->map(fn (FlowVersion $v) => [
                'id' => $v->id,
                'version' => $v->version,
                'note' => $v->note,
                'by' => $v->publisher?->name,
                'at' => $v->created_at?->timezone(config('flows.timezone'))->format('d/m/Y H:i'),
                'current' => $v->id === $flow->published_version_id,
            ]),
            'catalog' => [
                'types' => NodeCatalog::TYPES,
                'triggers' => NodeCatalog::TRIGGERS,
                'fields' => FlowContext::FIELDS,
                'orderStatuses' => config('flows.order_statuses'),
                'conversationStatuses' => config('flows.conversation_statuses'),
                'severities' => config('alerts.severities'),
                'limits' => config('flows.limits'),
            ],
            'tags' => Tag::orderBy('nombre')->get(['id', 'nombre', 'color_hex']),
            'users' => User::where('activo', true)->orderBy('name')->get(['id', 'name']),
            'roles' => Role::where('nombre', '!=', config('permissions.super_role'))->orderBy('nombre')->pluck('nombre'),
        ]);
    }

    /** Guarda el borrador (lo llama el editor al guardar). */
    public function update(Request $request, Flow $flow, FlowValidator $validator)
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:500'],
            'reentry' => ['required', Rule::in(['always', 'once', 'cooldown'])],
            'cooldown_minutes' => ['nullable', 'integer', 'min:0', 'max:525600'],
            'pause_ai' => ['required', 'boolean'],
            'graph' => ['required', 'array'],
            'graph.nodes' => ['present', 'array', 'max:'.config('flows.limits.max_nodes')],
            'graph.edges' => ['present', 'array', 'max:'.(config('flows.limits.max_nodes') * 4)],
        ]);

        $graph = FlowService::clean($data['graph']);
        abort_if(strlen(json_encode($graph)) > 500_000, 422, 'El flujo es demasiado grande.');

        $flow->update([
            'name' => $data['name'],
            'description' => $data['description'] ?? null,
            'reentry' => $data['reentry'],
            'cooldown_minutes' => (int) ($data['cooldown_minutes'] ?? 0),
            'pause_ai' => $data['pause_ai'],
            'draft_graph' => $graph,
        ]);

        return response()->json([
            'saved' => true,
            'unpublished' => $flow->fresh()->hasUnpublishedChanges(),
            ...$validator->validate($graph),
        ]);
    }

    public function publish(Request $request, Flow $flow, FlowService $service)
    {
        $note = $request->validate(['note' => ['nullable', 'string', 'max:200']])['note'] ?? null;
        $version = $service->publish($flow, $request->user(), $note);

        return back()->with('success', "Versión {$version->version} publicada. El flujo está activo.");
    }

    public function restore(Request $request, Flow $flow, FlowVersion $version, FlowService $service)
    {
        abort_unless($version->flow_id === $flow->id, 404);
        $new = $service->restore($flow, $version, $request->user());

        return back()->with('success', "Se restauró la versión {$version->version} como versión {$new->version}.");
    }

    public function toggle(Flow $flow)
    {
        if ($flow->status === 'active') {
            $flow->update(['status' => 'paused']);

            return back()->with('success', 'Flujo pausado. Las ejecuciones en curso se detienen en su próxima espera.');
        }

        if (! $flow->published_version_id) {
            return back()->with('error', 'Primero publica el flujo.');
        }

        $flow->update(['status' => 'active']);

        return back()->with('success', 'Flujo activado.');
    }

    public function duplicate(Request $request, Flow $flow)
    {
        $copy = Flow::create([
            'name' => mb_substr($flow->name.' (copia)', 0, 120),
            'description' => $flow->description,
            'draft_graph' => $flow->draft_graph,
            'reentry' => $flow->reentry,
            'cooldown_minutes' => $flow->cooldown_minutes,
            'pause_ai' => $flow->pause_ai,
            'created_by' => $request->user()->id,
        ]);

        return redirect()->route('flows.edit', $copy);
    }

    public function destroy(Flow $flow)
    {
        $flow->delete();

        return redirect()->route('flows.index')->with('success', 'Flujo eliminado.');
    }

    /** "Probar con este contacto": corre el borrador con una conversación real. */
    public function test(Request $request, Flow $flow, FlowEngine $engine, FlowValidator $validator)
    {
        $data = $request->validate(['conversation_id' => ['required', 'integer', 'exists:conversations,id']]);

        $graph = FlowService::clean($flow->draft_graph ?? []);
        $errors = $validator->validate($graph)['errors'];
        if ($errors) {
            return response()->json(['message' => $errors[0]['message']], 422);
        }

        // Una prueba anterior en curso con la misma conversación se cancela.
        FlowRun::where('flow_id', $flow->id)->where('conversation_id', $data['conversation_id'])
            ->where('is_test', true)->whereIn('status', FlowRun::ACTIVE)->get()
            ->each(fn ($r) => $engine->cancel($r, 'Reemplazada por una prueba nueva'));

        // Los flujos son solo de la línea oficial: tampoco se prueban en un chat de un número personal.
        $conversation = Conversation::findOrFail($data['conversation_id']);
        if ($conversation->personal_account_id) {
            return response()->json(['message' => 'Los flujos solo funcionan con la línea oficial: elige un chat de la API de WhatsApp.'], 422);
        }

        $run = $engine->start($flow, $conversation, ['event' => 'test'], true, $graph);

        return response()->json(['run_id' => $run?->id]);
    }

    public function conversations(Request $request)
    {
        $q = trim((string) $request->query('q', ''));

        $contacts = Contact::query()
            ->when($q !== '', fn ($query) => $query->where(fn ($w) => $w->where('nombre_whatsapp', 'like', "%{$q}%")
                ->orWhere('nombre_personalizado', 'like', "%{$q}%")
                ->orWhere('whatsapp_id', 'like', "%{$q}%")))
            // Solo chats de la línea oficial: ni las pruebas usan números personales (Evolution).
            ->whereHas('conversations', fn ($c) => $c->whereNull('personal_account_id'))
            ->where('whatsapp_id', 'not like', '%@%')
            ->orderByDesc('updated_at')
            ->limit(10)
            ->get();

        return response()->json($contacts->map(function (Contact $c) {
            $conversation = $c->conversations()->whereNull('personal_account_id')->latest('id')->first();

            return [
                'conversation_id' => $conversation->id,
                'name' => $c->nombre_personalizado ?: $c->nombre_whatsapp ?: $c->whatsapp_id,
                'phone' => $c->whatsapp_id,
                'estado' => $conversation->estado,
            ];
        }));
    }

    public function upload(Request $request)
    {
        $request->validate(['file' => ['required', 'file', Uploads::MIMES, 'max:16384']]);
        $file = $request->file('file');
        $path = \App\Support\MediaStore::putUpload($file, \App\Support\MediaStore::APP, 'flows');

        return response()->json([
            'path' => $path,
            'filename' => mb_substr($file->getClientOriginalName(), 0, 120),
            'media_type' => str_starts_with((string) $file->getMimeType(), 'image/') ? 'image'
                : (str_starts_with((string) $file->getMimeType(), 'video/') ? 'video' : 'document'),
        ]);
    }

    public function importAutomations(FlowService $service)
    {
        $count = 0;
        foreach (Automation::whereDoesntHave('flow')->get() as $automation) {
            $service->importAutomation($automation);
            $count++;
        }

        return back()->with('success', "{$count} automatizaciones convertidas en flujos.");
    }
}
