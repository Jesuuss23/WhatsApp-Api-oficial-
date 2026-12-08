<?php

namespace App\Services\Chat;

use App\Models\ChatRoutingSetting;
use App\Models\Conversation;
use App\Models\User;
use App\Services\Alerts\AlertService;
use App\Support\ConversationPresenter;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Reparto automático de chats: cuando un chat pasa a una persona y nadie lo
 * tiene, se asigna al asesor que está de turno, no está en pausa y tiene menos
 * chats abiertos (a igual carga, al que hace más tiempo no recibe uno). Si no
 * hay nadie de turno, el chat queda en cola y se asigna cuando alguien entra.
 */
class ChatRouter
{
    public const TZ = 'America/Lima';

    public const DAYS = [1 => 'Lunes', 2 => 'Martes', 3 => 'Miércoles', 4 => 'Jueves', 5 => 'Viernes', 6 => 'Sábado', 7 => 'Domingo'];

    public function __construct(private AlertService $alerts) {}

    public function settings(): ChatRoutingSetting
    {
        return ChatRoutingSetting::current();
    }

    public function isActive(): bool
    {
        return $this->settings()->is_active;
    }

    // ---------------------------------------------------------------------
    // Turnos
    // ---------------------------------------------------------------------

    /**
     * ¿El horario cubre ese momento (hora de Lima)? Un tramo cuyo fin es menor
     * que su inicio cruza la medianoche (22:00 a 06:00).
     *
     * @param  array<int|string, list<array{0: string, 1: string}>>|null  $shift
     */
    public static function onShift(?array $shift, ?Carbon $at = null): bool
    {
        if (! $shift) {
            return false;
        }
        $at = ($at ?? now())->copy()->timezone(self::TZ);
        $time = $at->format('H:i');
        $day = $at->isoWeekday();
        $yesterday = $day === 1 ? 7 : $day - 1;

        foreach ($shift[$day] ?? [] as [$from, $to]) {
            if ($from < $to ? ($time >= $from && $time < $to) : $time >= $from) {
                return true;
            }
        }
        foreach ($shift[$yesterday] ?? [] as [$from, $to]) {
            if ($from > $to && $time < $to) {
                return true;
            }
        }

        return false;
    }

