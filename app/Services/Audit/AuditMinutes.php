<?php

namespace App\Services\Audit;

use App\Models\AiSetting;
use App\Models\AiTurn;
use App\Models\Audit;
use App\Models\AuditCommitment;
use App\Models\AuditSetting;
use App\Services\Ai\AiBudget;
use App\Services\Ai\AiEngine;
use App\Services\TranscriptionService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;

/**
 * Acta de una auditoría: transcribe una sola vez el audio de la reunión (si se
 * grabó) y con una sola llamada de IA arma el diagnóstico por operador y los
 * compromisos. El audio se borra después de transcribirlo.
 */
class AuditMinutes
{
    /** Whisper acepta archivos de hasta 25 MB. */
    public const MAX_AUDIO_BYTES = 24 * 1024 * 1024;

    public const TRANSCRIPT_CHARS = 30000;

    public const SYSTEM = <<<'TXT'
Eres el secretario de una reunión de auditoría interna de atención al cliente. Con las métricas, las preguntas al asistente, los apuntes del supervisor y la transcripción, redacta el acta en español.
Responde SOLO con un objeto JSON:
{
  "resumen": "3 a 5 frases con lo más importante de la reunión",
  "operadores": [{"user_id": 0, "fortalezas": ["..."], "cuellos_de_botella": ["..."], "recomendaciones": ["..."]}],
  "compromisos": [{"user_id": 0, "descripcion": "acción concreta y verificable", "fecha_limite": "YYYY-MM-DD o null"}]
}
Reglas: un objeto por operador participante (usa sus ids); 1 a 3 puntos por lista, concretos y basados en los datos; los compromisos solo si se acordaron o se desprenden claramente de la reunión (máximo 8), con user_id del responsable o null si es de todo el equipo. No inventes cifras.
TXT;

    public function __construct(private AiEngine $engine, private AgentMetricsService $metrics) {}

    public function generate(Audit $audit): void
    {
        $this->transcribe($audit);

        $settings = AuditSetting::current();
        $ai = $settings->assistantAiSettings();
        if (blank($ai->resolvedApiKey())) {
            $audit->update(['ai_status' => 'off', 'summary' => $audit->summary ?: $audit->notes]);

            return;
        }
        if (AiBudget::isPaused(AiSetting::current())) {
            $audit->update(['ai_status' => 'budget']);

            return;
        }

        $before = AiTurn::max('id') ?? 0;
        try {
            $ai = clone $ai;
            $ai->max_output_tokens = 2500;
            $ai->temperature = 0.2;
            $reply = $this->engine->complete($ai, self::SYSTEM, $this->prompt($audit));
            $data = self::parse($reply);
            if (! $data || blank($data['resumen'] ?? null)) {
                throw new \RuntimeException('La IA no devolvió un acta válida.');
            }
        } catch (\Throwable $e) {
            report($e);
            $audit->update(['ai_status' => 'error']);

            return;
        }

        $participants = $audit->participants()->pluck('users.id')->map(fn ($id) => (int) $id);
        $names = $audit->participants()->pluck('nombre', 'users.id');

        $review = collect($data['operadores'] ?? [])->filter(fn ($o) => $participants->contains((int) ($o['user_id'] ?? 0)))
            ->map(fn ($o) => [
                'user_id' => (int) $o['user_id'],
                'name' => $names[(int) $o['user_id']] ?? null,
                'strengths' => self::list($o['fortalezas'] ?? []),
                'bottlenecks' => self::list($o['cuellos_de_botella'] ?? []),
                'recommendations' => self::list($o['recomendaciones'] ?? []),
            ])->values()->all();

        // Se reemplazan solo los compromisos que puso la IA (si se regenera el acta).
        $audit->commitments()->where('source', 'ai')->delete();
        foreach (array_slice($data['compromisos'] ?? [], 0, 8) as $c) {
            $description = trim((string) ($c['descripcion'] ?? ''));
            if ($description === '') {
                continue;
            }
            $userId = (int) ($c['user_id'] ?? 0);
            $due = rescue(fn () => Carbon::createFromFormat('Y-m-d', (string) ($c['fecha_limite'] ?? ''))->toDateString(), null, false);
            $audit->commitments()->create([
                'user_id' => $participants->contains($userId) ? $userId : null,
                'description' => mb_substr($description, 0, 500),
                'due_date' => $due && $due >= now('America/Lima')->toDateString() ? $due : null,
                'source' => 'ai',
            ]);
        }

        $turn = AiTurn::where('id', '>', $before)->latest('id')->first();
        $audit->update([
            'summary' => mb_substr(trim((string) $data['resumen']), 0, 4000),
            'operators_review' => $review,
            'ai_status' => 'ok',
            'cost' => round((float) $audit->cost + (float) ($turn?->cost ?? 0), 6),
        ]);
    }

