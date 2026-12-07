<?php

namespace App\Services\Delivery;

use App\Models\DeliverySchedule;
use App\Models\DeliveryScheduleException;
use Illuminate\Support\Carbon;

class DeliverySchedulePlanner
{
    private const TIMEZONE = 'America/Lima';

    private const WEEKDAYS = [
        1 => 'Lunes',
        2 => 'Martes',
        3 => 'Miércoles',
        4 => 'Jueves',
        5 => 'Viernes',
        6 => 'Sábado',
        7 => 'Domingo',
    ];

    /**
     * Devuelve las salidas efectivas para una fecha, aplicando cierres y excepciones.
     *
     * @return array{date:string,weekday:string,closed:bool,note:?string,runs:array<int,array<string,mixed>>}
     */
    public function forDate(Carbon|string $date): array
    {
        $day = $date instanceof Carbon
            ? $date->copy()->setTimezone(self::TIMEZONE)->startOfDay()
            : Carbon::parse($date, self::TIMEZONE)->startOfDay();
        $dateKey = $day->toDateString();
        $exceptions = DeliveryScheduleException::query()
            ->whereDate('exception_date', $dateKey)
            ->orderBy('departure_time')
            ->orderBy('id')
            ->get();
        $closed = $exceptions->firstWhere('kind', 'closed');
        $runs = [];

        if (! $closed) {
            $schedules = DeliverySchedule::query()
                ->where('weekday', $day->isoWeekday())
                ->where('is_active', true)
                ->orderBy('departure_time')
                ->orderBy('id')
                ->get();

            foreach ($schedules as $schedule) {
                if ($exceptions->contains(fn ($exception) => $exception->kind === 'cancel' && (int) $exception->schedule_id === $schedule->id)) {
                    continue;
                }

                $override = $exceptions->first(fn ($exception) => $exception->kind === 'override' && (int) $exception->schedule_id === $schedule->id);
                $runs[] = [
                    'source_type' => 'schedule',
                    'source_id' => (int) $schedule->id,
                    'schedule_id' => (int) $schedule->id,
                    'schedule_exception_id' => $override?->id,
                    'name' => $override?->name ?: $schedule->name,
                    'departure_time' => substr((string) ($override?->departure_time ?? $schedule->departure_time), 0, 5),
                    'cutoff_time' => substr((string) ($override?->cutoff_time ?? $schedule->cutoff_time), 0, 5),
                    'cutoff_days_before' => (int) ($override?->cutoff_days_before ?? $schedule->cutoff_days_before),
                    'max_stops' => $override?->max_stops ?? $schedule->max_stops,
                ];
            }
        }

        foreach ($exceptions->where('kind', 'extra') as $extra) {
            $runs[] = [
                'source_type' => 'exception',
                'source_id' => (int) $extra->id,
                'schedule_id' => null,
                'schedule_exception_id' => (int) $extra->id,
                'name' => $extra->name,
                'departure_time' => substr((string) $extra->departure_time, 0, 5),
                'cutoff_time' => substr((string) $extra->cutoff_time, 0, 5),
                'cutoff_days_before' => (int) $extra->cutoff_days_before,
                'max_stops' => $extra->max_stops,
            ];
        }

        usort($runs, fn (array $a, array $b) => strcmp($a['departure_time'], $b['departure_time']));

        return [
            'date' => $dateKey,
            'weekday' => self::WEEKDAYS[$day->isoWeekday()],
            'closed' => (bool) $closed,
            'note' => $closed?->note,
            'runs' => $runs,
        ];
    }

    /**
     * @return array<int,array{date:string,weekday:string,closed:bool,note:?string,runs:array}>
     */
    public function preview(int $days = 14): array
    {
        $from = Carbon::today(self::TIMEZONE);

        return collect(range(0, max(0, $days - 1)))
            ->map(fn (int $offset) => $this->forDate($from->copy()->addDays($offset)))
            ->values()
            ->all();
    }
}