    /**
     * Limpia el horario que llega del formulario: horas HH:MM, sin tramos vacíos,
     * como máximo tres por día. Devuelve null si no queda ninguno.
     */
    public static function normalizeShift(?array $shift): ?array
    {
        $clean = [];
        foreach (self::DAYS as $day => $_) {
            $ranges = collect($shift[$day] ?? $shift[(string) $day] ?? [])
                ->map(fn ($r) => [trim((string) ($r[0] ?? $r['from'] ?? '')), trim((string) ($r[1] ?? $r['to'] ?? ''))])
                ->filter(fn ($r) => preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $r[0]) && preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $r[1]) && $r[0] !== $r[1])
                ->sortBy(0)->take(3)->values()->all();
            if ($ranges) {
                $clean[$day] = $ranges;
            }
        }

        return $clean ?: null;
    }

    /** «09:00–13:00 y 15:00–19:00» para el día de hoy (hora de Lima). */
    public static function todayLabel(?array $shift, ?Carbon $at = null): ?string
    {
        $day = ($at ?? now())->copy()->timezone(self::TZ)->isoWeekday();
        $ranges = $shift[$day] ?? [];

        return $ranges ? collect($ranges)->map(fn ($r) => "{$r[0]}–{$r[1]}")->join(', ', ' y ') : null;
    }

    // ---------------------------------------------------------------------
    // Carga y disponibilidad
    // ---------------------------------------------------------------------

    /** Chats abiertos que atiende cada usuario (en manos de una persona). */
    public function loads(?array $userIds = null): Collection
    {
        return Conversation::whereIn('estado', Conversation::HUMAN_STATES)
            ->whereNotNull('user_id')
            ->when($userIds !== null, fn ($q) => $q->whereIn('user_id', $userIds))
            ->selectRaw('user_id, COUNT(*) as total')
            ->groupBy('user_id')
            ->pluck('total', 'user_id')
            ->map(fn ($n) => (int) $n);
    }

    public function maxFor(User $user): ?int
    {
        return $user->max_open_chats ?: ($this->settings()->default_max_chats ?: null);
    }

    /** Usuarios que pueden atender chats (permiso «chat»), activos. */
    public function agents(): Collection
    {
        return User::with('rol')->where('activo', true)->orderBy('nombre')->orderBy('name')->get()
            ->filter(fn (User $u) => $u->can('chat'))
            ->values();
    }

    /**
     * Estado de cada asesor ahora mismo.
     *
     * @return Collection<int, array{user: User, on_shift: bool, paused: bool, load: int, max: ?int, available: bool, reason: ?string}>
     */
    public function board(?Carbon $at = null): Collection
    {
        $agents = $this->agents();
        $loads = $this->loads($agents->pluck('id')->all());

        return $agents->map(function (User $u) use ($loads, $at) {
            $load = $loads[$u->id] ?? 0;
            $max = $this->maxFor($u);
            $onShift = self::onShift($u->chat_shift, $at);
            $paused = $u->chat_paused_at !== null;
            $full = $max !== null && $load >= $max;
            $reason = match (true) {
                ! $u->chat_shift => 'Sin horario',
                ! $onShift => 'Fuera de turno',
                $paused => 'En pausa',
                $full => 'Llegó a su tope',
                default => null,
            };

            return ['user' => $u, 'on_shift' => $onShift, 'paused' => $paused, 'load' => $load, 'max' => $max, 'available' => $reason === null, 'reason' => $reason];
        });
    }

    /** Asesores que pueden recibir un chat ahora, el primero es al que le toca. */
    public function candidates(?Carbon $at = null): Collection
    {
        return $this->board($at)
            ->where('available', true)
            ->sortBy([
                ['load', 'asc'],
                [fn ($a, $b) => ($a['user']->last_chat_assigned_at?->getTimestamp() ?? 0) <=> ($b['user']->last_chat_assigned_at?->getTimestamp() ?? 0)],
                [fn ($a, $b) => $a['user']->id <=> $b['user']->id],
            ])
            ->values();
    }

    // ---------------------------------------------------------------------
    // Asignación
    // ---------------------------------------------------------------------

    /**
     * Asigna el chat si está en manos de una persona y nadie lo tiene. Si no hay
     * nadie disponible, lo deja en cola. Devuelve el asesor elegido.
     */
    public function route(Conversation $conversation, string $by = 'auto'): ?User
    {
        if (! $this->isActive()) {
            return null;
        }

        [$assigned, $user] = DB::transaction(function () use ($conversation, $by) {
            $fresh = Conversation::whereKey($conversation->id)->lockForUpdate()->first();
            // Los chats de un número personal son privados de su dueño: el reparto no los toca.
            if (! $fresh || $fresh->user_id || $fresh->personal_account_id || ! in_array($fresh->estado, Conversation::HUMAN_STATES, true)) {
                return [null, null];
            }

            foreach ($this->candidates() as $candidate) {
                // Se bloquea al asesor y se vuelve a contar: dos chats a la vez no lo pasan de su tope.
                $user = User::whereKey($candidate['user']->id)->lockForUpdate()->first();
                $load = $this->loads([$user->id])[$user->id] ?? 0;
                if ($candidate['max'] !== null && $load >= $candidate['max']) {
                    continue;
                }

                $fresh->forceFill(['user_id' => $user->id, 'assigned_at' => now(), 'assigned_by' => $by, 'queued_at' => null, 'queue_alerted_at' => null])->saveQuietly();
                $user->forceFill(['last_chat_assigned_at' => now()])->saveQuietly();

                return [$fresh, $user];
            }

            if (! $fresh->queued_at) {
                $fresh->forceFill(['queued_at' => now()])->saveQuietly();
            }

            return [null, null];
        });

        if ($assigned) {
            ConversationPresenter::broadcast($assigned);
            $name = ConversationPresenter::contactName($assigned->contact);
            $this->alerts->send('chat_assigned', "Te asignaron el chat de {$name}", 'Está esperando tu respuesta.', [
                'users' => [$user->id],
                'url' => route('chat.show', $assigned->id, false),
                'data' => ['conversation_id' => $assigned->id],
            ]);
        }

        return $user;
    }

    /**
     * Asigna los chats en cola (por ejemplo, cuando empieza un turno) y avisa al
     * supervisor si alguno lleva demasiado tiempo esperando. Corre cada minuto.
     */
    public function routeWaiting(): int
    {
        if (! $this->isActive()) {
            return 0;
        }

        $assigned = 0;
        $waiting = Conversation::whereIn('estado', Conversation::HUMAN_STATES)->whereNull('user_id')->whereNull('personal_account_id')
            ->whereNotNull('queued_at')->orderBy('queued_at')->limit(200)->get();
        foreach ($waiting as $conversation) {
            if (! $this->route($conversation)) {
                break; // si este no encontró a nadie, los siguientes tampoco
            }
            $assigned++;
        }

        $this->alertLongWaits();

        return $assigned;
    }

    private function alertLongWaits(): void
    {
        $minutes = max(1, $this->settings()->alert_after_minutes ?: 10);
        $late = Conversation::with('contact')->whereIn('estado', Conversation::HUMAN_STATES)->whereNull('user_id')->whereNull('personal_account_id')
            ->whereNotNull('queued_at')->where('queued_at', '<=', now()->subMinutes($minutes))
            ->whereNull('queue_alerted_at')->orderBy('queued_at')->get();
        if ($late->isEmpty()) {
            return;
        }

        $first = $late->first();
        $title = $late->count() === 1
            ? 'El chat de '.ConversationPresenter::contactName($first->contact).' espera a un asesor'
            : "{$late->count()} chats esperan a un asesor";
        $this->alerts->send('chat_waiting', $title, "Llevan más de {$minutes} minutos sin nadie de turno disponible. Revisa los horarios o asígnalos a mano.", [
            'url' => route('chat.index', ['estado' => 'humano', 'asignado_a' => 'sin_asignar'], false),
            'data' => ['conversation_ids' => $late->pluck('id')->all()],
        ]);
        Conversation::whereIn('id', $late->pluck('id'))->update(['queue_alerted_at' => now()]);
    }

    /**
     * Al activar el reparto se ponen en cola los chats sin asesor que tuvieron
     * movimiento en las últimas 24 horas (los viejos se quedan como están).
     */
    public function queueOpenChats(): int
    {
        return Conversation::whereIn('estado', Conversation::HUMAN_STATES)->whereNull('user_id')->whereNull('queued_at')->whereNull('personal_account_id')
            ->where('updated_at', '>=', now()->subDay())
            ->update(['queued_at' => now()]);
    }
}
