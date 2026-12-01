<?php

namespace App\Services\Ai;

use App\Models\AiSetting;
use App\Models\AiTurn;
use App\Services\Alerts\AlertService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * Gasto de la IA en US$ (lo que cobra el proveedor) y tope mensual.
 * El mes se cuenta en hora de Lima. Al pasar el porcentaje de aviso y al llegar
 * al tope se alerta una sola vez por mes; con la acción «pause» la IA deja de
 * responder y los chats nuevos pasan a un asesor.
 */
class AiBudget
{
    public static function monthStart(): Carbon
    {
        return now('America/Lima')->startOfMonth()->timezone(config('app.timezone'));
    }

    public static function todayStart(): Carbon
    {
        return now('America/Lima')->startOfDay()->timezone(config('app.timezone'));
    }

    public static function monthSpend(): float
    {
        return round((float) AiTurn::where('created_at', '>=', self::monthStart())->sum('cost'), 6);
    }

    /** Resumen para el inicio y la configuración. */
    public static function summary(): array
    {
        $settings = AiSetting::current();
        $month = self::monthSpend();
        $today = round((float) AiTurn::where('created_at', '>=', self::todayStart())->sum('cost'), 6);
        $turnsToday = AiTurn::where('created_at', '>=', self::todayStart())->where('is_simulation', false)->count();
        $budget = $settings->monthly_budget ?: null;
        $tokens = AiTurn::where('created_at', '>=', self::monthStart())
            ->selectRaw('COALESCE(SUM(input_tokens),0) as fresh, COALESCE(SUM(cache_read_tokens),0) as cached, COALESCE(SUM(cache_write_tokens),0) as written')
            ->first();
        $totalIn = (int) $tokens->fresh + (int) $tokens->cached + (int) $tokens->written;

        // Proyección simple: gasto diario promedio del mes por los días del mes.
        $now = now('America/Lima');
        $projected = $month / max(1, $now->day - 1 + $now->secondsSinceMidnight() / 86400) * $now->daysInMonth;

        return [
            'today' => round($today, 4),
            'month' => round($month, 4),
            'turns_today' => $turnsToday,
            'avg_turn' => $turnsToday ? round($today / $turnsToday, 5) : null,
            'budget' => $budget,
            'percent' => $budget ? (int) min(999, round($month / $budget * 100)) : null,
            'alert_percent' => $settings->budget_alert_percent,
            'projected' => round($projected, 2),
            'cache_hit' => $totalIn ? (int) round($tokens->cached / $totalIn * 100) : null,
            'paused' => self::isPaused($settings),
            'model' => $settings->resolvedModel(),
            'updated_at' => now('America/Lima')->format('H:i:s'),
        ];
    }

    /** ¿Se pasó el tope y la acción elegida es pausar la IA? */
    public static function isPaused(?AiSetting $settings = null): bool
    {
        $settings ??= AiSetting::current();

        return $settings->budget_action === 'pause'
            && $settings->monthly_budget > 0
            && self::monthSpend() >= $settings->monthly_budget;
    }

    /** Revisa el tope después de cada turno (nunca interrumpe el turno). */
    public static function afterTurn(AiTurn $turn): void
    {
        try {
            if ($turn->cost <= 0) {
                return;
            }
            $settings = AiSetting::current();
            if (! ($settings->monthly_budget > 0)) {
                return;
            }

            $month = self::monthSpend();
            $percent = $month / $settings->monthly_budget * 100;
            $level = $percent >= 100 ? 100 : ($percent >= $settings->budget_alert_percent ? $settings->budget_alert_percent : null);
            if (! $level) {
                return;
            }

            $key = now('America/Lima')->format('Y-m');
            $sent = $settings->budget_alerts ?? [];
            if (in_array($level, $sent[$key] ?? [], true)) {
                return;
            }

            // Evita alertas duplicadas si dos turnos terminan a la vez.
            $lock = Cache::lock("ai-budget-alert-{$key}-{$level}", 30);
            if (! $lock->get()) {
                return;
            }

            try {
                $settings->refresh();
                $sent = $settings->budget_alerts ?? [];
                if (in_array($level, $sent[$key] ?? [], true)) {
                    return;
                }
                $sent = [$key => array_values(array_unique(array_merge($sent[$key] ?? [], [$level])))];
                $settings->forceFill(['budget_alerts' => $sent])->save();

                $spent = 'US$ '.number_format($month, 2);
                $cap = 'US$ '.number_format($settings->monthly_budget, 2);
                $paused = $settings->budget_action === 'pause';

                app(AlertService::class)->send(
                    'ai_budget',
                    $level >= 100 ? 'La IA llegó al tope de gasto del mes' : "La IA ya usó el {$level}% del tope del mes",
                    $level >= 100
                        ? "Gastó {$spent} de {$cap}.".($paused ? ' La IA se pausó: los chats nuevos pasan a un asesor hasta que subas el tope o empiece el mes.' : ' La IA sigue respondiendo; puedes subir el tope o pausarla en Configuración de IA.')
                        : "Lleva {$spent} de {$cap} este mes.",
                    ['url' => route('ai-settings.index', [], false).'#motor']
                );
            } finally {
                $lock->release();
            }
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
