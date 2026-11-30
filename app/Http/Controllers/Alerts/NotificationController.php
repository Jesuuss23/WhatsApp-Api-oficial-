<?php

namespace App\Http\Controllers\Alerts;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

/**
 * Campana del panel: alertas del usuario y sus preferencias.
 */
class NotificationController extends Controller
{
    public function index(Request $request)
    {
        $user = $request->user();
        $unreadOnly = $request->boolean('unread');

        $notifications = $user->notifications()
            ->when($unreadOnly, fn ($q) => $q->whereNull('read_at'))
            ->paginate(30)
            ->withQueryString()
            ->through(fn (DatabaseNotification $n) => self::present($n));

        return Inertia::render('Notifications/Index', [
            'notifications' => $notifications,
            'unreadOnly' => $unreadOnly,
            'types' => collect(config('alerts.types'))->map(fn ($t, $key) => [
                'key' => $key,
                'label' => $t['label'],
                'severity' => $t['severity'],
            ])->values(),
            'muted' => $user->muted_alert_types ?? [],
            'sound' => (bool) ($user->alert_sound ?? true),
            'pushDevices' => $user->pushSubscriptions()->count(),
        ]);
    }

    /** Últimas alertas para el desplegable de la campana. */
    public function feed(Request $request)
    {
        $user = $request->user();

        return response()->json([
            'unread' => $user->unreadNotifications()->count(),
            'items' => $user->notifications()->limit(15)->get()->map(fn ($n) => self::present($n)),
        ]);
    }

    public function read(Request $request, string $id)
    {
        $request->user()->notifications()->whereKey($id)->update(['read_at' => now()]);

        return $request->wantsJson() ? response()->json(['ok' => true]) : back();
    }

    public function readAll(Request $request)
    {
        $request->user()->unreadNotifications()->update(['read_at' => now()]);

        return $request->wantsJson() ? response()->json(['ok' => true]) : back();
    }

    public function preferences(Request $request)
    {
        $data = $request->validate([
            'muted' => ['present', 'array'],
            'muted.*' => ['string', Rule::in(array_keys(config('alerts.types')))],
            'sound' => ['required', 'boolean'],
        ]);

        $request->user()->update([
            'muted_alert_types' => array_values(array_unique($data['muted'])),
            'alert_sound' => $data['sound'],
        ]);

        return back()->with('success', 'Preferencias de alertas guardadas.');
    }

    public static function present(DatabaseNotification $n): array
    {
        $d = $n->data;

        return [
            'id' => $n->id,
            'alert_type' => $d['alert_type'] ?? null,
            'label' => $d['label'] ?? null,
            'title' => $d['title'] ?? '',
            'body' => $d['body'] ?? '',
            'severity' => $d['severity'] ?? 'media',
            'url' => $d['url'] ?? null,
            'read' => $n->read_at !== null,
            'created_at' => $n->created_at?->toIso8601String(),
            'ago' => $n->created_at?->diffForHumans(),
        ];
    }
}
