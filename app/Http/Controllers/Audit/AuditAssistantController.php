<?php

namespace App\Http\Controllers\Audit;

use App\Http\Controllers\Controller;
use App\Models\AiSetting;
use App\Models\AuditQuestion;
use App\Models\User;
use App\Services\Audit\AuditAssistantService;
use App\Services\Audit\AuditToolbox;
use App\Services\Audit\DailyChatMetrics;
use App\Services\Audit\PeriodSummarizer;
use App\Services\TranscriptionService;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Inertia\Inertia;

/** Reportes → Auditoría: preguntas al asistente sobre el desempeño del equipo. */
class AuditAssistantController extends Controller
{
    public function index(Request $request)
    {
        $user = $request->user();
        $thread = (string) ($request->query('thread') ?: AuditQuestion::where('user_id', $user->id)->whereNull('audit_id')->latest('id')->value('thread') ?: Str::uuid());
        $today = now(DailyChatMetrics::TZ)->toDateString();
        [$weekStart] = PeriodSummarizer::weekBounds($today);
        $ai = AiSetting::current();

        return Inertia::render('Audit/Assistant', [
            'thread' => $thread,
            'messages' => AuditQuestion::where('user_id', $user->id)->where('thread', $thread)->oldest('id')->limit(50)->get()
                ->map(fn (AuditQuestion $q) => self::present($q)),
            'threads' => AuditQuestion::where('user_id', $user->id)->whereNull('audit_id')
                ->selectRaw('thread, MIN(id) as first_id, MAX(created_at) as last_at, COUNT(*) as total')
                ->groupBy('thread')->orderByDesc('last_at')->limit(15)->get()
                ->map(fn ($t) => [
                    'thread' => $t->thread,
                    'title' => Str::limit((string) AuditQuestion::whereKey($t->first_id)->value('question'), 60),
                    'last_at' => \Illuminate\Support\Carbon::parse($t->last_at)->toIso8601String(),
                    'total' => (int) $t->total,
                ]),
            'operators' => collect(AuditToolbox::operators())->map(fn ($o) => ['id' => $o['id'], 'name' => $o['nombre']]),
            'defaults' => ['from' => $weekStart, 'to' => $today],
            'ready' => filled($ai->resolvedApiKey()),
            'canDictate' => filled($ai->resolvedTranscriptionKey()),
        ]);
    }

    public function ask(Request $request, AuditAssistantService $assistant)
    {
        $data = $request->validate([
            'question' => 'required|string|max:2000',
            'thread' => 'required|string|max:40',
            'from' => 'nullable|date_format:Y-m-d',
            'to' => 'nullable|date_format:Y-m-d|after_or_equal:from',
            'user_id' => 'nullable|integer|exists:users,id',
            'audit_id' => 'nullable|integer|exists:audits,id',
        ]);

        $q = $assistant->ask($request->user(), trim($data['question']), $data['thread'], [
            'from' => $data['from'] ?? null, 'to' => $data['to'] ?? null, 'user_id' => $data['user_id'] ?? null,
        ], $audit = isset($data['audit_id']) ? \App\Models\Audit::find($data['audit_id']) : null);

        // En una sesión abierta la respuesta llega a toda la sala, que la lee en voz alta.
        if ($audit?->isOpen()) {
            rescue(fn () => event(new \App\Events\AuditRoomUpdated($audit->id, 'answer', AuditRoomController::answer($q, $request->user()->nombre))), report: false);
        }

        return response()->json(self::present($q));
    }

    /** Dictado: el audio del micrófono se transcribe con Whisper y vuelve como texto. */
    public function transcribe(Request $request)
    {
        $request->validate(['audio' => 'required|file|max:10240']);
        $key = AiSetting::current()->resolvedTranscriptionKey();
        abort_if(blank($key), 422, 'Falta la llave de transcripción en Ajustes de IA.');

        $file = $request->file('audio');
        $ext = $file->getClientOriginalExtension() ?: 'webm';
        $path = $file->storeAs('tmp', 'audit-'.Str::uuid().'.'.$ext, 'local');
        $full = \Illuminate\Support\Facades\Storage::disk('local')->path($path);
        try {
            $text = (new TranscriptionService($key))->transcribe($full, 'es');
        } finally {
            \Illuminate\Support\Facades\Storage::disk('local')->delete($path);
        }

        abort_if(blank($text), 422, 'No se entendió el audio. Intenta de nuevo.');

        return response()->json(['text' => trim($text)]);
    }

    public static function present(AuditQuestion $q): array
    {
        return [
            'id' => $q->id,
            'question' => $q->question,
            'answer' => $q->answer,
            'status' => $q->status,
            'tools' => collect($q->tool_calls ?? [])->pluck('name')->unique()->values(),
            'context' => $q->context,
            'cost' => $q->cost,
            'created_at' => $q->created_at?->toIso8601String(),
        ];
    }
}
