<?php

namespace App\Services\Audit;

use App\Models\AgentDailyMetric;
use App\Models\AiSetting;
use App\Models\AuditSetting;
use App\Models\DailyConversationSummary;
use App\Models\PeriodSummary;
use App\Services\Ai\AiBudget;
use App\Services\Ai\AiEngine;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Informes en escalera: la semana se arma con los resúmenes diarios (ya cortos)
 * y el mes con las semanas. Los números salen de SQL; la IA solo redacta.
 * Una fila por operador y una del equipo (user_id null).
 */
class PeriodSummarizer
{
    public const MAX_DAILY_LINES = 80;

    public const SYSTEM = <<<'TXT'
Eres un auditor interno de atención al cliente. Con las métricas y los resúmenes que recibes, escribe en español un informe breve para el jefe:
1. Una línea con el desempeño general del periodo.
2. "Fortalezas:" 2 o 3 viñetas.
3. "Problemas repetidos:" 2 o 3 viñetas (reclamos, demoras, chats sin responder), con ejemplos concretos.
4. "Recomendaciones:" 2 o 3 viñetas accionables.
Máximo 220 palabras. No inventes datos que no estén en lo que recibes. Los tiempos están en segundos: exprésalos en minutos.
TXT;

    public function __construct(private AiEngine $engine, private AgentMetricsService $metrics) {}

    public static function weekBounds(string $anyDate): array
    {
        $d = Carbon::parse($anyDate);

        return [$d->copy()->startOfWeek(Carbon::MONDAY)->toDateString(), $d->copy()->endOfWeek(Carbon::SUNDAY)->toDateString()];
    }

    public static function monthBounds(string $anyDate): array
    {
        $d = Carbon::parse($anyDate);

        return [$d->copy()->startOfMonth()->toDateString(), $d->copy()->endOfMonth()->toDateString()];
    }

    /** @return int informes guardados */
    public function generate(string $period, string $start, string $end): int
    {
        $userIds = AgentDailyMetric::whereBetween('date', [$start, $end])->distinct()->pluck('user_id');
        $count = 0;
        foreach ($userIds->prepend(null) as $userId) {
            $this->generateOne($period, $start, $end, $userId);
            $count++;
        }

        return $count;
    }

    public function generateOne(string $period, string $start, string $end, ?int $userId): PeriodSummary
    {
        $days = AgentDailyMetric::whereBetween('date', [$start, $end])->when($userId, fn ($q) => $q->where('user_id', $userId))->get();
        $daily = DailyConversationSummary::whereBetween('date', [$start, $end])->when($userId, fn ($q) => $q->where('user_id', $userId));

        $metrics = AgentMetricsService::totals($days) + [
            'chats' => (clone $daily)->count(),
            'with_human' => (clone $daily)->where('human_intervened', true)->count(),
            'unanswered' => (clone $daily)->where('unanswered', true)->count(),
        ];
        if (! $userId) {
            // Del equipo: los chats y pedidos que atendió solo la IA también cuentan.
            $metrics['orders_closed'] = (int) (clone $daily)->sum('orders_created');
            $metrics['sales_amount'] = round((float) (clone $daily)->sum('orders_amount'), 2);
        }
        $topReasons = (clone $daily)->whereNotNull('reason')
            ->selectRaw('reason, COUNT(*) as total')->groupBy('reason')->orderByDesc('total')->limit(8)
            ->pluck('total', 'reason')->map(fn ($v) => (int) $v)->all();

        $row = PeriodSummary::firstOrNew(['period' => $period, 'period_start' => $start, 'user_id' => $userId]);
        $row->fill(['period_end' => $end, 'metrics' => $metrics, 'top_reasons' => $topReasons]);

        $settings = AuditSetting::current();
        $ai = $settings->aiSettings();
        // Sin resúmenes diarios (ni semanas, para el mes) no hay nada que redactar: solo métricas.
        $material = (clone $daily)->where('ai_status', 'ok')->exists()
            || ($period === 'month' && PeriodSummary::where('period', 'week')->where('user_id', $userId)->whereBetween('period_start', [Carbon::parse($start)->subDays(6)->toDateString(), $end])->whereNotNull('summary')->exists());
        if (! $settings->summaries_enabled || ! $settings->period_summaries_enabled || blank($ai->resolvedApiKey()) || ! $material) {
            $row->fill(['ai_status' => $material ? 'off' : 'skipped'])->save();

            return $row;
        }
        if (AiBudget::isPaused(AiSetting::current())) {
            $row->fill(['ai_status' => 'budget'])->save();

            return $row;
        }

        $prompt = $this->prompt($period, $start, $end, $userId, $metrics, $topReasons, $daily);
        $before = \App\Models\AiTurn::max('id') ?? 0;
        try {
            $ai = clone $ai;
            $ai->max_output_tokens = 700;
            $ai->temperature = 0.3;
            $summary = $this->engine->complete($ai, self::SYSTEM, $prompt);
            $turn = \App\Models\AiTurn::where('id', '>', $before)->latest('id')->first();
            $row->fill(['summary' => mb_substr(trim($summary), 0, 5000), 'ai_status' => 'ok', 'cost' => (float) ($turn?->cost ?? 0)]);
        } catch (\Throwable $e) {
            report($e);
            $row->fill(['ai_status' => 'error']);
        }
        $row->save();

        return $row;
    }

    private function prompt(string $period, string $start, string $end, ?int $userId, array $metrics, array $topReasons, $daily): string
    {
        $who = $userId ? 'Operador: '.(\App\Models\User::find($userId)?->nombre ?? $userId) : 'Todo el equipo';
        $head = ($period === 'week' ? 'Semana' : 'Mes')." del {$start} al {$end}. {$who}.\n"
            .'Métricas: '.json_encode($metrics, JSON_UNESCAPED_UNICODE)."\n"
            .'Motivos más frecuentes: '.json_encode($topReasons, JSON_UNESCAPED_UNICODE)."\n";

        if ($period === 'month') {
            // El mes lee las semanas, no los chats.
            $weeks = PeriodSummary::where('period', 'week')->where('user_id', $userId)
                ->whereBetween('period_start', [Carbon::parse($start)->subDays(6)->toDateString(), $end])
                ->whereNotNull('summary')->orderBy('period_start')->get();
            if ($weeks->isNotEmpty()) {
                return $head."\nResúmenes semanales:\n".$weeks->map(fn ($w) => "- Semana del {$w->period_start}: ".mb_substr($w->summary, 0, 1500))->implode("\n");
            }
        }

        return $head."\nResúmenes diarios de chats (fecha | resultado | sentimiento | resumen):\n".$this->dailyLines($daily);
    }

    /** Primero los chats con problemas (reclamos, negativos, pendientes), luego el resto. */
    private function dailyLines($daily): string
    {
        $rows = (clone $daily)->whereNotNull('summary')->where('ai_status', 'ok')
            ->get(['date', 'outcome', 'sentiment', 'topic', 'summary']);

        $priority = fn ($r) => ($r->sentiment === 'negativo' ? 0 : 2) + (in_array($r->outcome, ['reclamo', 'pendiente', 'sin_respuesta'], true) ? 0 : 1);

        return $rows->sortBy($priority)->take(self::MAX_DAILY_LINES)->sortBy('date')
            ->map(fn ($r) => "- {$r->date} | {$r->outcome} | {$r->sentiment} | ".mb_substr((string) $r->summary, 0, 220))
            ->implode("\n");
    }
}
