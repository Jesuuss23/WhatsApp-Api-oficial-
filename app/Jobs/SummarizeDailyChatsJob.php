<?php

namespace App\Jobs;

use App\Models\AuditSetting;
use App\Services\Audit\AgentMetricsService;
use App\Services\Audit\ChatSummarizer;
use App\Services\Audit\DailyChatMetrics;
use App\Services\Audit\PeriodSummarizer;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Carbon;

/**
 * Resumen diario (00:15, hora de Lima, para el día anterior): métricas de cada
 * chat con actividad, resumen de la IA, foto por operador y, al cerrar la semana
 * o el mes, sus informes. Se puede volver a correr un día: lo que no cambió no
 * se vuelve a mandar a la IA.
 */
class SummarizeDailyChatsJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 2;

    public int $timeout = 1800;

    public string $date;

    public function __construct(?string $date = null, public bool $periods = true)
    {
        $this->date = $date ?: now(DailyChatMetrics::TZ)->subDay()->toDateString();
    }

    public function middleware(): array
    {
        return [(new WithoutOverlapping('daily-summaries'))->releaseAfter(120)->expireAfter(3600)];
    }

    public function handle(DailyChatMetrics $metrics, ChatSummarizer $summarizer, AgentMetricsService $agents, PeriodSummarizer $periods): void
    {
        $settings = AuditSetting::current();

        try {
            $metrics->build($this->date);
            $summarizer->summarize($this->date);
            $agents->build($this->date);

            if ($this->periods) {
                $day = Carbon::parse($this->date);
                if ($day->isSunday()) {
                    $periods->generate('week', ...PeriodSummarizer::weekBounds($this->date));
                }
                if ($day->isLastOfMonth()) {
                    $periods->generate('month', ...PeriodSummarizer::monthBounds($this->date));
                }
            }

            $settings->forceFill(['last_run_at' => now(), 'last_run_date' => $this->date, 'last_error' => null])->save();
        } catch (\Throwable $e) {
            $settings->forceFill(['last_run_at' => now(), 'last_error' => mb_substr($e->getMessage(), 0, 500)])->save();

            throw $e;
        }
    }
}
