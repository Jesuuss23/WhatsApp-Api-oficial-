<?php

namespace App\Http\Controllers\Audit;

use App\Http\Controllers\Controller;
use App\Jobs\SummarizeDailyChatsJob;
use App\Models\AiSetting;
use App\Models\AuditSetting;
use App\Models\DailyConversationSummary;
use App\Models\PeriodSummary;
use App\Models\User;
use App\Services\Audit\AgentMetricsService;
use App\Services\Audit\DailyChatMetrics;
use App\Services\Audit\PeriodSummarizer;
use App\Support\Audit;
use App\Support\ConversationPresenter;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Inertia\Inertia;

/** Reportes → Resúmenes diarios: qué se habló cada día, quién atendió y cómo le fue a cada operador. */
class DailySummaryController extends Controller
{
    public function index(Request $request, AgentMetricsService $agents)
    {
        $settings = AuditSetting::current();
        $yesterday = now(DailyChatMetrics::TZ)->subDay()->toDateString();
        $filters = $request->validate([
            'date' => 'nullable|date_format:Y-m-d',
            'user_id' => 'nullable|integer',
            'sentiment' => 'nullable|string|in:'.implode(',', array_keys(DailyConversationSummary::SENTIMENTS)),
            'outcome' => 'nullable|string|in:'.implode(',', array_keys(DailyConversationSummary::OUTCOMES)),
            'human' => 'nullable|in:0,1',
            'from' => 'nullable|date_format:Y-m-d',
            'to' => 'nullable|date_format:Y-m-d',
        ]);
        $date = $filters['date'] ?? ($settings->last_run_date ?: $yesterday);
        [$weekStart] = PeriodSummarizer::weekBounds($date);
        $from = $filters['from'] ?? $weekStart;
        $to = $filters['to'] ?? $date;

        $day = DailyConversationSummary::where('date', $date);
        $rows = (clone $day)
            ->with(['contact:id,whatsapp_id,nombre_whatsapp,nombre_personalizado', 'user:id,nombre'])
            ->when($filters['user_id'] ?? null, fn ($q, $u) => $q->where('user_id', $u))
            ->when($filters['sentiment'] ?? null, fn ($q, $v) => $q->where('sentiment', $v))
            ->when($filters['outcome'] ?? null, fn ($q, $v) => $q->where('outcome', $v))
            ->when(isset($filters['human']), fn ($q) => $q->where('human_intervened', (bool) $filters['human']))
            ->orderByRaw("CASE WHEN sentiment = 'negativo' THEN 0 WHEN outcome IN ('reclamo','pendiente','sin_respuesta') THEN 1 ELSE 2 END")
            ->orderByDesc('customer_messages')
            ->paginate(30)->withQueryString()
            ->through(fn (DailyConversationSummary $r) => [
                'id' => $r->id,
                'conversation_id' => $r->conversation_id,
                'contact' => $r->contact ? ConversationPresenter::contactName($r->contact) : '—',
                'channel' => $r->channel,
                'agent' => $r->user?->nombre,
                'customer_messages' => $r->customer_messages,
                'agent_messages' => $r->agent_messages,
                'ai_messages' => $r->ai_messages,
                'human_intervened' => $r->human_intervened,
                'first_response_seconds' => $r->first_agent_response_seconds ?? $r->first_response_seconds,
                'unanswered' => $r->unanswered,
                'orders_created' => $r->orders_created,
                'orders_amount' => $r->orders_amount,
                'topic' => $r->topic,
                'reason' => $r->reason,
                'sentiment' => $r->sentiment,
                'outcome' => $r->outcome,
                'summary' => $r->summary,
                'ai_status' => $r->ai_status,
            ]);

        $firstResponse = (clone $day)->whereNotNull('first_agent_response_seconds')->avg('first_agent_response_seconds');

        $monthStart = now(DailyChatMetrics::TZ)->startOfMonth()->toDateString();
        $canManage = $request->user()->can('audit.manage');

        return Inertia::render('Reports/DailySummaries', [
            'filters' => ['date' => $date, 'from' => $from, 'to' => $to] + array_intersect_key($filters, array_flip(['user_id', 'sentiment', 'outcome', 'human'])),
            'kpis' => [
                'chats' => (clone $day)->count(),
                'with_human' => (clone $day)->where('human_intervened', true)->count(),
                'only_ai' => (clone $day)->where('human_intervened', false)->where('ai_messages', '>', 0)->count(),
                'unanswered' => (clone $day)->where('unanswered', true)->count(),
                'negative' => (clone $day)->where('sentiment', 'negativo')->count(),
                'orders' => (int) (clone $day)->sum('orders_created'),
                'sales' => round((float) (clone $day)->sum('orders_amount'), 2),
                'first_response_avg' => $firstResponse !== null ? (int) round($firstResponse) : null,
                'top_reasons' => (clone $day)->whereNotNull('reason')->selectRaw('reason, COUNT(*) as total')->groupBy('reason')
                    ->orderByDesc('total')->limit(6)->get()->map(fn ($r) => ['reason' => $r->reason, 'total' => (int) $r->total]),
            ],
            'rows' => $rows,
            'operators' => $agents->range($from, $to),
            'periods' => PeriodSummary::with('user:id,nombre')
                ->when($filters['user_id'] ?? null, fn ($q, $u) => $q->where('user_id', $u))
                ->orderByDesc('period_start')->orderByRaw('user_id IS NOT NULL')->limit(30)->get()
                ->map(fn (PeriodSummary $p) => [
                    'id' => $p->id,
                    'period' => $p->period,
                    'period_start' => $p->period_start,
                    'period_end' => $p->period_end,
                    'who' => $p->user?->nombre ?? 'Todo el equipo',
                    'metrics' => $p->metrics,
                    'top_reasons' => $p->top_reasons,
                    'summary' => $p->summary,
                    'ai_status' => $p->ai_status,
                ]),
            'agents' => User::whereIn('id', DailyConversationSummary::where('date', '>=', Carbon::parse($date)->subDays(60)->toDateString())->whereNotNull('user_id')->distinct()->select('user_id'))
                ->orderBy('nombre')->get(['id', 'nombre'])->map(fn ($u) => ['id' => $u->id, 'name' => $u->nombre]),
            'sentiments' => DailyConversationSummary::SENTIMENTS,
            'outcomes' => DailyConversationSummary::OUTCOMES,
            'canManage' => $canManage,
            'settings' => [
                'summaries_enabled' => $settings->summaries_enabled,
                'period_summaries_enabled' => $settings->period_summaries_enabled,
                'summary_model' => $settings->summary_model,
                'assistant_model' => $settings->assistant_model,
                'assistant_name' => $settings->assistantName(),
                'chats_per_request' => $settings->chats_per_request,
                'last_run_at' => $settings->last_run_at?->toIso8601String(),
                'last_run_date' => $settings->last_run_date,
                'last_error' => $canManage ? $settings->last_error : null,
                'model_options' => AiSetting::MODEL_OPTIONS[AiSetting::current()->provider] ?? [],
                'main_model' => AiSetting::current()->resolvedModel(),
                'has_ai' => filled(AiSetting::current()->resolvedApiKey()),
                'month_cost' => round((float) DailyConversationSummary::where('date', '>=', $monthStart)->sum('cost')
                    + (float) PeriodSummary::where('period_start', '>=', $monthStart)->sum('cost'), 4),
                'assistant_month_cost' => round((float) \App\Models\AuditQuestion::where('created_at', '>=', \App\Services\Ai\AiBudget::monthStart())->sum('cost'), 4),
            ],
        ]);
    }

    public function update(Request $request)
    {
        $data = $request->validate([
            'summaries_enabled' => 'required|boolean',
            'period_summaries_enabled' => 'required|boolean',
            'summary_model' => 'nullable|string|max:100',
            'assistant_model' => 'nullable|string|max:100',
            'assistant_name' => ['sometimes', 'required', 'string', 'min:2', 'max:30', 'regex:/^[\pL ]+$/u'],
            'chats_per_request' => 'required|integer|min:1|max:20',
        ]);
        AuditSetting::current()->update($data);
        Audit::log('audit.settings_updated', null, $data);

        return back()->with('success', 'Ajustes de los resúmenes guardados.');
    }

    /** Vuelve a calcular un día (y lo que falte resumir). */
    public function run(Request $request)
    {
        $data = $request->validate(['date' => 'required|date_format:Y-m-d|before_or_equal:'.now(DailyChatMetrics::TZ)->toDateString()]);
        SummarizeDailyChatsJob::dispatch($data['date']);
        Audit::log('audit.summaries_run', null, $data);

        return back()->with('success', 'Calculando el resumen del '.Carbon::parse($data['date'])->format('d/m/Y').'. Recarga en unos minutos.');
    }
}
