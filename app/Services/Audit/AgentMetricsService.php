<?php

namespace App\Services\Audit;

use App\Models\AgentDailyMetric;
use App\Models\Call;
use App\Models\DailyConversationSummary;
use App\Models\Message;
use App\Models\Order;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * Métricas por operador. Cada noche se guarda una foto por operador y día
 * (agent_daily_metrics); un rango de fechas suma esas filas en vez de recorrer
 * miles de mensajes.
 */
class AgentMetricsService
{
    /** Calcula la foto del día de cada operador que trabajó. */
    public function build(string $date): int
    {
        [$from, $to] = DailyChatMetrics::bounds($date);
        $rows = DailyConversationSummary::where('date', $date)->get();

        $messagesSent = Message::whereBetween('created_at', [$from, $to])
            ->where('direccion', 'outgoing')->whereNotNull('user_id')
            ->where(fn ($q) => $q->where('origin', 'agent')->orWhereNull('origin'))
            ->whereHas('conversation', fn ($q) => $q->whereNull('personal_account_id'))
            ->selectRaw('user_id, COUNT(*) as total')->groupBy('user_id')->pluck('total', 'user_id');

        $orders = Order::whereBetween('created_at', [$from, $to])->whereNotNull('user_id')
            ->selectRaw('user_id, COUNT(*) as total, COALESCE(SUM(total),0) as amount')->groupBy('user_id')->get()->keyBy('user_id');

        $calls = Call::whereBetween('answered_at', [$from, $to])->whereNotNull('user_id')
            ->selectRaw('user_id, COUNT(*) as total, COALESCE(SUM(talk_seconds),0) as seconds')->groupBy('user_id')->get()->keyBy('user_id');

        $userIds = collect($rows->pluck('agent_ids')->flatten())
            ->merge($rows->pluck('user_id'))->merge($messagesSent->keys())->merge($orders->keys())->merge($calls->keys())
            ->filter()->map(fn ($id) => (int) $id)->unique()
            ->intersect(User::pluck('id'));

        AgentDailyMetric::where('date', $date)->whereNotIn('user_id', $userIds->all())->delete();

        foreach ($userIds as $userId) {
            $attended = $rows->filter(fn ($r) => in_array($userId, $r->agent_ids ?? [], true));
            $owned = $rows->where('user_id', $userId);
            $times = $owned->pluck('first_agent_response_seconds')->filter(fn ($v) => $v !== null)->sort()->values();

            AgentDailyMetric::updateOrCreate(['date' => $date, 'user_id' => $userId], [
                'chats_attended' => $attended->count(),
                'messages_sent' => (int) ($messagesSent[$userId] ?? 0),
                'first_response_median' => self::median($times),
                'first_response_avg' => $times->isNotEmpty() ? (int) round($times->avg()) : null,
                'first_response_count' => $times->count(),
                'unanswered_chats' => $owned->where('unanswered', true)->count(),
                'orders_closed' => (int) ($orders[$userId]->total ?? 0),
                'sales_amount' => round((float) ($orders[$userId]->amount ?? 0), 2),
                'calls_answered' => (int) ($calls[$userId]->total ?? 0),
                'call_seconds' => (int) ($calls[$userId]->seconds ?? 0),
                'positive' => $owned->where('sentiment', 'positivo')->count(),
                'neutral' => $owned->where('sentiment', 'neutral')->count(),
                'negative' => $owned->where('sentiment', 'negativo')->count(),
            ]);
        }

        return $userIds->count();
    }

    /**
     * Totales de un rango por operador (o de uno solo).
     *
     * @return Collection<int, array>
     */
    public function range(string $from, string $to, ?int $userId = null): Collection
    {
        $rows = AgentDailyMetric::with('user:id,nombre')
            ->whereBetween('date', [$from, $to])
            ->when($userId, fn ($q) => $q->where('user_id', $userId))
            ->get()->groupBy('user_id');

        return $rows->map(fn (Collection $days, $id) => self::totals($days) + [
            'user_id' => (int) $id,
            'name' => $days->first()->user?->nombre ?? 'Usuario '.$id,
        ])->sortByDesc('chats_attended')->values();
    }

    /** Suma de varias filas diarias; el tiempo de respuesta se pondera por cantidad de chats. */
    public static function totals(Collection $days): array
    {
        $weighted = $days->filter(fn ($d) => $d->first_response_avg !== null);
        $count = (int) $weighted->sum('first_response_count');

        return [
            'days_worked' => $days->count(),
            'chats_attended' => (int) $days->sum('chats_attended'),
            'messages_sent' => (int) $days->sum('messages_sent'),
            'first_response_avg' => $count ? (int) round($weighted->sum(fn ($d) => $d->first_response_avg * $d->first_response_count) / $count) : null,
            'first_response_median' => self::median($weighted->pluck('first_response_median')->sort()->values()),
            'unanswered_chats' => (int) $days->sum('unanswered_chats'),
            'orders_closed' => (int) $days->sum('orders_closed'),
            'sales_amount' => round((float) $days->sum('sales_amount'), 2),
            'calls_answered' => (int) $days->sum('calls_answered'),
            'call_minutes' => (int) round($days->sum('call_seconds') / 60),
            'positive' => (int) $days->sum('positive'),
            'neutral' => (int) $days->sum('neutral'),
            'negative' => (int) $days->sum('negative'),
        ];
    }

    private static function median(Collection $sorted): ?int
    {
        $n = $sorted->count();
        if (! $n) {
            return null;
        }
        $mid = intdiv($n, 2);

        return (int) round($n % 2 ? $sorted[$mid] : ($sorted[$mid - 1] + $sorted[$mid]) / 2);
    }
}
