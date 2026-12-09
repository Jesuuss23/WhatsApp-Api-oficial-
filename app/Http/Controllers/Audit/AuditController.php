<?php

namespace App\Http\Controllers\Audit;

use App\Http\Controllers\Controller;
use App\Jobs\GenerateAuditMinutesJob;
use App\Models\AiSetting;
use App\Models\Audit;
use App\Models\AuditCommitment;
use App\Models\AuditQuestion;
use App\Services\Audit\AgentMetricsService;
use App\Services\Audit\AuditToolbox;
use App\Services\Audit\DailyChatMetrics;
use App\Services\Audit\LiveKit;
use App\Services\Audit\PeriodSummarizer;
use App\Support\Audit as AuditLog;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Inertia\Inertia;

/**
 * Reportes → Sesiones de auditoría: el supervisor revisa a sus operadores con
 * las métricas y el asistente, y al cerrar queda un acta con compromisos.
 */
class AuditController extends Controller
{
    public function index()
    {
        $lastWeek = now(DailyChatMetrics::TZ)->subWeek()->toDateString();
        [$from, $to] = PeriodSummarizer::weekBounds($lastWeek);

        return Inertia::render('Audit/Sessions', [
            'audits' => Audit::with(['creator:id,nombre', 'participants:id,nombre'])->withCount([
                'commitments', 'commitments as pending_count' => fn ($q) => $q->where('status', 'pending'),
            ])->latest('id')->paginate(20)->through(fn (Audit $a) => [
                'id' => $a->id,
                'title' => $a->title,
                'period_from' => $a->period_from,
                'period_to' => $a->period_to,
                'status' => $a->status,
                'creator' => $a->creator?->nombre,
                'participants' => $a->participants->pluck('nombre'),
                'commitments' => $a->commitments_count,
                'pending' => $a->pending_count,
                'created_at' => $a->created_at?->toIso8601String(),
            ]),
            'operators' => collect(AuditToolbox::operators())->map(fn ($o) => ['id' => $o['id'], 'name' => $o['nombre']]),
            'defaults' => ['from' => $from, 'to' => $to, 'title' => 'Auditoría semanal '.Carbon::parse($from)->format('d/m').' al '.Carbon::parse($to)->format('d/m')],
            'overdue' => AuditCommitment::where('status', 'pending')->whereNotNull('due_date')->where('due_date', '<', now(DailyChatMetrics::TZ)->toDateString())->count(),
        ]);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'title' => 'required|string|max:150',
            'period_from' => 'required|date_format:Y-m-d',
            'period_to' => 'required|date_format:Y-m-d|after_or_equal:period_from',
            'participants' => 'required|array|min:1|max:30',
            'participants.*' => 'integer|exists:users,id',
        ]);

        $audit = Audit::create([
            'title' => $data['title'],
            'period_from' => $data['period_from'],
            'period_to' => $data['period_to'],
            'created_by' => $request->user()->id,
            'started_at' => now(),
        ]);
        $audit->participants()->sync(array_unique($data['participants']));
        AuditLog::log('audit.created', $audit);

        return redirect()->route('audits.show', $audit);
    }

    public function show(Audit $audit, AgentMetricsService $metrics)
    {
        $audit->load(['participants:id,nombre', 'creator:id,nombre']);
        $ids = $audit->participants->pluck('id');
        $range = $metrics->range($audit->period_from, $audit->period_to)->keyBy('user_id');

        return Inertia::render('Audit/Show', [
            'audit' => [
                'id' => $audit->id,
                'title' => $audit->title,
                'period_from' => $audit->period_from,
                'period_to' => $audit->period_to,
                'status' => $audit->status,
                'notes' => $audit->notes,
                'summary' => $audit->summary,
                'operators_review' => $audit->operators_review ?? [],
                'ai_status' => $audit->ai_status,
                'has_transcript' => filled($audit->transcript),
                'transcript' => $audit->transcript,
                'creator' => $audit->creator?->nombre,
                'closed_at' => $audit->closed_at?->toIso8601String(),
                'thread' => $audit->thread(),
            ],
            'participants' => $audit->participants->map(fn ($u) => ['id' => $u->id, 'name' => $u->nombre, 'metrics' => $range[$u->id] ?? null])->values(),
            'previous' => AuditCommitment::with(['user:id,nombre', 'audit:id,title'])
                ->whereIn('user_id', $ids)->where('audit_id', '!=', $audit->id)
                ->where(fn ($q) => $q->where('status', 'pending')->orWhere('reviewed_in_audit_id', $audit->id))
                ->orderBy('due_date')->get()->map(fn ($c) => self::commitment($c)),
            'commitments' => $audit->commitments()->with('user:id,nombre')->orderBy('id')->get()->map(fn ($c) => self::commitment($c)),
            'questions' => $audit->questions()->oldest('id')->get()->map(fn (AuditQuestion $q) => AuditAssistantController::present($q)),
            'canRecord' => filled(AiSetting::current()->resolvedTranscriptionKey()),
            'ready' => filled(AiSetting::current()->resolvedApiKey()),
            'statuses' => AuditCommitment::STATUSES,
            'voice' => [
                'configured' => app(LiveKit::class)->configured(),
                'room_url' => route('audits.room', $audit),
                'assistant_name' => \App\Models\AuditSetting::current()->assistantName(),
            ],
        ]);
    }

    /** Apuntes del supervisor (se guardan solos mientras escribe). */
    public function notes(Request $request, Audit $audit)
    {
        abort_unless($audit->isOpen(), 422, 'La auditoría ya está cerrada.');
        $audit->update($request->validate(['notes' => 'nullable|string|max:20000']));

        return response()->json(['ok' => true]);
    }

    /** Cierra la sesión: guarda el audio (si se grabó) y genera el acta en segundo plano. */
    public function close(Request $request, Audit $audit)
    {
        abort_unless($audit->isOpen(), 422, 'La auditoría ya está cerrada.');
        $data = $request->validate([
            'notes' => 'nullable|string|max:20000',
            'audio' => 'nullable|file|max:40960',
            'recording_seconds' => 'nullable|integer|min:0|max:21600',
        ]);

        $path = null;
        if ($request->hasFile('audio')) {
            $ext = $request->file('audio')->getClientOriginalExtension() ?: 'webm';
            $path = $request->file('audio')->storeAs('audits', 'audit-'.$audit->id.'-'.Str::random(8).'.'.$ext, 'local');
        }

        $audit->update([
            'notes' => $data['notes'] ?? $audit->notes,
            'recording_path' => $path,
            'recording_seconds' => $data['recording_seconds'] ?? null,
            'status' => 'closing',
        ]);
        // Los compromisos anteriores revisados en esta reunión quedan ligados a ella.
        AuditCommitment::whereIn('user_id', $audit->participants()->pluck('users.id'))
            ->where('audit_id', '!=', $audit->id)->where('status', '!=', 'pending')->whereNull('reviewed_in_audit_id')
            ->where('updated_at', '>=', $audit->started_at ?? $audit->created_at)
            ->update(['reviewed_in_audit_id' => $audit->id]);

        GenerateAuditMinutesJob::dispatch($audit->id);
        AuditLog::log('audit.closed', $audit, ['recorded' => (bool) $path]);

        // Se cierra la sala de voz para todos.
        rescue(fn () => event(new \App\Events\AuditRoomUpdated($audit->id, 'closed')), report: false);
        app(LiveKit::class)->deleteRoom($audit);

        return redirect()->route('audits.show', $audit)->with('success', 'Auditoría cerrada. El acta se está generando: recarga en un minuto.');
    }

    /** Vuelve a generar el acta (por ejemplo, si la IA falló). */
    public function regenerate(Audit $audit)
    {
        abort_if($audit->isOpen(), 422, 'Primero cierra la auditoría.');
        $audit->update(['status' => 'closing']);
        GenerateAuditMinutesJob::dispatch($audit->id);

        return back()->with('success', 'Generando el acta otra vez.');
    }

    public function storeCommitment(Request $request, Audit $audit)
    {
        $data = $request->validate([
            'description' => 'required|string|max:500',
            'user_id' => 'nullable|integer|exists:users,id',
            'due_date' => 'nullable|date_format:Y-m-d',
        ]);
        $c = $audit->commitments()->create($data + ['source' => 'manual']);

        return response()->json(self::commitment($c->load('user:id,nombre')));
    }

    public function updateCommitment(Request $request, AuditCommitment $commitment)
    {
        $data = $request->validate([
            'description' => 'sometimes|required|string|max:500',
            'user_id' => 'sometimes|nullable|integer|exists:users,id',
            'due_date' => 'sometimes|nullable|date_format:Y-m-d',
            'status' => 'sometimes|required|in:'.implode(',', array_keys(AuditCommitment::STATUSES)),
            'review_note' => 'sometimes|nullable|string|max:2000',
        ]);
        if (isset($data['status'])) {
            $data['done_at'] = $data['status'] === 'done' ? ($commitment->done_at ?? now()) : null;
        }
        $commitment->update($data);

        return response()->json(self::commitment($commitment->fresh()->load('user:id,nombre')));
    }

    public function destroyCommitment(AuditCommitment $commitment)
    {
        $commitment->delete();

        return response()->json(['ok' => true]);
    }

    /** Mis compromisos: cada operador ve lo que se acordó con él. */
    public function mine(Request $request)
    {
        return Inertia::render('Audit/MyCommitments', [
            'commitments' => AuditCommitment::with('audit:id,title,closed_at')->where('user_id', $request->user()->id)
                ->orderByRaw("CASE status WHEN 'pending' THEN 0 ELSE 1 END")->orderBy('due_date')->latest('id')->limit(100)->get()
                ->map(fn ($c) => self::commitment($c)),
            'statuses' => AuditCommitment::STATUSES,
            // Sesiones abiertas a las que fue invitado: desde aquí entra a la sala de voz.
            'rooms' => Audit::where('status', 'open')
                ->whereHas('participants', fn ($q) => $q->whereKey($request->user()->id))
                ->latest('id')->limit(5)->get(['id', 'title', 'period_from', 'period_to'])
                ->map(fn (Audit $a) => ['id' => $a->id, 'title' => $a->title, 'period' => $a->period_from.' al '.$a->period_to]),
        ]);
    }

    /** El operador marca como cumplido (o vuelve a pendiente) un compromiso suyo. */
    public function markMine(Request $request, AuditCommitment $commitment)
    {
        abort_unless($commitment->user_id === $request->user()->id, 404);
        $data = $request->validate(['done' => 'required|boolean']);
        $commitment->update(['status' => $data['done'] ? 'done' : 'pending', 'done_at' => $data['done'] ? now() : null]);

        return response()->json(self::commitment($commitment->fresh()));
    }

    private static function commitment(AuditCommitment $c): array
    {
        return [
            'id' => $c->id,
            'audit_id' => $c->audit_id,
            'audit' => $c->relationLoaded('audit') ? $c->audit?->title : null,
            'user_id' => $c->user_id,
            'user' => $c->relationLoaded('user') ? $c->user?->nombre : null,
            'description' => $c->description,
            'due_date' => $c->due_date,
            'status' => $c->status,
            'source' => $c->source,
            'review_note' => $c->review_note,
            'overdue' => $c->isOverdue(),
            'done_at' => $c->done_at?->toIso8601String(),
        ];
    }
}
