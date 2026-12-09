<?php

namespace App\Http\Controllers\Audit;

use App\Http\Controllers\Controller;
use App\Models\AiSetting;
use App\Models\Audit;
use App\Models\AuditQuestion;
use App\Services\Audit\AgentMetricsService;
use App\Services\Audit\LiveKit;
use Illuminate\Http\Request;
use Inertia\Inertia;

/**
 * Sala de voz de una auditoría. El supervisor la usa dentro de la sesión;
 * los operadores invitados entran por aquí y solo ven sus propios números.
 */
class AuditRoomController extends Controller
{
    public function show(Request $request, Audit $audit, AgentMetricsService $metrics, LiveKit $livekit)
    {
        $user = $request->user();
        abort_unless($audit->canJoin($user), 403);
        if ($user->can('audit')) {
            return redirect()->route('audits.show', $audit);
        }

        return Inertia::render('Audit/Room', [
            'audit' => [
                'id' => $audit->id,
                'title' => $audit->title,
                'period_from' => $audit->period_from,
                'period_to' => $audit->period_to,
                'status' => $audit->status,
                'creator' => $audit->creator()->value('nombre'),
            ],
            'me' => $metrics->range($audit->period_from, $audit->period_to, $user->id)->first(),
            'answers' => $audit->questions()->where('status', 'ok')->oldest('id')->get()->map(fn (AuditQuestion $q) => self::answer($q)),
            'voice' => ['configured' => $livekit->configured()],
        ]);
    }

    /** Pase para entrar a la sala de voz. */
    public function token(Request $request, Audit $audit, LiveKit $livekit)
    {
        $user = $request->user();
        abort_unless($audit->canJoin($user), 403);
        abort_unless($audit->isOpen(), 422, 'La auditoría ya está cerrada.');
        abort_unless($livekit->configured(), 503, 'La sala de voz no está configurada: faltan las credenciales de LiveKit.');

        return response()->json([
            'url' => $livekit->url(),
            'token' => $livekit->token($user, $audit, $user->can('audit')),
            'identity' => LiveKit::identity($user),
        ]);
    }

    /** Lo que ve toda la sala de una respuesta del asistente (sin costos ni detalles internos). */
    public static function answer(AuditQuestion $q, ?string $askedBy = null): array
    {
        return [
            'id' => $q->id,
            'question' => $q->question,
            'answer' => $q->answer,
            'status' => $q->status,
            'tools' => collect($q->tool_calls ?? [])->pluck('name')->unique()->values(),
            'asked_by' => $askedBy ?? $q->user?->nombre,
            'created_at' => $q->created_at?->toIso8601String(),
        ];
    }

    /** Si hay llave de transcripción, el supervisor puede preguntar hablando. */
    public static function canDictate(): bool
    {
        return filled(AiSetting::current()->resolvedTranscriptionKey());
    }
}
