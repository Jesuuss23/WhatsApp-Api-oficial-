<?php

namespace App\Services\Alerts;

use App\Jobs\SendAlertExternallyJob;
use App\Jobs\SendWebPushJob;
use App\Models\AlertRule;
use App\Models\Role;
use App\Models\User;
use App\Notifications\SystemAlert;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;

/**
 * Punto único para avisar al equipo: decide quién recibe cada alerta y por
 * qué canal según las reglas configuradas.
 */
class AlertService
{
    public const SEVERITY_RANK = ['baja' => 1, 'media' => 2, 'alta' => 3, 'critica' => 4];

    /**
     * @param  array{url?: ?string, data?: array, severity?: ?string, throttle_key?: ?string, throttle_minutes?: int}  $options
     */
    public function send(string $type, string $title, string $body, array $options = []): int
    {
        if (! config("alerts.types.{$type}")) {
            return 0;
        }

        $rule = AlertRule::for($type);
        if (! $rule->is_active) {
            return 0;
        }

        // Evita avalanchas de la misma alerta (por ejemplo, el monitor de salud).
        if (! empty($options['throttle_key'])) {
            $minutes = max(1, (int) ($options['throttle_minutes'] ?? 30));
            if (! Cache::add("alert:{$type}:{$options['throttle_key']}", true, now()->addMinutes($minutes))) {
                return 0;
            }
        }

        $severity = $options['severity'] ?? $rule->severity ?? config("alerts.types.{$type}.severity", 'media');
        $payload = [
            'id' => (string) Str::uuid(),
            'alert_type' => $type,
            'label' => config("alerts.types.{$type}.label"),
            'title' => Str::limit($title, 120),
            'body' => Str::limit($body, 400),
            'severity' => $severity,
            'url' => $options['url'] ?? null,
            'data' => $options['data'] ?? [],
            'created_at' => now()->toIso8601String(),
        ];

        $channels = $rule->channels ?: ['panel'];
        // `users`: alerta personal (por ejemplo, «te asignaron un chat»), no por rol.
        $recipients = isset($options['users'])
            ? User::where('activo', true)->whereIn('id', (array) $options['users'])->get()->reject(fn (User $u) => $u->mutes($type))->values()
            : $this->recipients($rule, $type);

        if ($recipients->isNotEmpty()) {
            if (in_array('panel', $channels, true)) {
                Notification::send($recipients, new SystemAlert($payload));
            }

            if (in_array('push', $channels, true)) {
                $this->dispatch(new SendWebPushJob($recipients->pluck('id')->all(), $payload), $severity);
            }
        }

        foreach (array_intersect($channels, ['whatsapp', 'email']) as $channel) {
            $this->dispatch(new SendAlertExternallyJob($channel, $payload), $severity);
        }

        return $recipients->count();
    }

    /**
     * Las alertas críticas no esperan a la cola: puede ser justo la cola la que está caída.
     */
    protected function dispatch(object $job, string $severity): void
    {
        if ($severity !== 'critica') {
            dispatch($job);

            return;
        }

        try {
            dispatch_sync($job);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /**
     * @return Collection<int, User>
     */
    public function recipients(AlertRule $rule, string $type): Collection
    {
        $roles = array_values(array_unique(array_merge($rule->roles ?? [], [config('permissions.super_role')])));
        $roleIds = Role::whereIn('nombre', $roles)->pluck('id');

        return User::where('activo', true)
            ->where(fn ($q) => $q->whereIn('rol_id', $roleIds)->orWhereIn('id', $rule->user_ids ?? []))
            ->get()
            ->reject(fn (User $u) => $u->mutes($type))
            ->values();
    }
}