    /** Transcribe el audio de la reunión una sola vez y lo borra. */
    private function transcribe(Audit $audit): void
    {
        $path = $audit->recording_path;
        if (! $path) {
            return;
        }
        $disk = Storage::disk('local');

        try {
            $key = AiSetting::current()->resolvedTranscriptionKey();
            if ($audit->transcript === null && filled($key) && $disk->exists($path)) {
                if ($disk->size($path) > self::MAX_AUDIO_BYTES) {
                    $audit->transcript = '[La grabación supera los 25 MB y no se pudo transcribir.]';
                } else {
                    $audit->transcript = (new TranscriptionService($key))->transcribe($disk->path($path), 'es') ?? '';
                }
            }
        } finally {
            // El audio de los trabajadores no se guarda: solo queda el texto.
            $disk->delete($path);
            $audit->recording_path = null;
            $audit->save();
        }
    }

    public function prompt(Audit $audit): string
    {
        $participants = $audit->participants()->get(['users.id', 'nombre']);
        $metrics = $this->metrics->range($audit->period_from, $audit->period_to)
            ->whereIn('user_id', $participants->pluck('id'))->values();

        $previous = AuditCommitment::with('user:id,nombre')
            ->whereIn('user_id', $participants->pluck('id'))->where('audit_id', '!=', $audit->id)
            ->where(fn ($q) => $q->where('status', 'pending')->orWhere('updated_at', '>=', now()->subDays(45)))
            ->latest('id')->limit(20)->get()
            ->map(fn ($c) => "- [{$c->status}] {$c->user?->nombre}: {$c->description}".($c->due_date ? " (vence {$c->due_date})" : ''));

        $questions = $audit->questions()->where('status', 'ok')->oldest('id')->limit(20)->get()
            ->map(fn ($q) => "P: {$q->question}\nR: ".mb_substr((string) $q->answer, 0, 800));

        $transcript = (string) $audit->transcript;
        if (mb_strlen($transcript) > self::TRANSCRIPT_CHARS) {
            $half = (int) (self::TRANSCRIPT_CHARS / 2);
            $transcript = mb_substr($transcript, 0, $half)."\n[…]\n".mb_substr($transcript, -$half);
        }

        return implode("\n\n", array_filter([
            "Auditoría: {$audit->title}. Periodo revisado: {$audit->period_from} a {$audit->period_to}.",
            'Participantes (user_id: nombre):'."\n".$participants->map(fn ($u) => "- {$u->id}: {$u->nombre}")->implode("\n"),
            'Métricas del periodo (tiempos en segundos): '.json_encode($metrics->all(), JSON_UNESCAPED_UNICODE),
            $previous->isNotEmpty() ? "Compromisos anteriores:\n".$previous->implode("\n") : null,
            $questions->isNotEmpty() ? "Preguntas al asistente durante la reunión:\n".$questions->implode("\n\n") : null,
            filled($audit->notes) ? "Apuntes del supervisor:\n".$audit->notes : null,
            filled($transcript) ? "Transcripción de la reunión:\n".$transcript : null,
        ]));
    }

    public static function parse(string $reply): ?array
    {
        $start = strpos($reply, '{');
        $end = strrpos($reply, '}');
        if ($start === false || $end === false || $end < $start) {
            return null;
        }
        $data = json_decode(substr($reply, $start, $end - $start + 1), true);

        return is_array($data) ? $data : null;
    }

    private static function list($items): array
    {
        return collect(is_array($items) ? $items : [$items])->map(fn ($v) => mb_substr(trim((string) $v), 0, 300))->filter()->take(3)->values()->all();
    }
}
