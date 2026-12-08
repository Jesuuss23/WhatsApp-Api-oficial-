<?php

namespace App\Http\Controllers;

use App\Models\Conversation;
use App\Models\User;
use App\Services\Chat\ChatRouter;
use App\Support\Audit;
use Illuminate\Http\Request;
use Inertia\Inertia;

/**
 * Reparto automático de chats: horario y tope de cada asesor, y quién está
 * disponible ahora (Plan 14).
 */
class ChatRoutingController extends Controller
{
    public function __construct(private ChatRouter $router) {}

    public function index()
    {
        $settings = $this->router->settings();

        return Inertia::render('Settings/ChatRouting', [
            'settings' => $settings->only(['is_active', 'default_max_chats', 'alert_after_minutes']),
            'agents' => $this->router->board()->map(fn ($row) => [
                'id' => $row['user']->id,
                'name' => trim($row['user']->nombre.' '.$row['user']->apellido) ?: $row['user']->name,
                'role' => $row['user']->rol?->nombre,
                'shift' => $row['user']->chat_shift ?? (object) [],
                'today' => ChatRouter::todayLabel($row['user']->chat_shift),
                'max_open_chats' => $row['user']->max_open_chats,
                'max' => $row['max'],
                'load' => $row['load'],
                'on_shift' => $row['on_shift'],
                'paused' => $row['paused'],
                'available' => $row['available'],
                'reason' => $row['reason'],
            ])->values(),
            'waiting' => Conversation::whereIn('estado', Conversation::HUMAN_STATES)->whereNull('user_id')->whereNull('personal_account_id')->whereNotNull('queued_at')->count(),
            'days' => ChatRouter::DAYS,
        ]);
    }

    public function update(Request $request)
    {
        $data = $request->validate([
            'is_active' => ['required', 'boolean'],
            'default_max_chats' => ['nullable', 'integer', 'min:1', 'max:200'],
            'alert_after_minutes' => ['required', 'integer', 'min:1', 'max:240'],
        ]);

        $settings = $this->router->settings();
        $activated = $data['is_active'] && ! $settings->is_active;
        $settings->update($data);
        Audit::log('chat_routing.updated', $settings, $data);

        if ($activated) {
            $queued = $this->router->queueOpenChats();
            $assigned = $this->router->routeWaiting();
            if (! $this->router->candidates()->count() && ! $assigned) {
                return back()->with('error', 'Reparto activado, pero ahora no hay nadie de turno: los chats esperarán en cola. Revisa los horarios.');
            }

            return back()->with('success', 'Reparto activado.'.($queued ? " Se asignaron {$assigned} de {$queued} chats que esperaban." : ''));
        }

        return back()->with('success', 'Reparto guardado.');
    }

    public function updateAgent(Request $request, User $user)
    {
        abort_unless($user->can('chat'), 422, 'Este usuario no atiende chats.');
        $data = $request->validate([
            'shift' => ['nullable', 'array'],
            'shift.*' => ['array', 'max:3'],
            'shift.*.*' => ['array', 'size:2'],
            'shift.*.*.*' => ['string', 'date_format:H:i'],
            'max_open_chats' => ['nullable', 'integer', 'min:1', 'max:200'],
        ], ['shift.*.*.*.date_format' => 'Escribe las horas así: 09:00.']);

        $user->update([
            'chat_shift' => ChatRouter::normalizeShift($data['shift'] ?? null),
            'max_open_chats' => $data['max_open_chats'] ?? null,
        ]);
        Audit::log('chat_routing.agent_updated', $user, ['shift' => $user->chat_shift, 'max_open_chats' => $user->max_open_chats]);

        // Si con el nuevo horario ya está de turno, recibe lo que esperaba en cola.
        $this->router->routeWaiting();

        return back()->with('success', 'Horario de '.($user->nombre ?: $user->name).' guardado.');
    }

    /** El propio asesor se pone en pausa (almuerzo, reunión) o vuelve a recibir chats. */
    public function availability(Request $request)
    {
        $paused = $request->validate(['paused' => ['required', 'boolean']])['paused'];
        $user = $request->user();
        $user->forceFill(['chat_paused_at' => $paused ? now() : null])->save();

        if (! $paused) {
            $this->router->routeWaiting();
        }

        return $request->expectsJson()
            ? response()->json(['paused' => $paused, 'status' => $this->status($user)])
            : back();
    }

    /** Lo que ve el asesor en su bandeja: si recibe chats y por qué no. */
    public function status(User $user): array
    {
        $row = $this->router->board()->firstWhere('user.id', $user->id);

        return [
            'active' => $this->router->isActive(),
            'paused' => $user->chat_paused_at !== null,
            'on_shift' => $row['on_shift'] ?? false,
            'reason' => $row ? $row['reason'] : 'Sin horario', // null = recibe chats
            'load' => $row['load'] ?? 0,
            'max' => $row['max'] ?? null,
            'today' => ChatRouter::todayLabel($user->chat_shift),
        ];
    }
}
